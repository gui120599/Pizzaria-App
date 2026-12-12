<?php

namespace Tests\Feature\Integracao;

use App\Enums\DirecaoMensagemEnum;
use App\Enums\StatusMensagemEnum;
use App\Models\CanalIntegracao;
use App\Models\IntegracaoMensagem;
use App\Services\Integracao\RegistroMensagensService;
use App\Services\Integracao\SituacaoLojaService;
use App\Services\Integracao\TokenCanalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Exceptions;
use RuntimeException;
use Tests\TestCase;

class AutenticacaoParceiroTest extends TestCase
{
    use RefreshDatabase;

    private const URL_LOJA = '/api/parceiros/v1/loja';

    /**
     * @return array{0: CanalIntegracao, 1: string}
     */
    private function canalComToken(?CanalIntegracao $canal = null): array
    {
        $canal ??= CanalIntegracao::factory()->create();

        return [$canal, app(TokenCanalService::class)->gerar($canal)];
    }

    public function test_sem_token_responde_401_e_registra_mensagem_sem_canal(): void
    {
        $this->getJson(self::URL_LOJA)
            ->assertUnauthorized()
            ->assertExactJson([
                'erro' => 'token_invalido',
                'mensagem' => 'Token de acesso ausente, inválido ou de canal inativo.',
            ]);

        $mensagem = IntegracaoMensagem::sole();
        $this->assertNull($mensagem->canal_id);
        $this->assertSame(DirecaoMensagemEnum::ENTRADA, $mensagem->direcao);
        $this->assertSame(StatusMensagemEnum::REJEITADO, $mensagem->status);
        $this->assertSame('autenticacao.falhou', $mensagem->tipo);
        $this->assertSame(401, $mensagem->http_status);
        $this->assertSame('GET', $mensagem->metodo);
        $this->assertSame('api/parceiros/v1/loja', $mensagem->rota);
        $this->assertSame('token_invalido', $mensagem->resposta['erro']);
    }

    public function test_token_errado_responde_401(): void
    {
        $this->canalComToken();

        $this->withToken('token-errado')->getJson(self::URL_LOJA)
            ->assertUnauthorized()
            ->assertJsonPath('erro', 'token_invalido');
    }

    public function test_canal_inativo_responde_401(): void
    {
        [, $token] = $this->canalComToken(CanalIntegracao::factory()->inativo()->create());

        $this->withToken($token)->getJson(self::URL_LOJA)
            ->assertUnauthorized()
            ->assertJsonPath('erro', 'token_invalido');
    }

    public function test_canal_excluido_responde_401(): void
    {
        [$canal, $token] = $this->canalComToken();
        $canal->delete();

        $this->withToken($token)->getJson(self::URL_LOJA)
            ->assertUnauthorized()
            ->assertJsonPath('erro', 'token_invalido');
    }

    public function test_token_valido_responde_200_e_marca_o_ultimo_acesso(): void
    {
        [$canal, $token] = $this->canalComToken();

        $this->withToken($token)->get(self::URL_LOJA)->assertOk();

        $canal->refresh();
        $this->assertNotNull($canal->ultimo_acesso_em);
        $this->assertSame('127.0.0.1', $canal->ultimo_ip);
    }

    public function test_ultimo_acesso_e_regravado_no_maximo_a_cada_30_segundos(): void
    {
        $this->freezeSecond();
        [$canal, $token] = $this->canalComToken();
        $this->withToken($token)->getJson(self::URL_LOJA)->assertOk();
        $primeiro = $canal->refresh()->ultimo_acesso_em;

        $this->travel(20)->seconds();
        $this->withToken($token)->getJson(self::URL_LOJA)->assertOk();
        $this->assertTrue($canal->refresh()->ultimo_acesso_em->equalTo($primeiro));

        $this->travel(15)->seconds();
        $this->withToken($token)->getJson(self::URL_LOJA)->assertOk();
        $this->assertTrue($canal->refresh()->ultimo_acesso_em->gt($primeiro));
    }

    public function test_consulta_get_bem_sucedida_nao_grava_mensagem(): void
    {
        [, $token] = $this->canalComToken();

        $this->withToken($token)->getJson(self::URL_LOJA)->assertOk();

        $this->assertSame(0, IntegracaoMensagem::count());
    }

    public function test_requisicao_acima_do_limite_por_canal_responde_429_em_json_e_e_registrada(): void
    {
        $this->assertSame(120, config('pizzaria.integracao.limite_por_minuto'));
        config(['pizzaria.integracao.limite_por_minuto' => 2]);

        [$canal, $token] = $this->canalComToken();
        [, $tokenOutroCanal] = $this->canalComToken();

        $this->withToken($token)->getJson(self::URL_LOJA)->assertOk();
        $this->withToken($token)->getJson(self::URL_LOJA)->assertOk();

        $this->withToken($token)->getJson(self::URL_LOJA)
            ->assertTooManyRequests()
            ->assertHeader('Retry-After')
            ->assertExactJson([
                'erro' => 'limite_excedido',
                'mensagem' => 'Limite de requisições por minuto excedido. Tente novamente em instantes.',
            ]);

        $this->withToken($tokenOutroCanal)->getJson(self::URL_LOJA)->assertOk();

        $mensagem = IntegracaoMensagem::sole();
        $this->assertSame($canal->id, $mensagem->canal_id);
        $this->assertSame(429, $mensagem->http_status);
        $this->assertSame('loja', $mensagem->tipo);
        $this->assertSame(StatusMensagemEnum::REJEITADO, $mensagem->status);
    }

    public function test_rota_inexistente_no_prefixo_responde_404_em_json(): void
    {
        [, $token] = $this->canalComToken();

        $this->withToken($token)->get('/api/parceiros/v1/nao-existe')
            ->assertNotFound()
            ->assertExactJson(['erro' => 'nao_encontrado', 'mensagem' => 'Recurso não encontrado.']);

        $this->getJson('/api/outra-rota-qualquer')
            ->assertNotFound()
            ->assertJsonMissingPath('erro');
    }

    public function test_metodo_nao_permitido_no_prefixo_responde_405_em_json(): void
    {
        [, $token] = $this->canalComToken();

        $this->withToken($token)->post(self::URL_LOJA)
            ->assertMethodNotAllowed()
            ->assertJsonPath('erro', 'metodo_nao_permitido');
    }

    public function test_erro_inesperado_no_prefixo_responde_500_no_formato_do_contrato_e_e_reportado(): void
    {
        Exceptions::fake();
        [, $token] = $this->canalComToken();
        $this->mock(SituacaoLojaService::class)
            ->shouldReceive('para')
            ->andThrow(new RuntimeException('banco fora'));

        $this->withToken($token)->getJson(self::URL_LOJA)
            ->assertInternalServerError()
            ->assertExactJson(['erro' => 'erro_interno', 'mensagem' => 'Erro interno. Tente novamente em instantes.']);

        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_requisicao_nao_get_grava_corpo_e_resposta(): void
    {
        $canal = CanalIntegracao::factory()->create();
        $request = Request::create('/api/parceiros/v1/pedidos', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['pedido' => 'abc-1']));

        app(RegistroMensagensService::class)->entrada($request, response()->json(['id' => 10], 201), $canal);

        $mensagem = IntegracaoMensagem::sole();
        $this->assertSame($canal->id, $mensagem->canal_id);
        $this->assertSame(StatusMensagemEnum::RECEBIDO, $mensagem->status);
        $this->assertSame('POST', $mensagem->metodo);
        $this->assertSame(201, $mensagem->http_status);
        $this->assertSame(['pedido' => 'abc-1'], $mensagem->payload);
        $this->assertSame(['id' => 10], $mensagem->resposta);
    }

    public function test_corpo_acima_de_64_kb_e_guardado_so_como_marcador(): void
    {
        $conteudo = json_encode(['texto' => str_repeat('a', RegistroMensagensService::LIMITE_BYTES)]);
        $request = Request::create('/api/parceiros/v1/pedidos', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $conteudo);

        app(RegistroMensagensService::class)->entrada($request, response()->json(['ok' => true]), CanalIntegracao::factory()->create());

        $this->assertEquals(['truncado' => true, 'bytes' => strlen($conteudo)], IntegracaoMensagem::sole()->payload);
    }

    public function test_falha_ao_gravar_o_registro_nao_derruba_a_resposta(): void
    {
        Exceptions::fake();
        $this->mock(RegistroMensagensService::class)
            ->shouldReceive('entrada')
            ->andThrow(new RuntimeException('banco fora'));

        $this->getJson(self::URL_LOJA)
            ->assertUnauthorized()
            ->assertJsonPath('erro', 'token_invalido');

        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_401_repetido_do_mesmo_ip_grava_uma_linha_por_minuto_e_sem_corpo(): void
    {
        $this->json('GET', self::URL_LOJA, ['lixo' => str_repeat('x', 1000)])->assertUnauthorized();
        $this->getJson(self::URL_LOJA)->assertUnauthorized();
        $this->withToken('token-errado')->getJson(self::URL_LOJA)->assertUnauthorized();

        $mensagem = IntegracaoMensagem::sole();
        $this->assertSame('autenticacao.falhou', $mensagem->tipo);
        $this->assertNull($mensagem->payload);

        $this->travel(61)->seconds();
        $this->getJson(self::URL_LOJA)->assertUnauthorized();

        $this->assertSame(2, IntegracaoMensagem::count());
    }

    public function test_429_repetido_do_mesmo_canal_grava_uma_linha_por_minuto(): void
    {
        config(['pizzaria.integracao.limite_por_minuto' => 1]);
        [$canal, $token] = $this->canalComToken();

        $this->withToken($token)->getJson(self::URL_LOJA)->assertOk();
        $this->withToken($token)->getJson(self::URL_LOJA)->assertTooManyRequests();
        $this->withToken($token)->getJson(self::URL_LOJA)->assertTooManyRequests();

        $mensagem = IntegracaoMensagem::sole();
        $this->assertSame($canal->id, $mensagem->canal_id);
        $this->assertNull($mensagem->payload);
    }
}

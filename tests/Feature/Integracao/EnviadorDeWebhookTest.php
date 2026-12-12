<?php

namespace Tests\Feature\Integracao;

use App\Enums\EventoIntegracaoEnum;
use App\Enums\PedidoOrigemEnum;
use App\Enums\StatusMensagemEnum;
use App\Enums\StatusPedidoEnum;
use App\Jobs\EnviarMensagemIntegracaoJob;
use App\Models\CanalIntegracao;
use App\Models\IntegracaoMensagem;
use App\Models\Pedido;
use App\Models\User;
use App\Notifications\Integracao\MensagemIntegracaoFalhouNotification;
use App\Services\Integracao\Saida\EnviadorDeWebhook;
use App\Services\Integracao\Saida\ResultadoEnvio;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Tarefa 3 da Fase 3: envio dos webhooks de saída (D31 a D33, D36, D37, D41).
 */
class EnviadorDeWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://app.exemplo.com/webhook';

    private const SEGREDO = 'segredo-do-canal';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    private function canal(array $atributos = []): CanalIntegracao
    {
        return CanalIntegracao::factory()->create($atributos + [
            'nome' => 'AppX',
            'webhook_url' => self::URL,
            'webhook_segredo' => self::SEGREDO,
        ]);
    }

    private function pendente(CanalIntegracao $canal, EventoIntegracaoEnum $evento = EventoIntegracaoEnum::LOJA_FECHADA, array $atributos = []): IntegracaoMensagem
    {
        return IntegracaoMensagem::factory()->saida($evento)->pendente()->create($atributos + ['canal_id' => $canal->id]);
    }

    private function pedido(): Pedido
    {
        return Pedido::create(['pedido_status' => StatusPedidoEnum::ABERTO->value, 'pedido_origem' => PedidoOrigemEnum::APP_PARCEIRO]);
    }

    private function enviador(): EnviadorDeWebhook
    {
        return app(EnviadorDeWebhook::class);
    }

    public function test_resposta_2xx_vira_enviado_com_o_status_e_a_resposta(): void
    {
        $this->travelTo('2026-12-12 20:00:00');
        Http::fake([self::URL => Http::response(['recebido' => true], 202)]);
        $mensagem = $this->pendente($this->canal());

        $resultado = $this->enviador()->enviar($mensagem);

        $this->assertSame(ResultadoEnvio::ENVIADO, $resultado->situacao);
        $this->assertSame(202, $resultado->httpStatus);
        $mensagem->refresh();
        $this->assertSame(StatusMensagemEnum::ENVIADO, $mensagem->status);
        $this->assertSame(202, $mensagem->http_status);
        $this->assertSame(['recebido' => true], $mensagem->resposta);
        $this->assertSame(1, $mensagem->tentativas);
        $this->assertSame('2026-12-12 20:00:00', $mensagem->enviado_em->toDateTimeString());
        $this->assertNull($mensagem->proxima_tentativa_em);
        $this->assertNull($mensagem->ultimo_erro);
    }

    public function test_500_reagenda_em_1_5_15_e_60_minutos_e_a_quinta_vira_falhou_e_avisa_os_gestores(): void
    {
        Notification::fake();
        $gestor = User::factory()->admin()->create(['name_first' => 'Gestor']);
        $this->travelTo('2026-12-12 20:00:00');
        Http::fake([self::URL => Http::response('indisponível', 500)]);
        $mensagem = $this->pendente($this->canal());

        $esperados = [
            '2026-12-12 20:01:00',
            '2026-12-12 20:06:00',
            '2026-12-12 20:21:00',
            '2026-12-12 21:21:00',
        ];

        foreach ($esperados as $tentativa => $proxima) {
            $resultado = $this->enviador()->enviar($mensagem);

            $this->assertSame(ResultadoEnvio::REAGENDADO, $resultado->situacao);
            $mensagem->refresh();
            $this->assertSame(StatusMensagemEnum::PENDENTE, $mensagem->status);
            $this->assertSame($tentativa + 1, $mensagem->tentativas);
            $this->assertSame(500, $mensagem->http_status);
            $this->assertSame('O app respondeu HTTP 500.', $mensagem->ultimo_erro);
            $this->assertSame($proxima, $mensagem->proxima_tentativa_em->toDateTimeString());

            $this->travelTo($proxima);
        }

        Notification::assertNothingSent();

        $resultado = $this->enviador()->enviar($mensagem);

        $this->assertSame(ResultadoEnvio::FALHOU, $resultado->situacao);
        $mensagem->refresh();
        $this->assertSame(StatusMensagemEnum::FALHOU, $mensagem->status);
        $this->assertSame(5, $mensagem->tentativas);
        $this->assertNull($mensagem->proxima_tentativa_em);
        $this->assertSame(['1', '2', '3', '4', '5'], Http::recorded()->map(fn (array $par): string => $par[0]->header('X-Tentativa')[0])->all());

        Notification::assertSentToTimes($gestor, MensagemIntegracaoFalhouNotification::class, 1);
        Notification::assertSentTo($gestor, function (MensagemIntegracaoFalhouNotification $notificacao) use ($gestor): bool {
            $corpo = $notificacao->toDatabase($gestor)['body'];

            return str_contains($corpo, 'AppX') && str_contains($corpo, 'Loja fechada') && str_contains($corpo, 'HTTP 500');
        });
    }

    public function test_segunda_falha_do_mesmo_canal_na_mesma_hora_nao_avisa_de_novo(): void
    {
        Notification::fake();
        $gestor = User::factory()->admin()->create(['name_first' => 'Gestor']);
        Http::fake([self::URL => Http::response('', 500)]);
        $canal = $this->canal();
        $primeira = $this->pendente($canal, atributos: ['tentativas' => 4]);
        $segunda = $this->pendente($canal, atributos: ['tentativas' => 4]);

        $this->enviador()->enviar($primeira);
        $this->enviador()->enviar($segunda);

        $this->assertSame(StatusMensagemEnum::FALHOU, $segunda->refresh()->status);
        Notification::assertSentToTimes($gestor, MensagemIntegracaoFalhouNotification::class, 1);
    }

    public function test_falha_de_conexao_conta_como_falha_com_o_erro(): void
    {
        $this->travelTo('2026-12-12 20:00:00');
        Http::fake([self::URL => fn () => throw new ConnectionException('cURL error 28: Operation timed out')]);
        $mensagem = $this->pendente($this->canal());

        $resultado = $this->enviador()->enviar($mensagem);

        $this->assertSame(ResultadoEnvio::REAGENDADO, $resultado->situacao);
        $mensagem->refresh();
        $this->assertSame(1, $mensagem->tentativas);
        $this->assertNull($mensagem->http_status);
        $this->assertStringContainsString('Operation timed out', $mensagem->ultimo_erro);
        $this->assertSame('2026-12-12 20:01:00', $mensagem->proxima_tentativa_em->toDateTimeString());
    }

    public function test_redirecionamento_nao_e_seguido_e_conta_como_falha(): void
    {
        Http::fake([self::URL => Http::response('', 302, ['Location' => 'https://outro.exemplo.com/webhook'])]);
        $mensagem = $this->pendente($this->canal());

        $resultado = $this->enviador()->enviar($mensagem);

        $this->assertSame(ResultadoEnvio::REAGENDADO, $resultado->situacao);
        $mensagem->refresh();
        $this->assertSame(StatusMensagemEnum::PENDENTE, $mensagem->status);
        $this->assertSame(302, $mensagem->http_status);
        $this->assertStringContainsString('https://outro.exemplo.com/webhook', $mensagem->ultimo_erro);
        Http::assertSentCount(1);
    }

    public function test_corpo_vai_na_ordem_do_contrato_e_assinado_nos_bytes_exatos(): void
    {
        Http::fake([self::URL => Http::response('', 200)]);
        $mensagem = $this->pendente($this->canal(), EventoIntegracaoEnum::CATALOGO_ATUALIZADO);
        $mensagem->update(['payload' => ['dados' => ['nome' => 'Pão de queijo', 'url' => 'https://x.exemplo/y']] + $mensagem->payload]);

        $this->enviador()->enviar($mensagem);

        Http::assertSent(function (Request $request) use ($mensagem): bool {
            $corpo = $request->body();
            $json = json_decode($corpo, true);

            return $request->method() === 'POST'
                && $request->url() === self::URL
                && $request->hasHeader('Content-Type', 'application/json')
                && $request->header('X-Assinatura')[0] === 'sha256='.hash_hmac('sha256', $corpo, self::SEGREDO)
                && $request->header('X-Evento')[0] === 'catalogo.atualizado'
                && $request->header('X-Id-Evento')[0] === $mensagem->payload['id_evento']
                && $request->header('X-Tentativa')[0] === '1'
                && array_keys($json) === ['evento', 'id_evento', 'ocorrido_em', 'dados']
                && $json['id_evento'] === $mensagem->payload['id_evento']
                && str_contains($corpo, 'Pão de queijo')
                && str_contains($corpo, 'https://x.exemplo/y');
        });
    }

    public function test_duas_chamadas_seguidas_fazem_um_unico_envio(): void
    {
        Http::fake([self::URL => Http::response('', 500)]);
        $mensagem = $this->pendente($this->canal());

        $this->enviador()->enviar($mensagem);
        $segunda = $this->enviador()->enviar($mensagem);

        $this->assertTrue($segunda->foiPulado());
        $this->assertSame(1, $mensagem->refresh()->tentativas);
        Http::assertSentCount(1);
    }

    public function test_mensagem_posterior_do_pedido_espera_a_anterior_e_sai_depois(): void
    {
        Http::fake([self::URL => Http::response('', 200)]);
        $canal = $this->canal();
        $pedido = $this->pedido();
        $aceito = $this->pendente($canal, EventoIntegracaoEnum::PEDIDO_ACEITO, ['pedido_id' => $pedido->id]);
        $emPreparo = $this->pendente($canal, EventoIntegracaoEnum::PEDIDO_EM_PREPARO, ['pedido_id' => $pedido->id]);

        $this->assertTrue($this->enviador()->enviar($emPreparo)->foiPulado());
        Http::assertNothingSent();
        $emPreparo->refresh();
        $this->assertSame(StatusMensagemEnum::PENDENTE, $emPreparo->status);
        $this->assertSame(0, $emPreparo->tentativas);
        $this->assertNull($emPreparo->proxima_tentativa_em);

        $this->enviador()->enviar($aceito);
        $this->enviador()->enviar($emPreparo);

        $this->assertSame(StatusMensagemEnum::ENVIADO, $emPreparo->refresh()->status);
        $this->assertSame(['pedido.aceito', 'pedido.em_preparo'], Http::recorded()->map(fn (array $par): string => $par[0]->header('X-Evento')[0])->all());
    }

    public function test_evento_de_pedido_de_teste_espera_o_anterior_do_mesmo_id_externo_no_canal(): void
    {
        Http::fake([self::URL => Http::response('', 200)]);
        $canal = $this->canal(['modo_teste' => true]);
        $outroCanal = $this->canal(['modo_teste' => true]);
        $deTeste = fn (CanalIntegracao $canal, EventoIntegracaoEnum $evento, string $idExterno): IntegracaoMensagem => $this->pendente($canal, $evento, [
            'payload' => ['evento' => $evento->value, 'id_evento' => (string) Str::uuid(), 'ocorrido_em' => now()->toIso8601String(), 'dados' => ['pedido_id' => null, 'id_externo' => $idExterno]],
        ]);
        $aceito = $deTeste($canal, EventoIntegracaoEnum::PEDIDO_ACEITO, 'APPX-1');
        $emPreparo = $deTeste($canal, EventoIntegracaoEnum::PEDIDO_EM_PREPARO, 'APPX-1');
        $deOutroPedido = $deTeste($canal, EventoIntegracaoEnum::PEDIDO_EM_PREPARO, 'APPX-2');
        $mesmoIdEmOutroCanal = $deTeste($outroCanal, EventoIntegracaoEnum::PEDIDO_EM_PREPARO, 'APPX-1');

        $this->assertTrue($this->enviador()->enviar($emPreparo)->foiPulado());
        Http::assertNothingSent();
        $this->assertSame(0, $emPreparo->refresh()->tentativas);
        $this->assertNull($emPreparo->proxima_tentativa_em);

        $this->assertTrue($this->enviador()->enviar($deOutroPedido)->foiEnviado());
        $this->assertTrue($this->enviador()->enviar($mesmoIdEmOutroCanal)->foiEnviado());

        $this->enviador()->enviar($aceito);
        $this->enviador()->enviar($emPreparo);

        $this->assertSame(StatusMensagemEnum::ENVIADO, $emPreparo->refresh()->status);
        $this->assertSame(
            ['pedido.em_preparo', 'pedido.em_preparo', 'pedido.aceito', 'pedido.em_preparo'],
            Http::recorded()->map(fn (array $par): string => $par[0]->header('X-Evento')[0])->all(),
        );
    }

    public function test_canal_inativo_nao_gasta_tentativa_e_a_mensagem_sai_quando_ele_volta(): void
    {
        Http::fake([self::URL => Http::response('', 200)]);
        $canal = $this->canal(['ativo' => false]);
        $mensagem = $this->pendente($canal);

        $this->assertTrue($this->enviador()->enviar($mensagem)->foiPulado());

        Http::assertNothingSent();
        $mensagem->refresh();
        $this->assertSame(StatusMensagemEnum::PENDENTE, $mensagem->status);
        $this->assertSame(0, $mensagem->tentativas);
        $this->assertNull($mensagem->proxima_tentativa_em);

        $canal->update(['ativo' => true]);

        $this->assertTrue($this->enviador()->enviar($mensagem)->foiEnviado());
    }

    public function test_corpo_do_catalogo_trocado_durante_o_envio_nao_marca_enviado(): void
    {
        $mensagem = $this->pendente($this->canal(), EventoIntegracaoEnum::CATALOGO_ATUALIZADO);
        $idEventoNovo = (string) Str::uuid();
        $trocou = false;
        Http::fake([self::URL => function () use ($mensagem, $idEventoNovo, &$trocou) {
            if (! $trocou) {
                $trocou = true;
                IntegracaoMensagem::whereKey($mensagem->id)->first()->update(['payload' => ['id_evento' => $idEventoNovo, 'dados' => ['versao' => 'nova']] + $mensagem->payload]);
            }

            return Http::response('', 200);
        }]);

        $resultado = $this->enviador()->enviar($mensagem);

        $this->assertTrue($resultado->foiPulado());
        $mensagem->refresh();
        $this->assertSame(StatusMensagemEnum::PENDENTE, $mensagem->status);
        $this->assertSame(0, $mensagem->tentativas);
        $this->assertNull($mensagem->proxima_tentativa_em);

        $this->assertTrue($this->enviador()->enviar($mensagem)->foiEnviado());
        Http::assertSent(fn (Request $request): bool => $request->header('X-Id-Evento')[0] === $idEventoNovo);
    }

    public function test_reenviar_uma_falhou_envia_de_novo_com_o_mesmo_id_evento(): void
    {
        Http::fake([self::URL => Http::response('', 200)]);
        $mensagem = IntegracaoMensagem::factory()->saida(EventoIntegracaoEnum::LOJA_ABERTA)->falhou()->create(['canal_id' => $this->canal()->id]);

        $resultado = $this->enviador()->reenviar($mensagem);

        $this->assertTrue($resultado->foiEnviado());
        $mensagem->refresh();
        $this->assertSame(StatusMensagemEnum::ENVIADO, $mensagem->status);
        $this->assertSame(1, $mensagem->tentativas);
        $this->assertNull($mensagem->ultimo_erro);
        Http::assertSent(fn (Request $request): bool => $request->header('X-Id-Evento')[0] === $mensagem->payload['id_evento']
            && $request->header('X-Tentativa')[0] === '1');
    }

    public function test_reenviar_nao_mexe_em_mensagem_pendente(): void
    {
        Http::fake([self::URL => Http::response('', 200)]);
        $mensagem = $this->pendente($this->canal(), atributos: ['tentativas' => 2, 'proxima_tentativa_em' => now()->addHour()]);

        $this->assertTrue($this->enviador()->reenviar($mensagem)->foiPulado());

        $this->assertSame(2, $mensagem->refresh()->tentativas);
        Http::assertNothingSent();
    }

    public function test_enviar_agora_falha_na_primeira_tentativa_sem_avisar_os_gestores(): void
    {
        Notification::fake();
        User::factory()->admin()->create(['name_first' => 'Gestor']);
        Http::fake([self::URL => Http::response('', 503)]);
        $mensagem = $this->pendente($this->canal(), EventoIntegracaoEnum::TESTE_PING);

        $resultado = $this->enviador()->enviarAgora($mensagem);

        $this->assertSame(ResultadoEnvio::FALHOU, $resultado->situacao);
        $this->assertSame(503, $resultado->httpStatus);
        $this->assertNotNull($resultado->milissegundos);
        $this->assertSame('O app respondeu HTTP 503.', $resultado->erro);
        $mensagem->refresh();
        $this->assertSame(StatusMensagemEnum::FALHOU, $mensagem->status);
        $this->assertSame(1, $mensagem->tentativas);
        $this->assertNull($mensagem->proxima_tentativa_em);
        Notification::assertNothingSent();
    }

    public function test_enviar_agora_com_canal_inativo_so_envia_quando_pedido_para_ignorar(): void
    {
        Http::fake([self::URL => Http::response('', 200)]);
        $canal = $this->canal(['ativo' => false]);
        $recusada = $this->pendente($canal, EventoIntegracaoEnum::TESTE_PING);
        $enviada = $this->pendente($canal, EventoIntegracaoEnum::TESTE_PING);

        $this->assertSame(ResultadoEnvio::FALHOU, $this->enviador()->enviarAgora($recusada)->situacao);
        $this->assertTrue($this->enviador()->enviarAgora($enviada, ignorarCanalInativo: true)->foiEnviado());

        $this->assertSame(StatusMensagemEnum::FALHOU, $recusada->refresh()->status);
        $this->assertSame(0, $recusada->tentativas);
        $this->assertSame(StatusMensagemEnum::ENVIADO, $enviada->refresh()->status);
        Http::assertSentCount(1);
    }

    /** Grava direto no banco um segredo que não decifra (APP_KEY trocada, valor corrompido). */
    private function corromperSegredo(CanalIntegracao $canal): void
    {
        DB::table('canais_integracao')->where('id', $canal->id)->update(['webhook_segredo' => 'nao-e-um-valor-cifrado']);
    }

    public function test_segredo_que_nao_decifra_conta_tentativa_grava_o_erro_e_reporta(): void
    {
        Exceptions::fake();
        $this->travelTo('2026-12-12 20:00:00');
        Http::fake();
        $canal = $this->canal();
        $this->corromperSegredo($canal);
        $mensagem = $this->pendente($canal);

        $resultado = $this->enviador()->enviar($mensagem);

        $this->assertSame(ResultadoEnvio::REAGENDADO, $resultado->situacao);
        $mensagem->refresh();
        $this->assertSame(StatusMensagemEnum::PENDENTE, $mensagem->status);
        $this->assertSame(1, $mensagem->tentativas);
        $this->assertSame('Não deu para ler o segredo do webhook: cadastre o segredo de novo e reenvie.', $mensagem->ultimo_erro);
        $this->assertSame('2026-12-12 20:01:00', $mensagem->proxima_tentativa_em->toDateTimeString());
        Http::assertNothingSent();
        Exceptions::assertReported(DecryptException::class);
    }

    public function test_erro_inesperado_na_ultima_tentativa_vira_falhou_e_avisa_os_gestores(): void
    {
        Exceptions::fake();
        Notification::fake();
        $gestor = User::factory()->admin()->create(['name_first' => 'Gestor']);
        Http::fake();
        $canal = $this->canal();
        $this->corromperSegredo($canal);
        $mensagem = $this->pendente($canal, atributos: ['tentativas' => 4]);

        $this->assertSame(ResultadoEnvio::FALHOU, $this->enviador()->enviar($mensagem)->situacao);

        $this->assertSame(StatusMensagemEnum::FALHOU, $mensagem->refresh()->status);
        $this->assertSame(5, $mensagem->tentativas);
        Notification::assertSentToTimes($gestor, MensagemIntegracaoFalhouNotification::class, 1);
    }

    public function test_canal_com_url_e_sem_segredo_nao_envia_e_registra_a_falha(): void
    {
        Http::fake();
        $canal = $this->canal(['webhook_segredo' => null]);
        $mensagem = $this->pendente($canal);
        $teste = $this->pendente($canal, EventoIntegracaoEnum::TESTE_PING);

        $resultado = $this->enviador()->enviar($mensagem);
        $resultadoDoTeste = $this->enviador()->enviarAgora($teste, ignorarCanalInativo: true);

        $this->assertSame(ResultadoEnvio::REAGENDADO, $resultado->situacao);
        $this->assertSame('Canal sem segredo do webhook: cadastre o segredo e reenvie.', $mensagem->refresh()->ultimo_erro);
        $this->assertSame(1, $mensagem->tentativas);
        $this->assertSame(ResultadoEnvio::FALHOU, $resultadoDoTeste->situacao);
        $this->assertSame('Canal sem segredo do webhook: cadastre o segredo e reenvie.', $resultadoDoTeste->erro);
        $this->assertSame(StatusMensagemEnum::FALHOU, $teste->refresh()->status);
        Http::assertNothingSent();
    }

    public function test_url_http_fora_do_modo_teste_nao_envia_e_em_modo_teste_envia(): void
    {
        $url = 'http://homologacao.exemplo.com/webhook';
        Http::fake([$url => Http::response('', 200)]);
        $canal = $this->canal(['webhook_url' => $url, 'modo_teste' => false]);
        $mensagem = $this->pendente($canal);

        $this->assertSame(ResultadoEnvio::REAGENDADO, $this->enviador()->enviar($mensagem)->situacao);

        $this->assertSame('A URL do webhook precisa ser https:// fora do modo teste.', $mensagem->refresh()->ultimo_erro);
        Http::assertNothingSent();

        $canal->update(['modo_teste' => true]);
        $emTeste = $this->pendente($canal);

        $this->assertTrue($this->enviador()->enviar($emTeste)->foiEnviado());
        Http::assertSentCount(1);
    }

    public function test_erro_gravado_e_notificado_nao_mostra_a_url_do_canal(): void
    {
        Notification::fake();
        $gestor = User::factory()->admin()->create(['name_first' => 'Gestor']);
        $url = 'https://usuario:senha@app.exemplo.com/webhook?token=abc123';
        Http::fake(fn () => throw new ConnectionException(
            'cURL error 7: Failed to connect to app.exemplo.com port 443 for https://usuario:***@app.exemplo.com/webhook?token=abc123 (URL '.$url.')',
        ));
        $mensagem = $this->pendente($this->canal(['webhook_url' => $url]), atributos: ['tentativas' => 4]);

        $resultado = $this->enviador()->enviar($mensagem);

        $erro = $mensagem->refresh()->ultimo_erro;
        $this->assertSame($erro, $resultado->erro);
        $this->assertStringNotContainsString('abc123', $erro);
        $this->assertStringNotContainsString('senha', $erro);
        $this->assertStringNotContainsString('usuario', $erro);
        $this->assertStringContainsString('[URL do webhook]', $erro);
        Notification::assertSentTo($gestor, function (MensagemIntegracaoFalhouNotification $notificacao) use ($gestor): bool {
            $corpo = $notificacao->toDatabase($gestor)['body'];

            return str_contains($corpo, '[URL do webhook]') && ! str_contains($corpo, 'abc123') && ! str_contains($corpo, 'senha');
        });
    }

    public function test_mascarar_url_cobre_a_url_sem_query_string(): void
    {
        $this->assertSame(
            'Falhou em [URL do webhook] e em [URL do webhook].',
            EnviadorDeWebhook::mascararUrl('Falhou em https://app.exemplo.com/webhook?token=x e em https://app.exemplo.com/webhook.', 'https://app.exemplo.com/webhook?token=x'),
        );
    }

    public function test_falha_de_conexao_trava_o_envio_imediato_do_canal_por_60_segundos(): void
    {
        $this->travelTo('2026-12-12 20:00:00');
        $foraDoAr = true;
        Http::fake([
            self::URL => function () use (&$foraDoAr) {
                if ($foraDoAr) {
                    throw new ConnectionException('cURL error 28: Operation timed out');
                }

                return Http::response('', 200);
            },
            'https://outro.exemplo.com/webhook' => Http::response('', 200),
        ]);
        $canal = $this->canal();
        $primeira = $this->pendente($canal);
        $segunda = $this->pendente($canal);
        $deOutroCanal = $this->pendente($this->canal(['webhook_url' => 'https://outro.exemplo.com/webhook']));

        $this->enviador()->enviar($primeira);
        $this->assertTrue(EnviadorDeWebhook::canalSemConexao($canal->id));
        $foraDoAr = false;

        $this->rodarJob($segunda);
        $this->rodarJob($deOutroCanal);

        $segunda->refresh();
        $this->assertSame(StatusMensagemEnum::PENDENTE, $segunda->status);
        $this->assertSame(0, $segunda->tentativas);
        $this->assertNull($segunda->proxima_tentativa_em);
        $this->assertSame(StatusMensagemEnum::ENVIADO, $deOutroCanal->refresh()->status);

        $this->artisan('integracao:enviar-mensagens')->assertSuccessful();

        $this->assertSame(StatusMensagemEnum::ENVIADO, $segunda->refresh()->status);
        $this->assertFalse(EnviadorDeWebhook::canalSemConexao($canal->id));
    }

    public function test_trava_de_conexao_expira_em_60_segundos_e_nao_vale_para_o_reenvio(): void
    {
        $this->travelTo('2026-12-12 20:00:00');
        Http::fake([self::URL => Http::response('', 200)]);
        $canal = $this->canal();
        $travar = fn () => Cache::put(EnviadorDeWebhook::CHAVE_SEM_CONEXAO.$canal->id, true, now()->addSeconds(EnviadorDeWebhook::SEGUNDOS_SEM_CONEXAO));
        $falhou = IntegracaoMensagem::factory()->saida(EventoIntegracaoEnum::LOJA_ABERTA)->falhou()->create(['canal_id' => $canal->id]);
        $pendente = $this->pendente($canal);

        $travar();
        $this->assertTrue($this->enviador()->reenviar($falhou)->foiEnviado());
        $this->assertFalse(EnviadorDeWebhook::canalSemConexao($canal->id), 'O envio que deu certo solta a trava.');

        $travar();
        $this->rodarJob($pendente);
        $this->assertSame(StatusMensagemEnum::PENDENTE, $pendente->refresh()->status);

        $this->travel(61)->seconds();
        $this->rodarJob($pendente);

        $this->assertSame(StatusMensagemEnum::ENVIADO, $pendente->refresh()->status);
    }

    private function rodarJob(IntegracaoMensagem $mensagem): void
    {
        (new EnviarMensagemIntegracaoJob($mensagem->id))->handle($this->enviador());
    }
}

<?php

namespace Tests\Feature\Integracao;

use App\Enums\EventoIntegracaoEnum;
use App\Enums\PedidoOrigemEnum;
use App\Enums\StatusMensagemEnum;
use App\Enums\StatusPedidoEnum;
use App\Models\CanalIntegracao;
use App\Models\IntegracaoMensagem;
use App\Models\Pedido;
use App\Services\Integracao\Saida\EnviadorDeWebhook;
use App\Services\Integracao\Saida\ResultadoEnvio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

/**
 * integracao:enviar-mensagens: envia as saídas pendentes e vencidas dos canais
 * ativos, em ordem de id, até o --limite (D31, D32, D36, D37).
 */
class EnviarMensagensIntegracaoCommandTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://app.exemplo.com/webhook';

    private function canal(array $atributos = []): CanalIntegracao
    {
        return CanalIntegracao::factory()->create($atributos + ['webhook_url' => self::URL, 'webhook_segredo' => 'segredo']);
    }

    private function pendente(CanalIntegracao $canal, EventoIntegracaoEnum $evento = EventoIntegracaoEnum::LOJA_FECHADA, array $atributos = []): IntegracaoMensagem
    {
        return IntegracaoMensagem::factory()->saida($evento)->pendente()->create($atributos + ['canal_id' => $canal->id]);
    }

    public function test_respeita_o_limite_e_ignora_as_nao_vencidas_e_as_de_canal_inativo(): void
    {
        Http::preventStrayRequests();
        Http::fake([self::URL => Http::response('', 200)]);
        $canal = $this->canal();
        $primeira = $this->pendente($canal);
        $segunda = $this->pendente($canal);
        $terceira = $this->pendente($canal);
        $naoVencida = $this->pendente($canal, atributos: ['tentativas' => 1, 'proxima_tentativa_em' => now()->addMinute()]);
        $deCanalInativo = $this->pendente($this->canal(['ativo' => false]));

        $this->artisan('integracao:enviar-mensagens', ['--limite' => 2])
            ->expectsOutput('Enviadas: 2. Reagendadas: 0. Falharam: 0. Puladas: 0.')
            ->assertSuccessful();

        $this->assertSame(StatusMensagemEnum::ENVIADO, $primeira->refresh()->status);
        $this->assertSame(StatusMensagemEnum::ENVIADO, $segunda->refresh()->status);
        $this->assertSame(StatusMensagemEnum::PENDENTE, $terceira->refresh()->status);

        $this->artisan('integracao:enviar-mensagens')
            ->expectsOutput('Enviadas: 1. Reagendadas: 0. Falharam: 0. Puladas: 0.')
            ->assertSuccessful();

        $this->assertSame(StatusMensagemEnum::ENVIADO, $terceira->refresh()->status);
        $this->assertSame(StatusMensagemEnum::PENDENTE, $naoVencida->refresh()->status);
        $this->assertSame(1, $naoVencida->tentativas);
        $this->assertSame(StatusMensagemEnum::PENDENTE, $deCanalInativo->refresh()->status);
        $this->assertSame(0, $deCanalInativo->tentativas);
        Http::assertSentCount(3);
    }

    public function test_mensagem_do_pedido_atras_de_uma_anterior_em_espera_fica_de_fora(): void
    {
        Http::preventStrayRequests();
        Http::fake([self::URL => Http::response('', 200)]);
        $canal = $this->canal();
        $pedido = Pedido::create(['pedido_status' => StatusPedidoEnum::ABERTO->value, 'pedido_origem' => PedidoOrigemEnum::APP_PARCEIRO]);
        $aceito = $this->pendente($canal, EventoIntegracaoEnum::PEDIDO_ACEITO, ['pedido_id' => $pedido->id, 'tentativas' => 1, 'proxima_tentativa_em' => now()->addMinutes(5)]);
        $emPreparo = $this->pendente($canal, EventoIntegracaoEnum::PEDIDO_EM_PREPARO, ['pedido_id' => $pedido->id]);

        $this->artisan('integracao:enviar-mensagens')
            ->expectsOutput('Enviadas: 0. Reagendadas: 0. Falharam: 0. Puladas: 0.')
            ->assertSuccessful();

        Http::assertNothingSent();

        $this->travel(5)->minutes();

        $this->artisan('integracao:enviar-mensagens')
            ->expectsOutput('Enviadas: 2. Reagendadas: 0. Falharam: 0. Puladas: 0.')
            ->assertSuccessful();

        $this->assertSame(StatusMensagemEnum::ENVIADO, $aceito->refresh()->status);
        $this->assertSame(StatusMensagemEnum::ENVIADO, $emPreparo->refresh()->status);
        $this->assertSame(['pedido.aceito', 'pedido.em_preparo'], Http::recorded()->map(fn (array $par): string => $par[0]->header('X-Evento')[0])->all());
        Http::assertSent(fn (Request $request): bool => $request->header('X-Tentativa')[0] === '2');
    }

    public function test_evento_de_pedido_de_teste_atras_de_um_anterior_em_espera_fica_de_fora(): void
    {
        Http::preventStrayRequests();
        Http::fake([self::URL => Http::response('', 200)]);
        $canal = $this->canal(['modo_teste' => true]);
        $deTeste = fn (EventoIntegracaoEnum $evento, string $idExterno, array $atributos = []): IntegracaoMensagem => $this->pendente($canal, $evento, $atributos + [
            'payload' => ['evento' => $evento->value, 'id_evento' => (string) Str::uuid(), 'ocorrido_em' => now()->toIso8601String(), 'dados' => ['pedido_id' => null, 'id_externo' => $idExterno]],
        ]);
        $aceito = $deTeste(EventoIntegracaoEnum::PEDIDO_ACEITO, 'APPX-1', ['tentativas' => 1, 'proxima_tentativa_em' => now()->addMinutes(5)]);
        $emPreparo = $deTeste(EventoIntegracaoEnum::PEDIDO_EM_PREPARO, 'APPX-1');
        $deOutroPedido = $deTeste(EventoIntegracaoEnum::PEDIDO_EM_PREPARO, 'APPX-2');

        $this->artisan('integracao:enviar-mensagens')
            ->expectsOutput('Enviadas: 1. Reagendadas: 0. Falharam: 0. Puladas: 0.')
            ->assertSuccessful();

        $this->assertSame(StatusMensagemEnum::PENDENTE, $emPreparo->refresh()->status);
        $this->assertSame(0, $emPreparo->tentativas);
        $this->assertSame(StatusMensagemEnum::ENVIADO, $deOutroPedido->refresh()->status);

        $this->travel(5)->minutes();

        $this->artisan('integracao:enviar-mensagens')
            ->expectsOutput('Enviadas: 2. Reagendadas: 0. Falharam: 0. Puladas: 0.')
            ->assertSuccessful();

        $this->assertSame(StatusMensagemEnum::ENVIADO, $aceito->refresh()->status);
        $this->assertSame(['pedido.em_preparo', 'pedido.aceito', 'pedido.em_preparo'], Http::recorded()->map(fn (array $par): string => $par[0]->header('X-Evento')[0])->all());
    }

    public function test_segredo_que_nao_decifra_conta_a_tentativa_e_o_lote_segue_com_as_outras(): void
    {
        Exceptions::fake();
        Http::preventStrayRequests();
        Http::fake([self::URL => Http::response('', 200)]);
        $corrompido = $this->canal();
        DB::table('canais_integracao')->where('id', $corrompido->id)->update(['webhook_segredo' => 'nao-e-um-valor-cifrado']);
        $doCorrompido = $this->pendente($corrompido);
        $outra = $this->pendente($this->canal());

        $this->artisan('integracao:enviar-mensagens')
            ->expectsOutput('Enviadas: 1. Reagendadas: 1. Falharam: 0. Puladas: 0.')
            ->assertSuccessful();

        $doCorrompido->refresh();
        $this->assertSame(StatusMensagemEnum::PENDENTE, $doCorrompido->status);
        $this->assertSame(1, $doCorrompido->tentativas);
        $this->assertNotNull($doCorrompido->ultimo_erro);
        $this->assertSame(StatusMensagemEnum::ENVIADO, $outra->refresh()->status);
        Http::assertSentCount(1);
    }

    public function test_erro_que_escapa_do_enviador_e_reportado_conta_como_falha_e_o_lote_segue(): void
    {
        Exceptions::fake();
        $canal = $this->canal();
        $primeira = $this->pendente($canal);
        $this->pendente($canal);
        $this->mock(EnviadorDeWebhook::class, function (MockInterface $mock) use ($primeira): void {
            $mock->shouldReceive('enviar')->twice()->andReturnUsing(function (IntegracaoMensagem $mensagem) use ($primeira): ResultadoEnvio {
                if ($mensagem->is($primeira)) {
                    throw new RuntimeException('Banco fora do ar');
                }

                return new ResultadoEnvio(ResultadoEnvio::ENVIADO, 200);
            });
        });

        $this->artisan('integracao:enviar-mensagens')
            ->expectsOutput('Enviadas: 1. Reagendadas: 0. Falharam: 1. Puladas: 0.')
            ->assertSuccessful();

        Exceptions::assertReported(fn (RuntimeException $erro): bool => $erro->getMessage() === 'Banco fora do ar');
    }
}

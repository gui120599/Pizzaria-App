<?php

namespace Tests\Feature\Integracao;

use App\Enums\DirecaoMensagemEnum;
use App\Enums\EventoIntegracaoEnum;
use App\Enums\PedidoOrigemEnum;
use App\Enums\StatusMensagemEnum;
use App\Enums\StatusPedidoEnum;
use App\Jobs\EnviarMensagemIntegracaoJob;
use App\Models\CanalIntegracao;
use App\Models\IntegracaoMensagem;
use App\Models\Pedido;
use App\Services\Integracao\Saida\PublicadorDeEventos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class PublicadorDeEventosTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
    }

    private function canalComWebhook(array $atributos = []): CanalIntegracao
    {
        return CanalIntegracao::factory()->create($atributos + [
            'webhook_url' => 'https://app.exemplo.com/webhook',
            'webhook_segredo' => 'segredo',
        ]);
    }

    private function publicar(CanalIntegracao $canal, EventoIntegracaoEnum $evento, array $dados = [], ?int $pedidoId = null): ?IntegracaoMensagem
    {
        return app(PublicadorDeEventos::class)->publicar($canal, $evento, $dados, $pedidoId);
    }

    public function test_canal_sem_webhook_nao_grava_nem_envia(): void
    {
        $canal = CanalIntegracao::factory()->create(['webhook_url' => null]);

        $this->assertNull($this->publicar($canal, EventoIntegracaoEnum::LOJA_ABERTA));

        $this->assertSame(0, IntegracaoMensagem::count());
        Bus::assertNotDispatchedAfterResponse(EnviarMensagemIntegracaoJob::class);
    }

    public function test_canal_inativo_nao_grava_nem_envia(): void
    {
        $canal = $this->canalComWebhook(['ativo' => false]);

        $this->assertNull($this->publicar($canal, EventoIntegracaoEnum::LOJA_ABERTA));

        $this->assertSame(0, IntegracaoMensagem::count());
        Bus::assertNotDispatchedAfterResponse(EnviarMensagemIntegracaoJob::class);
    }

    public function test_grava_a_pendente_com_o_corpo_do_contrato_e_agenda_o_envio(): void
    {
        $this->travelTo('2026-12-12 20:31:05');
        $canal = $this->canalComWebhook();
        $pedido = Pedido::create(['pedido_status' => StatusPedidoEnum::ABERTO->value, 'pedido_origem' => PedidoOrigemEnum::APP_PARCEIRO]);

        $mensagem = $this->publicar($canal, EventoIntegracaoEnum::PEDIDO_ACEITO, ['id_externo' => 'A-1001', 'status' => 'aceito'], $pedido->id);

        $mensagem = $mensagem->fresh();
        $this->assertSame($canal->id, $mensagem->canal_id);
        $this->assertSame($pedido->id, $mensagem->pedido_id);
        $this->assertSame(DirecaoMensagemEnum::SAIDA, $mensagem->direcao);
        $this->assertSame('pedido.aceito', $mensagem->tipo);
        $this->assertSame(StatusMensagemEnum::PENDENTE, $mensagem->status);
        $this->assertSame(0, $mensagem->tentativas);
        $this->assertNull($mensagem->proxima_tentativa_em);

        $this->assertEqualsCanonicalizing(['evento', 'id_evento', 'ocorrido_em', 'dados'], array_keys($mensagem->payload));
        $this->assertSame('pedido.aceito', $mensagem->payload['evento']);
        $this->assertTrue(Str::isUuid($mensagem->payload['id_evento']));
        $this->assertSame('2026-12-12T20:31:05-03:00', $mensagem->payload['ocorrido_em']);
        $this->assertEquals(['id_externo' => 'A-1001', 'status' => 'aceito'], $mensagem->payload['dados']);

        Bus::assertDispatchedAfterResponse(EnviarMensagemIntegracaoJob::class, fn (EnviarMensagemIntegracaoJob $job): bool => $job->mensagemId === $mensagem->id);
    }

    public function test_catalogo_atualizado_substitui_a_pendente_do_mesmo_canal(): void
    {
        $canal = $this->canalComWebhook();
        $pendente = IntegracaoMensagem::factory()
            ->saida(EventoIntegracaoEnum::CATALOGO_ATUALIZADO)
            ->pendente()
            ->create(['canal_id' => $canal->id, 'tentativas' => 2, 'proxima_tentativa_em' => now()->addMinutes(5)]);
        $idEventoAntigo = $pendente->payload['id_evento'];

        $mensagem = $this->publicar($canal, EventoIntegracaoEnum::CATALOGO_ATUALIZADO, ['versao' => 'nova']);

        $this->assertSame($pendente->id, $mensagem->id);
        $this->assertSame(1, IntegracaoMensagem::count());

        $pendente->refresh();
        $this->assertSame(['versao' => 'nova'], $pendente->payload['dados']);
        $this->assertNotSame($idEventoAntigo, $pendente->payload['id_evento']);
        $this->assertSame(StatusMensagemEnum::PENDENTE, $pendente->status);
        $this->assertSame(2, $pendente->tentativas);
        $this->assertNotNull($pendente->proxima_tentativa_em);
    }

    public function test_catalogo_atualizado_nao_substitui_a_ja_enviada_nem_a_de_outro_canal(): void
    {
        $canal = $this->canalComWebhook();
        IntegracaoMensagem::factory()->saida(EventoIntegracaoEnum::CATALOGO_ATUALIZADO)->create(['canal_id' => $canal->id]);
        IntegracaoMensagem::factory()->saida(EventoIntegracaoEnum::CATALOGO_ATUALIZADO)->pendente()->create();

        $mensagem = $this->publicar($canal, EventoIntegracaoEnum::CATALOGO_ATUALIZADO, ['versao' => 'nova']);

        $this->assertSame(3, IntegracaoMensagem::count());
        $this->assertTrue($mensagem->wasRecentlyCreated);
    }

    public function test_eventos_de_pedido_nao_se_substituem(): void
    {
        $canal = $this->canalComWebhook();

        $this->publicar($canal, EventoIntegracaoEnum::PEDIDO_ACEITO);
        $this->publicar($canal, EventoIntegracaoEnum::PEDIDO_EM_PREPARO);

        $this->assertSame(2, IntegracaoMensagem::where('status', StatusMensagemEnum::PENDENTE)->count());
    }

    public function test_envio_so_e_agendado_depois_do_commit(): void
    {
        $canal = $this->canalComWebhook();

        DB::transaction(function () use ($canal): void {
            $this->publicar($canal, EventoIntegracaoEnum::LOJA_FECHADA);

            Bus::assertNotDispatchedAfterResponse(EnviarMensagemIntegracaoJob::class);
        });

        Bus::assertDispatchedAfterResponseTimes(EnviarMensagemIntegracaoJob::class, 1);
    }

    public function test_rollback_nao_grava_nem_agenda_o_envio(): void
    {
        $canal = $this->canalComWebhook();

        try {
            DB::transaction(function () use ($canal): void {
                $this->publicar($canal, EventoIntegracaoEnum::LOJA_FECHADA);

                throw new RuntimeException('fato desfeito');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(0, IntegracaoMensagem::count());
        Bus::assertNotDispatchedAfterResponse(EnviarMensagemIntegracaoJob::class);
    }
}

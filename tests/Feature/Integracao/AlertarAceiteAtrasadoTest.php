<?php

namespace Tests\Feature\Integracao;

use App\Enums\PedidoOrigemEnum;
use App\Enums\StatusPedidoEnum;
use App\Models\CanalIntegracao;
use App\Models\Pedido;
use App\Models\Produto;
use App\Models\User;
use App\Notifications\Integracao\AceiteAtrasadoNotification;
use App\Services\Integracao\Pedidos\CriadorDePedidoExterno;
use App\Services\PedidoStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\Support\CenarioPedidoExterno;
use Tests\TestCase;

/**
 * D29: integracao:alertar-aceite avisa os gestores, uma vez por pedido,
 * quando o pedido de app passa do minutos_alerta_aceite do canal em INICIADO.
 */
class AlertarAceiteAtrasadoTest extends TestCase
{
    use CenarioPedidoExterno, RefreshDatabase;

    private Produto $calabresa;

    private User $gerente;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-12 20:00:00');
        Notification::fake();

        $this->gerente = User::factory()->gerente()->create(['name_first' => 'Gerente']);
        $this->canal = CanalIntegracao::factory()->create(['nome' => 'AppX', 'minutos_alerta_aceite' => 5]);
        $this->calabresa = $this->produto($this->categoria('Pizza Grande'), 'Calabresa');
        $this->publicar($this->calabresa, 50.00);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function pedidoDoApp(string $idExterno = 'APPX-1'): Pedido
    {
        $dados = $this->pedido([$this->item($this->calabresa, 50.00)], subtotal: 50.00);
        $dados['id_externo'] = $idExterno;

        return app(CriadorDePedidoExterno::class)->criar($this->canal->refresh(), $dados)->pedido;
    }

    public function test_avisa_so_depois_do_limite_do_canal_uma_vez_e_sem_mudar_o_status(): void
    {
        $pedido = $this->pedidoDoApp();

        Carbon::setTestNow('2026-12-12 20:05:00');
        $this->artisan('integracao:alertar-aceite')->assertSuccessful();
        Notification::assertNothingSent();

        Carbon::setTestNow('2026-12-12 20:07:00');
        $this->artisan('integracao:alertar-aceite')->assertSuccessful();
        $this->artisan('integracao:alertar-aceite')->assertSuccessful();

        Notification::assertSentToTimes($this->gerente, AceiteAtrasadoNotification::class, 1);
        Notification::assertSentTo($this->gerente, function (AceiteAtrasadoNotification $notificacao) use ($pedido): bool {
            $corpo = $notificacao->toDatabase($this->gerente)['body'];

            return $notificacao->pedido->is($pedido)
                && str_contains($corpo, 'AppX')
                && str_contains($corpo, "#{$pedido->id}")
                && str_contains($corpo, '7 min');
        });
        $this->assertSame(StatusPedidoEnum::INICIADO->value, $pedido->refresh()->pedido_status);
    }

    public function test_respeita_o_limite_de_cada_canal(): void
    {
        $this->pedidoDoApp();
        $this->canal = CanalIntegracao::factory()->create(['nome' => 'AppY', 'minutos_alerta_aceite' => 15]);
        $this->publicar($this->calabresa, 50.00);
        $doAppY = $this->pedidoDoApp('APPY-1');

        Carbon::setTestNow('2026-12-12 20:10:00');
        $this->artisan('integracao:alertar-aceite')->assertSuccessful();

        Notification::assertSentToTimes($this->gerente, AceiteAtrasadoNotification::class, 1);
        Notification::assertNotSentTo($this->gerente, AceiteAtrasadoNotification::class, fn (AceiteAtrasadoNotification $n): bool => $n->pedido->is($doAppY));
    }

    public function test_ignora_pedido_ja_aceito_e_pedido_do_cardapio(): void
    {
        $aceito = $this->pedidoDoApp();
        app(PedidoStatusService::class)->confirmar($aceito);
        Pedido::create([
            'pedido_status' => StatusPedidoEnum::INICIADO->value,
            'pedido_origem' => PedidoOrigemEnum::CARDAPIO,
            'pedido_datahora_abertura' => Carbon::now(),
        ]);

        Carbon::setTestNow('2026-12-12 21:00:00');
        $this->artisan('integracao:alertar-aceite')->assertSuccessful();

        Notification::assertNothingSent();
    }
}

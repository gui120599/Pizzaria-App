<?php

namespace Tests\Feature\Integracao;

use App\Enums\PedidoOrigemEnum;
use App\Enums\StatusPedidoEnum;
use App\Models\CanalIntegracao;
use App\Models\Pedido;
use App\Models\PedidoExterno;
use App\Services\Integracao\Pedidos\StatusExternoPedido;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PedidoExternoTest extends TestCase
{
    use RefreshDatabase;

    private function pedidoDeApp(StatusPedidoEnum $status = StatusPedidoEnum::INICIADO): Pedido
    {
        return Pedido::create([
            'pedido_status' => $status->value,
            'pedido_origem' => PedidoOrigemEnum::APP_PARCEIRO,
        ]);
    }

    public function test_id_externo_repetido_no_mesmo_canal_e_recusado_pelo_banco(): void
    {
        $canal = CanalIntegracao::factory()->create();
        PedidoExterno::factory()->doCanal($canal)->create(['id_externo' => 'APPX-1']);

        $this->expectException(UniqueConstraintViolationException::class);

        PedidoExterno::factory()->doCanal($canal)->create(['id_externo' => 'APPX-1']);
    }

    public function test_mesmo_id_externo_em_outro_canal_e_aceito(): void
    {
        PedidoExterno::factory()->create(['id_externo' => 'APPX-1']);
        $doOutroCanal = PedidoExterno::factory()->create(['id_externo' => 'APPX-1']);

        $this->assertTrue($doOutroCanal->exists);
        $this->assertSame(2, PedidoExterno::where('id_externo', 'APPX-1')->count());
    }

    public function test_pedido_acessa_os_dados_do_app(): void
    {
        $pedido = $this->pedidoDeApp();
        $externo = PedidoExterno::factory()->doPedido($pedido)->create();

        $this->assertTrue($pedido->pedidoExterno->is($externo));
        $this->assertTrue($externo->pedido->is($pedido));
    }

    /** @return array<string, array{StatusPedidoEnum, string}> */
    public static function statusSemCancelamento(): array
    {
        return [
            'iniciado' => [StatusPedidoEnum::INICIADO, 'aguardando_aceite'],
            'aberto' => [StatusPedidoEnum::ABERTO, 'aceito'],
            'preparando' => [StatusPedidoEnum::PREPARANDO, 'em_preparo'],
            'pronto' => [StatusPedidoEnum::PRONTO, 'pronto'],
            'em transporte' => [StatusPedidoEnum::EM_TRANSPORTE, 'retirado'],
            'entregue' => [StatusPedidoEnum::ENTREGUE, 'retirado'],
            'finalizado' => [StatusPedidoEnum::FINALIZADO, 'concluido'],
        ];
    }

    #[DataProvider('statusSemCancelamento')]
    public function test_status_do_erp_vira_o_status_do_contrato(StatusPedidoEnum $status, string $esperado): void
    {
        $this->assertSame($esperado, StatusExternoPedido::de($this->pedidoDeApp($status)));
    }

    public function test_cancelado_sem_ter_sido_aceito_e_recusado(): void
    {
        $pedido = $this->pedidoDeApp();
        $pedido->update(['pedido_status' => StatusPedidoEnum::CANCELADO->value]);

        $this->assertSame('recusado', StatusExternoPedido::de($pedido->refresh()));
    }

    public function test_cancelado_depois_do_aceite_e_cancelado(): void
    {
        $pedido = $this->pedidoDeApp();
        $pedido->update(['pedido_status' => StatusPedidoEnum::ABERTO->value]);
        $pedido->update(['pedido_status' => StatusPedidoEnum::CANCELADO->value]);

        $this->assertSame('cancelado', StatusExternoPedido::de($pedido->refresh()));
    }

    public function test_origem_app_parceiro_tem_rotulo_e_aguarda_confirmacao(): void
    {
        $this->assertSame('App de delivery', PedidoOrigemEnum::APP_PARCEIRO->label());
        $this->assertSame(['cardapio', 'app_parceiro'], PedidoOrigemEnum::aguardamConfirmacao());
    }
}

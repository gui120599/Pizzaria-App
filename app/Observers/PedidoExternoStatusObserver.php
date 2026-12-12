<?php

namespace App\Observers;

use App\Enums\StatusPedidoEnum;
use App\Models\Pedido;
use App\Models\PedidoExterno;
use App\Services\Integracao\Pedidos\FinalizadorVendaPedidoExterno;
use Illuminate\Support\Facades\DB;

/**
 * Pedido de app de delivery (origem APP_PARCEIRO): a cada troca de
 * pedido_status, acerta o status do contrato em pedidos_externos (D27), e no
 * "Retirado" (ENTREGUE) cria e finaliza a venda depois do commit (D23,
 * FinalizadorVendaPedidoExterno). A Fase 3 publica os webhooks no mesmo ponto.
 *
 * Registrado depois de HistoricoStatusPedidoObserver em EventServiceProvider:
 * o mapa de CANCELADO (recusado × cancelado) lê o histórico, que precisa já
 * ter a transição atual.
 */
class PedidoExternoStatusObserver
{
    public function updated(Pedido $pedido): void
    {
        if (! $pedido->wasChanged('pedido_status') || ! $pedido->ehDeAppParceiro()) {
            return;
        }

        self::sincronizar($pedido);

        if ($pedido->pedido_status === StatusPedidoEnum::ENTREGUE->value) {
            $pedidoId = $pedido->id;

            DB::afterCommit(function () use ($pedidoId): void {
                $pedido = Pedido::find($pedidoId);

                if ($pedido !== null) {
                    app(FinalizadorVendaPedidoExterno::class)->finalizar($pedido);
                }
            });
        }
    }

    /**
     * Acerta o status_externo do pedido de app (os demais pedidos passam
     * direto). Também chamado à mão pelos caminhos que gravam o status com
     * updateQuietly e por isso não disparam este observer:
     * VendaObserver::finalizarPedidosEMesas() (ENTREGUE → FINALIZADO) e
     * PedidoStatusService::cancelarEntregue().
     */
    public static function sincronizar(Pedido $pedido): void
    {
        if (! $pedido->ehDeAppParceiro()) {
            return;
        }

        PedidoExterno::where('pedido_id', $pedido->id)->first()?->sincronizarStatus($pedido);
    }
}

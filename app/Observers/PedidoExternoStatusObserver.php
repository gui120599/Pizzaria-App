<?php

namespace App\Observers;

use App\Enums\StatusPedidoEnum;
use App\Models\Pedido;
use App\Models\PedidoExterno;
use App\Notifications\Integracao\VendaPedidoAppFalhouNotification;
use App\Services\Cozinha\ProducaoService;
use App\Services\Integracao\Pedidos\FinalizadorVendaPedidoExterno;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Pedido de app de delivery (origem APP_PARCEIRO): a cada troca de
 * pedido_status, acerta o status do contrato em pedidos_externos (D27), e no
 * "Retirado" (ENTREGUE) cria e finaliza a venda depois do commit (D23,
 * FinalizadorVendaPedidoExterno). Se a venda não sai, avisa os gestores
 * (avisarVendaNaoCriada). A Fase 3 publica os webhooks no mesmo ponto.
 *
 * Registrado depois de HistoricoStatusPedidoObserver em EventServiceProvider:
 * o mapa de CANCELADO (recusado × cancelado) lê o histórico, que precisa já
 * ter a transição atual.
 */
class PedidoExternoStatusObserver
{
    /** Prefixo da chave de cache do aviso de venda não criada (dedupe por pedido). */
    public const CHAVE_AVISO_VENDA = 'integracao:venda-app-falhou-notificado:';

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

                if ($pedido === null) {
                    return;
                }

                $motivo = app(FinalizadorVendaPedidoExterno::class)->finalizar($pedido);

                if ($motivo !== null) {
                    self::avisarVendaNaoCriada($pedido->refresh(), $motivo);
                }
            });
        }
    }

    /**
     * A venda do "Retirado" falhou: avisa os gestores por notificação de banco
     * (VendaPedidoAppFalhouNotification), uma vez por pedido por hora
     * (Cache::add). Só avisa se o pedido continua retirado sem venda: se
     * outro caminho já o concluiu ou desfez o "Retirado", não há o que fazer.
     *
     * O integracao:finalizar-pedidos agendado (a cada 5 min) não notifica: só
     * tenta de novo e lista as falhas; o aviso é este, no "Retirado".
     *
     * @return bool se a notificação foi enviada agora
     */
    public static function avisarVendaNaoCriada(Pedido $pedido, string $motivo): bool
    {
        if ($pedido->status() !== StatusPedidoEnum::ENTREGUE || $pedido->pedido_venda_id !== null) {
            return false;
        }

        if (! Cache::add(self::CHAVE_AVISO_VENDA.$pedido->id, true, now()->addHour())) {
            return false;
        }

        $canal = PedidoExterno::where('pedido_id', $pedido->id)
            ->with(['canal' => fn ($query) => $query->withTrashed()->select(['id', 'nome'])])
            ->first()?->canal?->nome;

        Notification::send(ProducaoService::gestores(), new VendaPedidoAppFalhouNotification($pedido, $canal ?? 'de delivery', $motivo));

        return true;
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

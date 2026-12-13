<?php

namespace App\Notifications\Integracao;

use App\Models\Pedido;
use App\Models\User;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Notifications\Notification;

/**
 * Gestores: pedido de app de delivery retirado (ENTREGUE) cuja venda não foi
 * criada no "Retirado" (D23), com o motivo devolvido pelo
 * FinalizadorVendaPedidoExterno. Enviada pelo PedidoExternoStatusObserver,
 * uma vez por pedido por hora.
 */
class VendaPedidoAppFalhouNotification extends Notification
{
    public function __construct(
        public readonly Pedido $pedido,
        public readonly string $canal,
        public readonly string $motivo,
    ) {}

    /** @return array<int, string> */
    public function via(User $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(User $notifiable): array
    {
        return FilamentNotification::make()
            ->title('Pedido de app retirado sem venda')
            ->body("Pedido #{$this->pedido->id} do app {$this->canal} retirado sem venda: ".rtrim($this->motivo, '. ').'. Configure e rode integracao:finalizar-pedidos ou aguarde a nova tentativa.')
            ->icon(Heroicon::OutlinedExclamationTriangle)
            ->iconColor('danger')
            ->getDatabaseMessage();
    }
}

<?php

namespace App\Notifications\Integracao;

use App\Models\Pedido;
use App\Models\User;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Notifications\Notification;

/**
 * Gestores: pedido de app de delivery esperando aceite além do
 * minutos_alerta_aceite do canal (integracao:alertar-aceite, D29).
 */
class AceiteAtrasadoNotification extends Notification
{
    public function __construct(
        public readonly Pedido $pedido,
        public readonly string $canal,
        public readonly int $minutos,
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
            ->title('Pedido de app aguardando aceite')
            ->body("{$this->canal}: o pedido #{$this->pedido->id} espera aceite há {$this->minutos} min. Aceite ou recuse no Painel de Pedidos.")
            ->icon(Heroicon::OutlinedBellAlert)
            ->iconColor('danger')
            ->getDatabaseMessage();
    }
}

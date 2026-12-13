<?php

namespace App\Notifications\Integracao;

use App\Enums\EventoIntegracaoEnum;
use App\Models\IntegracaoMensagem;
use App\Models\User;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Notifications\Notification;

/**
 * Gestores: aviso ao app de delivery (webhook de saída) que esgotou as
 * tentativas e virou `falhou` (D41). Enviada pelo EnviadorDeWebhook, no
 * máximo uma por canal por hora.
 */
class MensagemIntegracaoFalhouNotification extends Notification
{
    public function __construct(
        public readonly IntegracaoMensagem $mensagem,
        public readonly string $canal,
        public readonly string $erro,
    ) {}

    /** @return array<int, string> */
    public function via(User $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(User $notifiable): array
    {
        $evento = EventoIntegracaoEnum::tryFrom((string) $this->mensagem->tipo)?->label() ?? $this->mensagem->tipo;

        return FilamentNotification::make()
            ->title('Aviso ao app de delivery falhou')
            ->body("O aviso \"{$evento}\" (mensagem #{$this->mensagem->id}) para o app {$this->canal} não foi entregue depois de {$this->mensagem->tentativas} tentativa(s): ".rtrim($this->erro, '. ').'. Confira a URL do webhook do canal e reenvie a mensagem.')
            ->icon(Heroicon::OutlinedExclamationTriangle)
            ->iconColor('danger')
            ->getDatabaseMessage();
    }
}

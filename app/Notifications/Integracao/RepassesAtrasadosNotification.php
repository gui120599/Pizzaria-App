<?php

namespace App\Notifications\Integracao;

use App\Filament\Pages\AReceberApps;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Notifications\Notification;

/**
 * Gestores: app de delivery com pedidos sem repasse há mais de alguns dias
 * além da data prevista (integracao:avisar-repasses-atrasados, D61). Uma por
 * canal por dia.
 */
class RepassesAtrasadosNotification extends Notification
{
    public function __construct(
        public readonly string $canal,
        public readonly int $pedidos,
        public readonly float $bruto,
        public readonly int $diasAtrasoMaximo,
        public readonly int $toleranciaDias,
    ) {}

    /** @return array<int, string> */
    public function via(User $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(User $notifiable): array
    {
        $pedidos = $this->pedidos === 1 ? '1 pedido' : "{$this->pedidos} pedidos";
        $passaram = $this->pedidos === 1 ? 'passou' : 'passaram';
        $valor = number_format($this->bruto, 2, ',', '.');

        return FilamentNotification::make()
            ->title("Repasse atrasado: {$this->canal}")
            ->body("{$pedidos} (R$ {$valor}) {$passaram} mais de {$this->toleranciaDias} dias da data prevista de repasse, o mais antigo há {$this->diasAtrasoMaximo} dias. Confira o extrato do app e lance o repasse.")
            ->icon(Heroicon::OutlinedBanknotes)
            ->iconColor('warning')
            ->actions([
                Action::make('abrir')->label('A receber dos apps')->url(AReceberApps::getUrl(panel: 'admin'))->markAsRead(),
            ])
            ->getDatabaseMessage();
    }
}

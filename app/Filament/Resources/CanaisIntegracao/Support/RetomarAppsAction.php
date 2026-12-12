<?php

namespace App\Filament\Resources\CanaisIntegracao\Support;

use App\Models\CanalIntegracao;
use App\Models\Pedido;
use App\Services\Integracao\PausaDosApps;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * "Retomar apps" (D39): desfaz a pausa (zera `fechado_ate`) e avisa
 * `loja.aberta` na hora se o horário de funcionamento permitir. Mesma
 * autorização do PausarAppsAction: `accept:pedido` no Painel de Pedidos e a
 * policy do canal (`update`) na página dele.
 */
class RetomarAppsAction
{
    /**
     * Painel de Pedidos: todos os canais pausados fora do modo teste (D48: o
     * canal de homologação é retomado pela página dele).
     */
    public static function make(): Action
    {
        return self::base()
            ->label('Retomar apps')
            ->authorize(fn (): bool => (bool) Auth::user()?->can('accept', Pedido::class))
            ->modalHeading('Retomar os apps de delivery')
            ->action(fn () => self::retomar(CanalIntegracao::query()
                ->deProducao()
                ->where('fechado_ate', '>', now())
                ->orderBy('nome')
                ->get()));
    }

    /** Página do canal: só aquele canal, visível enquanto ele está pausado. */
    public static function doCanal(): Action
    {
        return self::base()
            ->label(fn (CanalIntegracao $record): string => 'Retomar loja no app (pausada até '.PausarAppsAction::horario($record->fechado_ate).')')
            ->authorize('update')
            ->visible(fn (CanalIntegracao $record): bool => ! $record->trashed() && $record->estaPausado())
            ->modalHeading(fn (CanalIntegracao $record): string => "Retomar a loja em {$record->nome}")
            ->action(fn (CanalIntegracao $record) => self::retomar(new Collection([$record])));
    }

    private static function base(): Action
    {
        return Action::make('retomarApps')
            ->icon(Heroicon::OutlinedPlayCircle)
            ->color('success')
            ->requiresConfirmation()
            ->modalDescription('A loja volta a aparecer aberta no app, se estiver no horário de funcionamento, e aceita pedidos novos.')
            ->modalSubmitActionLabel('Retomar');
    }

    /** @param  Collection<int, CanalIntegracao>  $canais */
    private static function retomar(Collection $canais): void
    {
        if ($canais->isEmpty()) {
            Notification::make()->info()->title('Nenhum app estava pausado')->send();

            return;
        }

        app(PausaDosApps::class)->retomar($canais);

        Notification::make()
            ->success()
            ->title($canais->count() === 1 ? "{$canais->first()->nome} retomado" : 'Apps retomados')
            ->body('A loja volta a receber pedidos dos apps no horário de funcionamento.')
            ->send();
    }
}

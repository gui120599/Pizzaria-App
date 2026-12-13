<?php

namespace App\Filament\Resources\CanaisIntegracao\Support;

use App\Models\CanalIntegracao;
use App\Services\Integracao\TokenCanalService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\HtmlString;

/**
 * Gera um token novo para o canal e mostra o texto puro uma única vez, numa
 * notificação que só some quando fechada. No banco fica só o hash
 * (TokenCanalService); o token anterior para de funcionar na hora.
 */
class GerarTokenCanalAction
{
    public static function make(): Action
    {
        return Action::make('gerarToken')
            ->label(fn (CanalIntegracao $record): string => $record->token_gerado_em ? 'Gerar novo token' : 'Gerar token')
            ->icon(Heroicon::OutlinedKey)
            ->color('warning')
            ->authorize('update')
            ->visible(fn (CanalIntegracao $record): bool => ! $record->trashed())
            ->requiresConfirmation()
            ->modalHeading(fn (CanalIntegracao $record): string => "Gerar token para {$record->nome}")
            ->modalDescription(fn (CanalIntegracao $record): string => $record->token_gerado_em
                ? 'O token atual para de funcionar na hora: o app só volta a acessar a API depois de configurado com o novo.'
                : 'O token aparece uma única vez, logo depois de gerado.')
            ->modalSubmitActionLabel('Gerar')
            ->action(function (CanalIntegracao $record): void {
                $token = app(TokenCanalService::class)->gerar($record);

                Notification::make()
                    ->success()
                    ->title("Token do canal {$record->nome}")
                    ->body(self::corpoNotificacao($token))
                    ->persistent()
                    ->send();
            });
    }

    /** Token em destaque e o aviso de que não será mostrado de novo. */
    private static function corpoNotificacao(string $token): HtmlString
    {
        return new HtmlString(
            'Copie agora e configure no app: este token não será mostrado de novo.<br><br>'
            .'<code style="word-break: break-all; user-select: all;">'.e($token).'</code>'
        );
    }
}

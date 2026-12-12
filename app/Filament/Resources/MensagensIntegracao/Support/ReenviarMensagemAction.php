<?php

namespace App\Filament\Resources\MensagensIntegracao\Support;

use App\Enums\DirecaoMensagemEnum;
use App\Enums\StatusMensagemEnum;
use App\Models\IntegracaoMensagem;
use App\Services\Integracao\Saida\EnviadorDeWebhook;
use App\Services\Integracao\Saida\ResultadoEnvio;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;

/**
 * "Reenviar" (D40): aviso de saída `falhou` ou `enviado` volta para pendente,
 * com as tentativas zeradas, e sai na hora com o mesmo `id_evento`
 * (EnviadorDeWebhook::reenviar). Autorização pela policy da mensagem
 * (`reenviar` = `update:canal_integracao`).
 */
class ReenviarMensagemAction
{
    /**
     * O lote para de pegar mensagem nova depois disso: cada envio pode levar
     * até 8 s e a requisição não pode estourar o tempo do PHP. As que
     * sobrarem continuam `falhou` e podem ser selecionadas de novo.
     */
    public const LIMITE_SEGUNDOS_LOTE = 30;

    /** Ação de registro (tabela e página da mensagem). */
    public static function make(): Action
    {
        return Action::make('reenviar')
            ->label('Reenviar')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('warning')
            ->authorize('reenviar')
            ->visible(fn (IntegracaoMensagem $record): bool => self::podeReenviar($record))
            ->requiresConfirmation()
            ->modalHeading('Reenviar o aviso ao app?')
            ->modalDescription('O aviso sai agora, com o mesmo id_evento (o app descarta se já tiver recebido). Se falhar, segue as retentativas normais.')
            ->modalSubmitActionLabel('Reenviar')
            ->action(function (IntegracaoMensagem $record): void {
                $resultado = app(EnviadorDeWebhook::class)->reenviar($record);
                $record->refresh();

                NotificacaoDoEnvio::enviar($resultado, 'Aviso reenviado');
            });
    }

    /** Ação em lote: reenvia só as saídas `falhou` entre as selecionadas. */
    public static function falhasEmLote(): BulkAction
    {
        return BulkAction::make('reenviarFalhas')
            ->label('Reenviar falhas')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('warning')
            ->authorize('reenviar')
            ->requiresConfirmation()
            ->modalHeading('Reenviar os avisos que falharam?')
            ->modalDescription('Entre as selecionadas, só os avisos de saída que falharam são reenviados, cada um com o mesmo id_evento.')
            ->modalSubmitActionLabel('Reenviar')
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records): void {
                self::reenviarFalhas($records);
            });
    }

    public static function podeReenviar(IntegracaoMensagem $mensagem): bool
    {
        return $mensagem->direcao === DirecaoMensagemEnum::SAIDA
            && in_array($mensagem->status, [StatusMensagemEnum::FALHOU, StatusMensagemEnum::ENVIADO], true);
    }

    /** @param  Collection<int, IntegracaoMensagem>  $mensagens */
    private static function reenviarFalhas(Collection $mensagens): void
    {
        $falhas = $mensagens
            ->filter(fn (IntegracaoMensagem $mensagem): bool => $mensagem->direcao === DirecaoMensagemEnum::SAIDA
                && $mensagem->status === StatusMensagemEnum::FALHOU)
            ->sortBy('id')
            ->values();

        if ($falhas->isEmpty()) {
            Notification::make()->warning()->title('Nenhum aviso de saída que falhou entre os selecionados')->send();

            return;
        }

        $enviador = app(EnviadorDeWebhook::class);
        $inicio = microtime(true);
        $contagem = [
            ResultadoEnvio::ENVIADO => 0,
            ResultadoEnvio::REAGENDADO => 0,
            ResultadoEnvio::FALHOU => 0,
            ResultadoEnvio::PULADO => 0,
        ];
        $naoTentadas = 0;

        foreach ($falhas as $mensagem) {
            if (microtime(true) - $inicio >= self::LIMITE_SEGUNDOS_LOTE) {
                $naoTentadas++;

                continue;
            }

            $contagem[$enviador->reenviar($mensagem)->situacao]++;
        }

        $partes = array_filter([
            $contagem[ResultadoEnvio::ENVIADO] > 0 ? "{$contagem[ResultadoEnvio::ENVIADO]} enviado(s)" : null,
            $contagem[ResultadoEnvio::REAGENDADO] > 0 ? "{$contagem[ResultadoEnvio::REAGENDADO]} falharam de novo e seguem nas retentativas" : null,
            $contagem[ResultadoEnvio::FALHOU] > 0 ? "{$contagem[ResultadoEnvio::FALHOU]} falharam" : null,
            $contagem[ResultadoEnvio::PULADO] > 0 ? "{$contagem[ResultadoEnvio::PULADO]} aguardando (canal inativo ou aviso anterior do pedido na frente)" : null,
            $naoTentadas > 0 ? "{$naoTentadas} não foram tentados por tempo: selecione de novo" : null,
        ]);

        $tudoEnviado = $contagem[ResultadoEnvio::ENVIADO] === $falhas->count();

        Notification::make()
            ->status($tudoEnviado ? 'success' : 'warning')
            ->title($tudoEnviado ? 'Avisos reenviados' : 'Reenvio concluído com pendências')
            ->body(ucfirst(implode('; ', $partes)).'.')
            ->send();
    }
}

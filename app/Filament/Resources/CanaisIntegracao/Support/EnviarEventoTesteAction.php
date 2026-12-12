<?php

namespace App\Filament\Resources\CanaisIntegracao\Support;

use App\Enums\EventoIntegracaoEnum;
use App\Filament\Resources\MensagensIntegracao\Support\NotificacaoDoEnvio;
use App\Models\CanalIntegracao;
use App\Services\Integracao\Saida\EnviadorDeWebhook;
use App\Services\Integracao\Saida\PublicadorDeEventos;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;

/**
 * "Enviar evento de teste" (D42): manda `teste.ping` ao webhook do canal na
 * hora, sem fila e sem retentativa, e mostra o HTTP e o tempo de resposta (ou
 * o erro). A mensagem fica gravada na tela de mensagens como qualquer outra.
 * Funciona com o canal inativo, porque a homologação acontece antes de
 * ativar. Usa a URL e o segredo já salvos.
 */
class EnviarEventoTesteAction
{
    public static function make(): Action
    {
        return Action::make('enviarEventoTeste')
            ->label('Enviar evento de teste')
            ->icon(Heroicon::OutlinedPaperAirplane)
            ->color('gray')
            ->authorize('update')
            ->visible(fn (CanalIntegracao $record): bool => ! $record->trashed() && filled($record->webhook_url))
            ->requiresConfirmation()
            ->modalIcon(Heroicon::OutlinedPaperAirplane)
            ->modalHeading('Enviar evento de teste')
            ->modalDescription(fn (CanalIntegracao $record): string => "Envia agora um teste.ping para {$record->webhook_url}. Vale a URL salva: salve o formulário antes se acabou de trocá-la.")
            ->modalSubmitActionLabel('Enviar')
            ->action(function (CanalIntegracao $record): void {
                $mensagem = app(PublicadorDeEventos::class)->gravar(
                    $record,
                    EventoIntegracaoEnum::TESTE_PING,
                    ['canal' => $record->slug],
                );

                $resultado = app(EnviadorDeWebhook::class)->enviarAgora($mensagem, ignorarCanalInativo: true);

                NotificacaoDoEnvio::enviar($resultado, 'Evento de teste entregue');
            });
    }
}

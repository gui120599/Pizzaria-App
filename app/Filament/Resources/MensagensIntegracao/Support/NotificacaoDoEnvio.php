<?php

namespace App\Filament\Resources\MensagensIntegracao\Support;

use App\Services\Integracao\Saida\ResultadoEnvio;
use Filament\Notifications\Notification;

/**
 * Notificação na tela com o resultado de um envio feito pelo usuário:
 * "Reenviar" na tela de mensagens (D40) e "Enviar evento de teste" no canal
 * (D42). Mostra o HTTP e o tempo de resposta, ou o erro.
 */
class NotificacaoDoEnvio
{
    public static function enviar(ResultadoEnvio $resultado, string $tituloEnviado): void
    {
        $resposta = self::resposta($resultado);

        $notificacao = match ($resultado->situacao) {
            ResultadoEnvio::ENVIADO => Notification::make()
                ->success()
                ->title($tituloEnviado)
                ->body($resposta),
            ResultadoEnvio::REAGENDADO => Notification::make()
                ->warning()
                ->title('Falhou de novo: nova tentativa agendada')
                ->body(self::juntar($resposta, $resultado->erro)),
            ResultadoEnvio::FALHOU => Notification::make()
                ->danger()
                ->title('O envio falhou')
                ->body(self::juntar($resposta, $resultado->erro)),
            default => Notification::make()
                ->warning()
                ->title('Nada foi enviado')
                ->body($resultado->erro),
        };

        $notificacao->send();
    }

    /** "Resposta HTTP 200 em 123 ms", "Sem resposta em 3000 ms" ou null quando nada saiu. */
    public static function resposta(ResultadoEnvio $resultado): ?string
    {
        $tempo = $resultado->milissegundos !== null ? " em {$resultado->milissegundos} ms" : '';

        if ($resultado->httpStatus !== null) {
            return "Resposta HTTP {$resultado->httpStatus}{$tempo}";
        }

        return $resultado->milissegundos !== null ? "Sem resposta{$tempo}" : null;
    }

    private static function juntar(?string ...$partes): ?string
    {
        $texto = implode('. ', array_filter($partes, fn (?string $parte): bool => filled($parte)));

        return $texto !== '' ? $texto : null;
    }
}

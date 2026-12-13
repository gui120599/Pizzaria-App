<?php

namespace App\Enums;

/**
 * Sentido da mensagem registrada em integracao_mensagens: entrada = requisição
 * recebida do app; saida = webhook enviado ao app.
 */
enum DirecaoMensagemEnum: string
{
    case ENTRADA = 'entrada';
    case SAIDA = 'saida';

    public function label(): string
    {
        return match ($this) {
            self::ENTRADA => 'Entrada',
            self::SAIDA => 'Saída',
        };
    }
}

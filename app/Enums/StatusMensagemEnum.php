<?php

namespace App\Enums;

/**
 * Situação da mensagem de integração (integracao_mensagens.status).
 * Saída: pendente → enviado ou falhou. Entrada: recebido ou rejeitado.
 */
enum StatusMensagemEnum: string
{
    case PENDENTE = 'pendente';
    case ENVIADO = 'enviado';
    case FALHOU = 'falhou';
    case RECEBIDO = 'recebido';
    case REJEITADO = 'rejeitado';

    public function label(): string
    {
        return match ($this) {
            self::PENDENTE => 'Pendente',
            self::ENVIADO => 'Enviado',
            self::FALHOU => 'Falhou',
            self::RECEBIDO => 'Recebido',
            self::REJEITADO => 'Rejeitado',
        };
    }

    /** Cor do badge na tela de mensagens (D40). */
    public function cor(): string
    {
        return match ($this) {
            self::ENVIADO, self::RECEBIDO => 'success',
            self::PENDENTE => 'warning',
            self::FALHOU, self::REJEITADO => 'danger',
        };
    }
}

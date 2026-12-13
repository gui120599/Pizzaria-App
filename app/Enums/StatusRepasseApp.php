<?php

namespace App\Enums;

/**
 * Situação do repasse de app de delivery (integracao_repasses.status, D57).
 * Rascunho → confirmado (lançamentos e transferência gerados) → estornado
 * (tudo desfeito). Confirmado não se edita: para corrigir, estorna e refaz.
 */
enum StatusRepasseApp: string
{
    case RASCUNHO = 'rascunho';
    case CONFIRMADO = 'confirmado';
    case ESTORNADO = 'estornado';

    public function label(): string
    {
        return match ($this) {
            self::RASCUNHO => 'Rascunho',
            self::CONFIRMADO => 'Confirmado',
            self::ESTORNADO => 'Estornado',
        };
    }

    /** Cor do badge na tela de repasses. */
    public function cor(): string
    {
        return match ($this) {
            self::RASCUNHO => 'gray',
            self::CONFIRMADO => 'success',
            self::ESTORNADO => 'danger',
        };
    }
}

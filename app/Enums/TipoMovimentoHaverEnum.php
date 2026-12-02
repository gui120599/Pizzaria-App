<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Tipos de movimento do EM HAVER (crédito pré-pago do cliente). Créditos
 * entram positivos, débitos negativos; estornos são sempre o movimento
 * inverso de um anterior (chm_estorno_de_id).
 */
enum TipoMovimentoHaverEnum: string implements HasColor, HasLabel
{
    case CREDITO_EXCEDENTE = 'credito_excedente';
    case CREDITO_ADIANTAMENTO = 'credito_adiantamento';
    case CONSUMO = 'consumo';
    case ESTORNO_CONSUMO = 'estorno_consumo';
    case ESTORNO_CREDITO = 'estorno_credito';
    case AJUSTE = 'ajuste';

    public function getLabel(): string
    {
        return match ($this) {
            self::CREDITO_EXCEDENTE => 'Crédito — pago a mais',
            self::CREDITO_ADIANTAMENTO => 'Crédito — adiantamento',
            self::CONSUMO => 'Consumo',
            self::ESTORNO_CONSUMO => 'Estorno de consumo',
            self::ESTORNO_CREDITO => 'Estorno de crédito',
            self::AJUSTE => 'Ajuste',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::CREDITO_EXCEDENTE, self::CREDITO_ADIANTAMENTO, self::ESTORNO_CONSUMO => 'success',
            self::CONSUMO => 'warning',
            self::ESTORNO_CREDITO => 'danger',
            self::AJUSTE => 'gray',
        };
    }

    public function ehCredito(): bool
    {
        return in_array($this, [self::CREDITO_EXCEDENTE, self::CREDITO_ADIANTAMENTO], true);
    }
}

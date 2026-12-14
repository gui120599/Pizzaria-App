<?php

namespace App\Enums;

use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasLabel;

/** Como a promoção "Desconto no Pedido" convive com um cupom no pedido. */
enum ModoCupomEnum: string implements HasDescription, HasLabel
{
    case SUBSTITUI = 'SUBSTITUI';
    case ACUMULA = 'ACUMULA';
    case MAIOR = 'MAIOR';

    public function getLabel(): string
    {
        return match ($this) {
            self::SUBSTITUI => 'Cupom substitui o desconto automático',
            self::ACUMULA => 'Acumula com o cupom',
            self::MAIOR => 'Vale o maior',
        };
    }

    public function getDescription(): string
    {
        return match ($this) {
            self::SUBSTITUI => 'Com cupom, este desconto sai e vale só o cupom.',
            self::ACUMULA => 'Primeiro este desconto, depois o cupom sobre o valor que sobrou.',
            self::MAIOR => 'Ao aplicar o cupom o sistema compara: se o cupom for maior, ele substitui este desconto; se for menor, o cupom é recusado.',
        };
    }
}

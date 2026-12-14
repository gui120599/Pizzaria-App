<?php

namespace App\Enums;

use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasLabel;

/**
 * Como a promoção "Desconto no Pedido" convive com itens já em outra
 * promoção (relâmpago, combo, Promoção Adicional, preço promocional).
 */
enum ModoOutrasPromocoesEnum: string implements HasDescription, HasLabel
{
    case ACUMULA = 'ACUMULA';
    case SO_PRECO_CHEIO = 'SO_PRECO_CHEIO';
    case NAO_APLICA = 'NAO_APLICA';

    public function getLabel(): string
    {
        return match ($this) {
            self::ACUMULA => 'Acumula sobre o preço já promocional',
            self::SO_PRECO_CHEIO => 'Só itens a preço cheio',
            self::NAO_APLICA => 'Pedido com promoção não ganha',
        };
    }

    public function getDescription(): string
    {
        return match ($this) {
            self::ACUMULA => 'O desconto incide sobre o valor final de todos os itens, inclusive os que já estão em promoção.',
            self::SO_PRECO_CHEIO => 'Itens em relâmpago, combo, Promoção Adicional ou com preço promocional ficam fora da base.',
            self::NAO_APLICA => 'Se houver qualquer item em outra promoção, o pedido inteiro fica sem este desconto.',
        };
    }
}

<?php

namespace App\Services\Integracao\Repasses;

use Carbon\CarbonImmutable;

/**
 * Previsão do repasse de um pedido de app concluído (D56), calculada pela
 * PrevisaoRepasse a partir das condições do canal. Valores em reais, já
 * arredondados a 2 casas; `liquido` = venda − comissão − taxa fixa.
 * `dataPrevista` é null quando o canal não tem prazo nem dia de repasse.
 */
final readonly class PrevisaoPedidoRepasse
{
    public function __construct(
        public int $pedidoExternoId,
        public float $valorVenda,
        public float $comissao,
        public float $taxaFixa,
        public float $liquido,
        public ?CarbonImmutable $dataPrevista,
    ) {}
}

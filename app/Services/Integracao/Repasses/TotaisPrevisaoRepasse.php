<?php

namespace App\Services\Integracao\Repasses;

/**
 * Previsão de repasse de vários pedidos de app (PrevisaoRepasse::preverVarios):
 * a previsão de cada pedido que entra em repasse, por id do pedido externo, e
 * os totais. `ignorados` conta os pedidos que não entram (teste, sem pedido no
 * ERP, ainda não concluídos, recusados ou cancelados).
 */
final readonly class TotaisPrevisaoRepasse
{
    /**
     * @param  array<int, PrevisaoPedidoRepasse>  $previsoes
     */
    public function __construct(
        public array $previsoes,
        public int $quantidade,
        public float $valorVenda,
        public float $comissao,
        public float $taxaFixa,
        public float $liquido,
        public int $ignorados,
    ) {}

    /**
     * Soma em centavos, para os totais baterem com a soma das linhas.
     *
     * @param  array<int, PrevisaoPedidoRepasse>  $previsoes
     */
    public static function somar(array $previsoes, int $ignorados): self
    {
        $soma = static fn (string $campo): float => array_sum(array_map(
            static fn (PrevisaoPedidoRepasse $previsao): int => (int) round($previsao->{$campo} * 100),
            $previsoes,
        )) / 100;

        return new self(
            previsoes: $previsoes,
            quantidade: count($previsoes),
            valorVenda: $soma('valorVenda'),
            comissao: $soma('comissao'),
            taxaFixa: $soma('taxaFixa'),
            liquido: $soma('liquido'),
            ignorados: $ignorados,
        );
    }
}

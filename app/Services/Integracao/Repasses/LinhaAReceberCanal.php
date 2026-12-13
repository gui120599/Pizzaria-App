<?php

namespace App\Services\Integracao\Repasses;

use Carbon\CarbonImmutable;

/**
 * Uma linha do quadro "A receber dos apps" (D61), por canal:
 * - pedidos que entram em repasse e ainda não foram repassados, com o
 *   bruto (valor da venda) e o líquido previsto pelas condições do canal;
 * - os atrasados: data prevista de repasse já passada (`diasAtrasoMaximo`
 *   é o maior atraso, em dias; zero sem atraso);
 * - a data do crédito do último repasse confirmado;
 * - o saldo da conta "A receber – <app>" e a diferença para o bruto
 *   pendente (null sem conta na forma do canal). Diferença ≠ 0 é alerta.
 */
final readonly class LinhaAReceberCanal
{
    public function __construct(
        public int $canalId,
        public string $canal,
        public int $pedidos,
        public float $bruto,
        public float $liquidoPrevisto,
        public int $pedidosAtrasados,
        public float $brutoAtrasado,
        public int $diasAtrasoMaximo,
        public ?CarbonImmutable $ultimoRepasse,
        public ?float $saldo,
        public ?float $diferenca,
        public bool $temPrazo,
    ) {}

    public function temDiferenca(): bool
    {
        return $this->diferenca !== null && abs($this->diferenca) >= 0.005;
    }
}

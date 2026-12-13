<?php

namespace App\Services\Integracao\Repasses;

use App\Models\IntegracaoRepasse;
use App\Models\Lancamento;
use Illuminate\Support\Collection;

/**
 * Resultado da confirmação do repasse (ConfirmacaoRepasse::confirmar): o
 * repasse confirmado, os títulos gerados (comissão e taxas, ajustes) e a
 * conferência do saldo da conta "A receber" depois do lançamento.
 */
final readonly class ResultadoConfirmacaoRepasse
{
    /**
     * @param  Collection<int, Lancamento>  $lancamentos
     */
    public function __construct(
        public IntegracaoRepasse $repasse,
        public Collection $lancamentos,
        public SaldoAReceberCanal $saldo,
    ) {}
}

<?php

namespace App\Services\Integracao\Repasses;

use App\Models\IntegracaoRepasse;

/**
 * Resultado de uma etapa da conferência do repasse (MontadorRepasse):
 * - `repasse`: o rascunho recarregado, com os itens;
 * - `divergencias`: linhas que ainda exigem tratamento antes de confirmar;
 * - `avisos`: o que não bloqueia (comissão diferente da prevista, pedidos do
 *   período que ficaram fora da planilha);
 * - `pendentes`: pedidos pré-carregados que saíram do rascunho porque não
 *   vieram na planilha (continuam sem repasse, para o próximo).
 */
final readonly class ResultadoConferenciaRepasse
{
    /**
     * @param  list<string>  $avisos
     */
    public function __construct(
        public IntegracaoRepasse $repasse,
        public int $divergencias,
        public array $avisos,
        public int $pendentes = 0,
    ) {}
}

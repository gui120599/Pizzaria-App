<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Operação de repasse de app recusada (Fase 5A): repasse fora de rascunho,
 * planilha inválida, tratamento inválido ou confirmação bloqueada. A mensagem
 * está pronta para o usuário; na confirmação bloqueada, `pendencias` traz cada
 * motivo em separado (a tela lista um por linha).
 */
class RepasseAppException extends RuntimeException
{
    /** @var list<string> */
    public array $pendencias = [];

    /** @param  list<string>  $pendencias */
    public static function confirmacaoBloqueada(array $pendencias): self
    {
        $excecao = new self('O repasse não pode ser confirmado: '.implode(' ', $pendencias));
        $excecao->pendencias = $pendencias;

        return $excecao;
    }

    public static function rascunhoJaExiste(int $repasseId): self
    {
        return new self("Já existe o rascunho #{$repasseId} deste canal e período: abra-o e use \"Refazer conferência\".");
    }

    public static function naoEhRascunho(string $status): self
    {
        return new self("Este repasse está {$status} e não pode ser alterado. Para corrigir um repasse confirmado, estorne e monte de novo.");
    }
}

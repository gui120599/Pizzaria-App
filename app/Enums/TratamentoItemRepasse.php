<?php

namespace App\Enums;

/**
 * O que a gerência decidiu para uma linha do repasse de app
 * (integracao_repasse_itens.tratamento, D59). Nulo = sem tratamento.
 *
 * - ajuste: a diferença entre o bruto do app e a venda do ERP foi aceita. A
 *   situação da linha vira `ajustado` e a diferença (a favor ou contra) entra
 *   em `valor_ajustes` do repasse, lançada como receita ou despesa na
 *   confirmação;
 * - removido: a linha saiu do repasse. A situação original fica, para
 *   registro, mas a linha não conta nos totais e o pedido dela não é marcado
 *   (fica pendente para o próximo repasse).
 */
enum TratamentoItemRepasse: string
{
    case AJUSTE = 'ajuste';
    case REMOVIDO = 'removido';

    public function label(): string
    {
        return match ($this) {
            self::AJUSTE => 'Aceito como ajuste',
            self::REMOVIDO => 'Tirado do repasse',
        };
    }

    /**
     * Aceita o valor gravado e o nome da ação na tela ("remover").
     */
    public static function daAcao(self|string $acao): ?self
    {
        if ($acao instanceof self) {
            return $acao;
        }

        return $acao === 'remover' ? self::REMOVIDO : self::tryFrom($acao);
    }
}

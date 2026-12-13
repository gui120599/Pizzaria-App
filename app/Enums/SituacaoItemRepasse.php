<?php

namespace App\Enums;

/**
 * Situação de uma linha do repasse de app (integracao_repasse_itens.situacao,
 * D59):
 * - conferido: bate com o ERP;
 * - divergente: bruto ou comissão diferente do previsto;
 * - nao_encontrado: o pedido do extrato não existe no ERP;
 * - cancelado_cobrado: cancelado ou recusado no ERP e cobrado ou pago pelo app;
 * - ja_repassado: o pedido já entrou em outro repasse confirmado (pelo
 *   `repasse_id` do pedido ou por uma linha aceita como ajuste nele). Exige
 *   tratamento: tirar do repasse ou aceitar como ajuste com justificativa;
 * - ajustado: a divergência foi aceita como ajuste.
 */
enum SituacaoItemRepasse: string
{
    case CONFERIDO = 'conferido';
    case DIVERGENTE = 'divergente';
    case NAO_ENCONTRADO = 'nao_encontrado';
    case CANCELADO_COBRADO = 'cancelado_cobrado';
    case JA_REPASSADO = 'ja_repassado';
    case AJUSTADO = 'ajustado';

    public function label(): string
    {
        return match ($this) {
            self::CONFERIDO => 'Conferido',
            self::DIVERGENTE => 'Divergente',
            self::NAO_ENCONTRADO => 'Não encontrado',
            self::CANCELADO_COBRADO => 'Cancelado e cobrado',
            self::JA_REPASSADO => 'Já repassado',
            self::AJUSTADO => 'Ajustado',
        };
    }

    /** Cor do badge na conferência do repasse. */
    public function cor(): string
    {
        return match ($this) {
            self::CONFERIDO => 'success',
            self::AJUSTADO => 'info',
            self::DIVERGENTE => 'warning',
            self::NAO_ENCONTRADO, self::CANCELADO_COBRADO, self::JA_REPASSADO => 'danger',
        };
    }
}

<?php

namespace App\Support;

use App\Enums\StonePedidoStatus;
use App\Enums\TipoMovimentoHaverEnum;
use App\Models\ClienteHaverMovimento;
use App\Models\PagamentosVenda;
use App\Models\StonePedido;
use App\Models\Venda;

/**
 * Saldo de uma venda calculado do registro persistido — nunca do estado da tela.
 *
 * venda_valor_pago é a soma do valor RECEBIDO de cada pagamento (o troco já
 * fica de fora, em venda_valor_troco, só como informação). Por isso:
 *  - restante = total − pago;
 *  - excedente = pago − total − o que já virou EM HAVER do cliente.
 */
final class SaldoVenda
{
    public const TOLERANCIA = 0.005;

    /** Quanto o cliente ainda deve (sem descontar cobranças que aguardam na maquininha). */
    public static function restante(Venda $venda): float
    {
        return max(0.0, round((float) $venda->venda_valor_total - (float) $venda->venda_valor_pago, 2));
    }

    /** Saldo ainda aberto nas cobranças Stone pendentes da venda (solicitado − pago). */
    public static function aguardandoNaMaquininha(Venda $venda): float
    {
        return round((float) StonePedido::where('stp_venda_id', $venda->id)
            ->whereIn('stp_status', StonePedidoStatus::valoresPendentes())
            ->get()
            ->sum(fn (StonePedido $stp): float => max(0.0, (float) $stp->stp_valor_solicitado - (float) $stp->stp_valor_pago)), 2);
    }

    /** Quanto desta venda foi pago com o crédito EM HAVER (não é dinheiro entrando no caixa). */
    public static function pagoComHaver(Venda $venda): float
    {
        return round((float) PagamentosVenda::where('pg_venda_venda_id', $venda->id)
            ->whereHas('opcaoPagamento', fn ($query) => $query->withTrashed()->where('opcaopag_haver_cliente', true))
            ->sum('pg_venda_valor_pagamento'), 2);
    }

    /** Valor do excedente desta venda que já virou crédito EM HAVER (líquido de estornos). */
    public static function haverGerado(Venda $venda): float
    {
        return round((float) ClienteHaverMovimento::where('chm_venda_id', $venda->id)
            ->whereIn('chm_tipo', [TipoMovimentoHaverEnum::CREDITO_EXCEDENTE->value, TipoMovimentoHaverEnum::ESTORNO_CREDITO->value])
            ->sum('chm_valor'), 2);
    }

    /**
     * Recebido a mais e ainda não tratado (não virou haver).
     *
     * Legado: até 2026-05 o venda_valor_pago incluía o troco (pago = total +
     * troco). Quando o excesso bate exatamente com o troco, é essa venda antiga,
     * não dinheiro a mais. O caso real (ex.: venda 33222, R$ 68,77 a mais com
     * R$ 50 de troco) não bate e continua sendo excedente.
     */
    public static function excedente(Venda $venda): float
    {
        $excedente = round((float) $venda->venda_valor_pago - (float) $venda->venda_valor_total - self::haverGerado($venda), 2);
        $troco = round((float) $venda->venda_valor_troco, 2);

        if ($troco > self::TOLERANCIA && abs($excedente - $troco) <= self::TOLERANCIA) {
            return 0.0;
        }

        return $excedente > self::TOLERANCIA ? $excedente : 0.0;
    }
}

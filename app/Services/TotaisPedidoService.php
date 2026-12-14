<?php

namespace App\Services;

use App\Enums\StatusPedidoEnum;
use App\Models\ItensPedido;
use App\Models\Pedido;
use App\Services\PromocaoCombo\PromocaoComboService;
use App\Support\TotaisPedido;

/**
 * Mantém pedido_valor_* igual à soma das linhas INSERIDO do pedido. Chamado
 * dentro da transação que altera os itens (ver LancamentoItemPedidoService),
 * para o total nunca depender de um save() posterior da tela.
 *
 * Pedido INICIADO (rascunho: checkout, rodada do garçom) fica de fora: ele
 * recebe o total no envio/confirmação. Não reprecifica nada, os preços de
 * cada linha já estão congelados no item.
 *
 * Pedido de app de delivery (APP_PARCEIRO) não recebe promoção combo,
 * Desconto no Pedido nem cupom (D21): o preço e o desconto vêm do app.
 */
class TotaisPedidoService
{
    /**
     * Trava a linha do pedido. Chamar no início da transação, antes de gravar
     * o item, para manter a ordem pedido → itens (mesma do PedidoStatusService).
     */
    public function travar(int $pedidoId): Pedido
    {
        return Pedido::whereKey($pedidoId)->lockForUpdate()->firstOrFail();
    }

    /**
     * @param  bool  $inclusiveRascunho  recalcula também o pedido INICIADO (troca de cupom no atendimento)
     * @return array{itens: float, desconto: float, frete: float, total: float}
     */
    public function recalcular(Pedido|int $pedido, bool $inclusiveRascunho = false): array
    {
        $pedido = $this->travar($pedido instanceof Pedido ? $pedido->getKey() : $pedido);

        $comPromocoes = $this->aceitaPromocoesDoErp($pedido);

        // Promoção combo vale também no rascunho: o garçom e o checkout veem o
        // preço da linha já com ela. Vem antes do cupom, que incide sobre o líquido.
        if ($comPromocoes) {
            app(PromocaoComboService::class)->reaplicar($pedido);
            // Desconto no Pedido (ex.: 5%): depois do combo, antes do cupom.
            // Também no rascunho, para o garçom e o checkout verem o desconto.
            app(PromocaoDescontoPedidoService::class)->reaplicar($pedido);
        }

        if (! $inclusiveRascunho && $pedido->pedido_status === StatusPedidoEnum::INICIADO->value) {
            return [
                'itens' => (float) $pedido->pedido_valor_itens,
                'desconto' => (float) $pedido->pedido_valor_desconto,
                'frete' => (float) $pedido->pedido_valor_frete,
                'total' => (float) $pedido->pedido_valor_total,
            ];
        }

        // Sem cupom não faz nada; com cupom, redistribui o desconto sobre os itens atuais.
        if ($comPromocoes) {
            app(CupomPedidoService::class)->reaplicar($pedido);
        }

        $itens = ItensPedido::where('item_pedido_pedido_id', $pedido->id)
            ->where('item_pedido_status', 'INSERIDO')
            ->get();

        $opcao = $pedido->pedido_opcaoentrega_id ? $pedido->opcaoEntrega : null;

        $totais = TotaisPedido::paraItens($itens, $opcao);

        $novos = [
            'pedido_valor_itens' => $totais['itens'],
            'pedido_valor_desconto' => $totais['desconto'],
            'pedido_valor_frete' => $totais['frete'],
            'pedido_valor_total' => $totais['total'],
        ];

        $mudou = collect($novos)->contains(
            fn (float $valor, string $coluna): bool => abs((float) $pedido->{$coluna} - $valor) > 0.001
        );

        if ($mudou) {
            $pedido->update($novos);
        }

        $this->acompanharPagamentoCombinado($pedido, $totais['total']);

        return $totais;
    }

    /**
     * Pedido de app de delivery já chega com o preço e o desconto que o app
     * cobrou (D20, D21): combo e cupom do ERP não se aplicam a ele.
     */
    private function aceitaPromocoesDoErp(Pedido $pedido): bool
    {
        return ! $pedido->ehDeAppParceiro();
    }

    /**
     * Com exatamente uma forma combinada e ainda não paga, o valor dela
     * acompanha o novo total. Com várias linhas, ou alguma paga, nada muda
     * (a tela avisa a divergência).
     */
    private function acompanharPagamentoCombinado(Pedido $pedido, float $total): void
    {
        $pagamentos = $pedido->pagamentosCombinados()->get();

        if ($pagamentos->count() !== 1 || $pagamentos->first()->pg_pedido_pago) {
            return;
        }

        $pagamento = $pagamentos->first();

        if (abs((float) $pagamento->pg_pedido_valor - $total) > 0.001) {
            $pagamento->update(['pg_pedido_valor' => $total]);
        }
    }
}

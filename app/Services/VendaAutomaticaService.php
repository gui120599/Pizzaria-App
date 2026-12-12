<?php

namespace App\Services;

use App\Exceptions\VendaNaoFinalizavelException;
use App\Models\ItensPedido;
use App\Models\Pedido;
use App\Models\SessaoCaixa;
use App\Models\Venda;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Partes comuns das vendas criadas sem operador no PDV: a do webhook da Stone
 * (StoneVendaAutomaticaService) e a do pedido de app de delivery no
 * "Retirado" (FinalizadorVendaPedidoExterno).
 *
 * O estado do caixa nunca impede a venda de nascer: com exatamente uma
 * SessaoCaixa ABERTA a venda entra nela; com zero ou 2+ nasce órfã
 * (venda_sessao_caixa_id null) e quem abrir ou revisar uma sessão depois a
 * vincula via SessaoCaixaService::vincularVendasOrfas().
 */
class VendaAutomaticaService
{
    public function __construct(
        private readonly LancamentoItensVendaService $lancamento,
        private readonly VendaService $vendas,
    ) {}

    /** A única SessaoCaixa ABERTA; null com zero ou 2+ sessões abertas (venda órfã). */
    public function sessaoAbertaUnicaId(): ?int
    {
        $sessoesAbertas = SessaoCaixa::where('sessaocaixa_status', 'ABERTA')->limit(2)->pluck('id');

        return $sessoesAbertas->count() === 1 ? (int) $sessoesAbertas->first() : null;
    }

    /**
     * Cria a venda INICIADA, lança nela os itens ainda não lançados dos
     * pedidos (LancamentoItensVendaService::lancarPedido) e recalcula os
     * totais. Pagamentos ficam com quem chama.
     *
     * @param  Collection<int, Pedido>  $pedidos
     */
    public function criarComPedidos(Collection $pedidos, ?int $sessaoCaixaId, ?int $clienteId): Venda
    {
        $venda = Venda::create([
            'venda_status' => 'INICIADA',
            'venda_sessao_caixa_id' => $sessaoCaixaId,
            'venda_cliente_id' => $clienteId,
            'venda_datahora_iniciada' => now(),
        ]);

        foreach ($pedidos as $pedido) {
            $this->lancamento->lancarPedido($venda, $pedido);
        }

        $this->vendas->atualizarValoresdaVenda($venda->id);

        return $venda->fresh();
    }

    /**
     * Finaliza a venda pela rotina do PDV (FinalizacaoVendaService), dando
     * baixa nos pedidos lançados nela: os de mesa pela sessão de mesa, os
     * avulsos um a um (ENTREGUE e EM TRANSPORTE viram FINALIZADO).
     *
     * @throws VendaNaoFinalizavelException
     * @throws ValidationException
     */
    public function finalizarComPedidos(Venda $venda): Venda
    {
        $pedidoIds = ItensPedido::where('item_pedido_venda_id', $venda->id)
            ->whereNotNull('item_pedido_pedido_id')
            ->distinct()
            ->pluck('item_pedido_pedido_id');

        $pedidosVinculados = Pedido::whereIn('id', $pedidoIds)->get();
        $idSessaoMesa = $pedidosVinculados->pluck('pedido_sessao_mesa_id')->filter()->unique()->values()->all();
        $idPedido = $pedidosVinculados->whereNull('pedido_sessao_mesa_id')->pluck('id')->all();

        return app(FinalizacaoVendaService::class)->finalizar($venda, null, $idSessaoMesa, $idPedido);
    }
}

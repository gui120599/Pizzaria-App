<?php

namespace App\Observers;

use App\Enums\MovimentacaoOrigemEnum;
use App\Models\HistoricoStatusPedido;
use App\Models\ItensPedido;
use App\Models\ItensVenda;
use App\Models\Mesa;
use App\Models\Pedido;
use App\Models\SessaoMesa;
use App\Models\Venda;
use App\Services\AlteracaoVendaService;
use App\Services\ComissaoService;
use App\Services\EstoqueService;
use App\Support\ContaMesa;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class VendaObserver
{
    /**
     * Quando a venda é finalizada:
     * - Finaliza automaticamente os pedidos e sessões de mesa vinculados.
     * - Baixa o estoque dos ItensVenda que vieram de venda direta (sem pedido),
     *   evitando dupla baixa dos itens que já passaram por PREPARANDO no pedido.
     */
    public function updated(Venda $venda): void
    {
        if (! $venda->wasChanged('venda_status')) {
            return;
        }

        // Venda reaberta para alteração (AlteracaoVendaService) que foi cancelada.
        if ($venda->venda_status === 'CANCELADA') {
            app(AlteracaoVendaService::class)->registrarCancelamento($venda);

            return;
        }

        if ($venda->venda_status !== 'FINALIZADA') {
            return;
        }

        $this->finalizarPedidosEMesas($venda);
        $this->baixarEstoqueVendaDireta($venda);

        // Venda reaberta para alteração e finalizada de novo.
        app(AlteracaoVendaService::class)->registrarConclusao($venda);
    }

    private function finalizarPedidosEMesas(Venda $venda): void
    {
        // Busca todos os ItensPedido lançados nesta venda
        $pedidoIds = ItensPedido::where('item_pedido_venda_id', $venda->id)
            ->distinct()
            ->pluck('item_pedido_pedido_id');

        if ($pedidoIds->isEmpty()) {
            return;
        }

        $pedidos = Pedido::whereIn('id', $pedidoIds)
            ->where('pedido_status', '!=', 'CANCELADO')
            ->get();

        $sessaoMesaIds = [];

        foreach ($pedidos as $pedido) {
            // Só finaliza o pedido se todos os itens ativos estiverem em venda
            // FINALIZADA: na conta dividida por pessoa, o item lançado numa
            // venda ainda aberta (que pode ser cancelada) segura o pedido.
            $temItensNaoLancados = ItensPedido::where('item_pedido_pedido_id', $pedido->id)
                ->where('item_pedido_status', 'INSERIDO')
                ->where(fn ($q) => $q
                    ->whereNull('item_pedido_venda_id')
                    ->orWhereDoesntHave('venda', fn ($v) => $v->where('venda_status', 'FINALIZADA')))
                ->exists();

            if ($temItensNaoLancados) {
                continue;
            }

            $statusAnterior = $pedido->pedido_status;

            $dados = [
                'pedido_venda_id' => $venda->id,
                'pedido_datahora_finalizado' => Carbon::now(),
            ];

            if (in_array($statusAnterior, ['ENTREGUE', 'EM TRANSPORTE'])) {
                $dados['pedido_status'] = 'FINALIZADO';
            }

            $pedido->updateQuietly($dados);

            // updateQuietly() não dispara nenhum observer de Pedido, então o
            // gancho de comissão e o registro na timeline precisam ser
            // chamados explicitamente aqui — este é o caminho mais comum de
            // "pedido pago" no sistema.
            app(ComissaoService::class)->creditar($pedido);

            if (isset($dados['pedido_status'])) {
                HistoricoStatusPedido::registrar($pedido->id, $statusAnterior, $dados['pedido_status'], Auth::id());
                PedidoExternoStatusObserver::sincronizar($pedido);
            }

            if ($pedido->pedido_sessao_mesa_id) {
                $sessaoMesaIds[] = $pedido->pedido_sessao_mesa_id;
            }
        }

        // Finaliza as sessões de mesa únicas e libera as mesas
        foreach (array_unique($sessaoMesaIds) as $sessaoMesaId) {
            $sessaoMesa = SessaoMesa::find($sessaoMesaId);

            if (! $sessaoMesa || $sessaoMesa->sessao_mesa_status === 'FINALIZADA' || ! ContaMesa::sessaoQuitada($sessaoMesa->id)) {
                continue;
            }

            // Verifica se todos os pedidos não-cancelados da mesa estão finalizados
            $pendentes = Pedido::where('pedido_sessao_mesa_id', $sessaoMesaId)
                ->whereNotIn('pedido_status', ['CANCELADO', 'FINALIZADO'])
                ->exists();

            if ($pendentes) {
                continue;
            }

            $sessaoMesa->update(['sessao_mesa_status' => 'FINALIZADA']);

            $mesa = Mesa::find($sessaoMesa->sessao_mesa_mesa_id);
            // Só limpa mesa_sessao_atual_id se ainda apontar pra esta sessão —
            // protege contra derrubar mesa já reocupada por outra sessão
            // (mesmo padrão de SessaoMesaService::liberarMesaSeAindaForaDela).
            if ($mesa) {
                $dados = ['mesa_status' => 'LIBERADA'];
                if ((int) $mesa->mesa_sessao_atual_id === (int) $sessaoMesa->id) {
                    $dados['mesa_sessao_atual_id'] = null;
                }
                $mesa->update($dados);
            }
        }
    }

    /**
     * Baixa estoque apenas dos ItensVenda que NÃO vieram de pedidos.
     *
     * Itens originados de pedidos já tiveram o estoque baixado ao entrar em
     * PREPARANDO (via PedidoObserver), então são excluídos aqui para evitar
     * dupla baixa.
     */
    private function baixarEstoqueVendaDireta(Venda $venda): void
    {
        // Produto IDs que já foram baixados via pedido vinculado a esta venda
        $produtosVindosDePedido = ItensPedido::where('item_pedido_venda_id', $venda->id)
            ->pluck('item_pedido_produto_id')
            ->unique()
            ->toArray();

        $itens = $venda->itensVenda()
            ->whereNotIn('item_venda_produto_id', $produtosVindosDePedido)
            // Pizza de sabores só nasce em pedido (o PDV avulso não monta
            // sabores) — o estoque dela já foi baixado pelo PedidoObserver.
            ->whereNull('item_venda_sabores')
            ->where('item_venda_status', 'INSERIDO')
            ->with(['produto', 'produto.fichaItens', 'produto.fichaItens.insumo'])
            ->get();

        if ($itens->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($itens, $venda) {
            $service = app(EstoqueService::class);

            foreach ($itens as $item) {
                $produto = $item->produto;
                $quantidade = (float) $item->item_venda_quantidade;

                if (! $produto) {
                    continue;
                }

                $opts = [
                    'referencia' => $venda,
                    'motivo' => "Baixa venda direta #{$venda->id}",
                ];

                foreach ($service->itensConsumo($produto, $quantidade) as $consumo) {
                    $insumo = $consumo['produto'];

                    if (! $insumo->produto_controla_estoque) {
                        continue;
                    }

                    $service->registrarSaida($insumo, $consumo['quantidade'], $item->item_venda_cortesia ? MovimentacaoOrigemEnum::CORTESIA : MovimentacaoOrigemEnum::VENDA, $opts);
                }
            }
        });
    }
}

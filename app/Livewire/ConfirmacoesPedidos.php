<?php

namespace App\Livewire;

use App\Enums\PedidoOrigemEnum;
use App\Exceptions\TransicaoPedidoInvalidaException;
use App\Models\ItensPedido;
use App\Models\OpcoesEntregas;
use App\Models\OpcoesPagamento;
use App\Models\Pedido;
use App\Services\PedidoStatusService;
use App\Services\PromocaoAdicionalService;
use App\Services\PromocaoRelampagoService;
use App\Support\TotaisPedido;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Tela legada /confirmacoes: fila dos pedidos do cardápio online que esperam
 * a loja confirmar. Pedido de app de delivery parceiro não entra nem é
 * tocado aqui (D28): só o painel novo, que exige motivo na recusa, trata.
 */
#[Title('Confirmações de Pedidos')]
class ConfirmacoesPedidos extends Component
{
    public int $contagem = 0;

    public int $pedidoEditandoId = 0;

    public string $editOpcaoEntregaId = '';

    public string $editEndereco = '';

    public string $editPagamentoNome = '';

    public string $editObsPagamento = '';

    public function mount(): void
    {
        abort_unless(auth()->user()->can('accept:pedido'), 403);
    }

    /**
     * Pedidos da fila desta tela, também contados no badge do menu legado
     * (layouts/navigation).
     *
     * @return Builder<Pedido>
     */
    public static function pendentes(): Builder
    {
        return Pedido::where('pedido_status', 'INICIADO')
            ->where('pedido_origem', PedidoOrigemEnum::CARDAPIO);
    }

    public function confirmar(int $id): void
    {
        // Checagem aqui (e não só na rota) porque chamadas Livewire subsequentes
        // vão direto pro endpoint de update do componente, sem passar pelo
        // middleware da rota /confirmacoes.
        abort_unless(auth()->user()->can('accept:pedido'), 403);

        $pedido = Pedido::excetoAppParceiro()->find($id);

        if (! $pedido) {
            return;
        }

        try {
            app(PedidoStatusService::class)->confirmar($pedido, auth()->user());
        } catch (TransicaoPedidoInvalidaException) {
            // Já não está mais em INICIADO (outro operador confirmou/rejeitou
            // antes) — a lista reflete o estado real no próximo poll.
        }
    }

    public function cancelar(int $id): void
    {
        abort_unless(auth()->user()->can('reject:pedido'), 403);

        $pedido = Pedido::where('id', $id)->where('pedido_status', 'INICIADO')->excetoAppParceiro()->first();
        if (! $pedido) {
            return;
        }

        DB::transaction(function () use ($pedido) {
            // Devolve ao saldo qualquer promoção relâmpago/adicional consumida
            // pelos itens deste pedido (checkout público) antes de cancelá-lo.
            app(PromocaoRelampagoService::class)->estornarPedido($pedido);
            app(PromocaoAdicionalService::class)->estornarPedido($pedido);

            $pedido->update([
                'pedido_status' => 'CANCELADO',
                'pedido_datahora_cancelado' => now(),
            ]);
        });
    }

    public function abrirEdicao(int $id): void
    {
        $pedido = Pedido::excetoAppParceiro()->find($id);
        if (! $pedido) {
            return;
        }

        $this->pedidoEditandoId = $id;
        $this->editOpcaoEntregaId = (string) ($pedido->pedido_opcaoentrega_id ?? '');
        $this->editEndereco = $pedido->pedido_endereco_entrega ?? '';
        $this->editPagamentoNome = $pedido->pedido_descricao_pagamento ?? '';
        $this->editObsPagamento = $pedido->pedido_observacao_pagamento ?? '';
    }

    public function fecharEdicao(): void
    {
        $this->pedidoEditandoId = 0;
        $this->editOpcaoEntregaId = '';
        $this->editEndereco = '';
        $this->editPagamentoNome = '';
        $this->editObsPagamento = '';
    }

    public function salvarAlteracoes(): void
    {
        abort_unless(auth()->user()->can('accept:pedido'), 403);

        if (! $this->pedidoEditandoId) {
            return;
        }

        $pedido = Pedido::where('id', $this->pedidoEditandoId)
            ->where('pedido_status', 'INICIADO')
            ->excetoAppParceiro()
            ->first();

        if ($pedido) {
            $itens = ItensPedido::where('item_pedido_pedido_id', $pedido->id)
                ->where('item_pedido_status', 'INSERIDO')
                ->get();

            $opcao = $this->editOpcaoEntregaId ? OpcoesEntregas::find($this->editOpcaoEntregaId) : null;
            $totais = TotaisPedido::paraItens($itens, $opcao);

            $pedido->update([
                'pedido_opcaoentrega_id' => $this->editOpcaoEntregaId ?: null,
                'pedido_endereco_entrega' => $this->editEndereco ?: null,
                'pedido_descricao_pagamento' => $this->editPagamentoNome ?: null,
                'pedido_observacao_pagamento' => $this->editObsPagamento ?: null,
                'pedido_valor_itens' => $totais['itens'],
                'pedido_valor_desconto' => $totais['desconto'],
                'pedido_valor_frete' => $totais['frete'],
                'pedido_valor_total' => $totais['total'],
            ]);
        }

        $this->fecharEdicao();
    }

    public function render()
    {
        $pedidos = static::pendentes()
            ->with([
                'cliente',
                'opcaoEntrega',
                'item_pedido_pedido_id' => fn ($q) => $q
                    ->where('item_pedido_status', 'INSERIDO')
                    ->with('produto.categoria'),
            ])
            ->orderBy('created_at')
            ->get();

        $novaContagem = $pedidos->count();
        $temNovo = $novaContagem > $this->contagem && $this->contagem > 0;
        $this->contagem = $novaContagem;

        if ($temNovo) {
            $this->dispatch('novo-pedido');
        }

        $opcoesEntregas = OpcoesEntregas::orderBy('opcaoentrega_nome')->get();
        $opcoesPagamento = OpcoesPagamento::semCarteira()->recebidasNaLoja()->orderBy('opcaopag_nome')->get();

        return view('livewire.confirmacoes-pedidos', compact('pedidos', 'opcoesEntregas', 'opcoesPagamento'));
    }
}

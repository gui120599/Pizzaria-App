<?php

namespace App\Services\Integracao\Pedidos;

use App\Enums\StatusPedidoEnum;
use App\Models\ItensPedido;
use App\Models\OpcoesPagamento;
use App\Models\Pedido;
use App\Models\Venda;
use App\Services\LancamentoPagamentosVendaService;
use App\Services\VendaAutomaticaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Venda do pedido de app de delivery, criada no "Retirado" (D23), no molde da
 * venda automática da Stone (VendaAutomaticaService):
 *
 * - venda na única sessão de caixa ABERTA, ou órfã com zero ou 2+;
 * - itens via lancarPedido;
 * - um pagamento na forma do canal (canais_integracao.forma_pagamento_id)
 *   pelo total da venda: o cliente já pagou no app;
 * - FinalizacaoVendaService::finalizar, que põe o pedido em FINALIZADO.
 *
 * Nunca emite NFC-e: a nota é responsabilidade do app, e a forma do canal não
 * tem envio automático (Venda::exigeEnvioNfe).
 *
 * Nunca lança: chamado depois do commit da transição para ENTREGUE
 * (PedidoExternoStatusObserver), não pode desfazê-la. Sem forma no canal ou
 * com erro, tudo volta atrás, o pedido fica ENTREGUE sem venda (aparece em
 * Pendências) e o comando integracao:finalizar-pedidos tenta de novo.
 */
class FinalizadorVendaPedidoExterno
{
    public function __construct(
        private readonly VendaAutomaticaService $vendaAutomatica,
        private readonly LancamentoPagamentosVendaService $pagamentos,
    ) {}

    /**
     * Idempotente: pedido que já tem venda não ganha outra.
     *
     * @return string|null por que a venda não foi finalizada; null quando o
     *                     pedido está com a venda finalizada (agora ou antes)
     */
    public function finalizar(Pedido $pedido): ?string
    {
        try {
            return DB::transaction(fn (): ?string => $this->finalizarTravado($pedido));
        } catch (Throwable $erro) {
            report($erro);

            return 'Erro ao criar a venda: '.$erro->getMessage();
        }
    }

    private function finalizarTravado(Pedido $pedido): ?string
    {
        $pedido = Pedido::whereKey($pedido->getKey())->lockForUpdate()->first();

        if ($pedido === null) {
            return 'Pedido não encontrado.';
        }

        if ($pedido->pedido_venda_id !== null || $pedido->status() === StatusPedidoEnum::FINALIZADO) {
            return null;
        }

        if (! $pedido->ehDeAppParceiro()) {
            return "O pedido #{$pedido->id} não é de app de delivery.";
        }

        if ($pedido->status() !== StatusPedidoEnum::ENTREGUE) {
            return "O pedido #{$pedido->id} está {$pedido->pedido_status}; a venda só é criada no Retirado (ENTREGUE).";
        }

        $vendaExistenteId = ItensPedido::where('item_pedido_pedido_id', $pedido->id)
            ->whereNotNull('item_pedido_venda_id')
            ->value('item_pedido_venda_id');

        if ($vendaExistenteId !== null) {
            return "Os itens do pedido #{$pedido->id} já estão na venda #{$vendaExistenteId}; conclua essa venda no caixa.";
        }

        $canal = $pedido->pedidoExterno?->canal;
        $forma = $canal?->formaPagamento;

        if ($forma === null) {
            $motivo = 'O canal '.($canal->nome ?? '(sem canal)').' não tem forma de pagamento configurada (Criar forma do canal, na tela do canal).';

            Log::warning('Pedido de app retirado sem venda: '.$motivo, ['pedido_id' => $pedido->id, 'canal_id' => $canal?->id]);

            return $motivo;
        }

        $venda = $this->vendaAutomatica->criarComPedidos(
            collect([$pedido]),
            $this->vendaAutomatica->sessaoAbertaUnicaId(),
            $pedido->pedido_cliente_id,
        );

        $this->pagarNoApp($venda, $forma);

        $this->vendaAutomatica->finalizarComPedidos($venda->fresh());

        return null;
    }

    /** Pagamento único na forma do canal, pelo que a venda deve. */
    private function pagarNoApp(Venda $venda, OpcoesPagamento $forma): void
    {
        $total = round((float) $venda->venda_valor_total, 2);

        if ($total <= 0) {
            return;
        }

        $this->pagamentos->gravar($venda, $forma, $total, $total);
    }
}

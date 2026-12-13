<?php

namespace App\Services\Integracao\Repasses;

use App\Enums\StatusRepasseApp;
use App\Enums\TratamentoItemRepasse;
use App\Models\IntegracaoRepasseItem;
use App\Models\PedidoExterno;
use Illuminate\Database\Eloquent\Builder;

/**
 * Onde um pedido do app já foi repassado (correção da receita em dobro, Fase
 * 5A): o repasse confirmado que já levou o pedido, por um destes caminhos:
 * - o `repasse_id` do pedido (a confirmação marca só repasse confirmado; o
 *   estorno solta);
 * - uma linha aceita como ajuste num repasse confirmado do mesmo canal, pelo
 *   `pedido_externo_id` ou pelo `id_externo` (o pedido cancelado e cobrado
 *   ou o pedido que não existia no ERP, que não marcam o pedido mas já
 *   lançaram a receita).
 *
 * O repasse atual fica de fora da busca.
 */
final class RepassesAnteriores
{
    /**
     * @param  array<int, int>  $porPedido  pedido_externo_id => repasse anterior
     * @param  array<string, int>  $porIdExterno  id_externo => repasse anterior
     */
    private function __construct(
        private readonly array $porPedido,
        private readonly array $porIdExterno,
    ) {}

    /**
     * @param  list<int>  $pedidoIds
     * @param  list<string>  $idsExternos
     */
    public static function buscar(int $canalId, int $repasseAtualId, array $pedidoIds, array $idsExternos): self
    {
        $pedidoIds = array_values(array_unique(array_filter($pedidoIds)));
        $idsExternos = array_values(array_unique(array_diff($idsExternos, [IntegracaoRepasseItem::ID_DIFERENCA_TOTAL])));
        $porPedido = [];
        $porIdExterno = [];

        if ($pedidoIds !== []) {
            foreach (PedidoExterno::query()->whereKey($pedidoIds)->whereNotNull('repasse_id')->where('repasse_id', '!=', $repasseAtualId)->get(['id', 'repasse_id']) as $pedidoExterno) {
                $porPedido[$pedidoExterno->id] = (int) $pedidoExterno->repasse_id;
            }
        }

        if ($pedidoIds === [] && $idsExternos === []) {
            return new self($porPedido, $porIdExterno);
        }

        $ajustadas = IntegracaoRepasseItem::query()
            ->where('tratamento', TratamentoItemRepasse::AJUSTE)
            ->where('repasse_id', '!=', $repasseAtualId)
            ->where('id_externo', '!=', IntegracaoRepasseItem::ID_DIFERENCA_TOTAL)
            ->whereHas('repasse', fn (Builder $query): Builder => $query->where('canal_id', $canalId)->where('status', StatusRepasseApp::CONFIRMADO))
            ->where(fn (Builder $query): Builder => $query->whereIn('pedido_externo_id', $pedidoIds)->orWhereIn('id_externo', $idsExternos))
            ->orderBy('repasse_id')
            ->get(['repasse_id', 'pedido_externo_id', 'id_externo']);

        foreach ($ajustadas as $linha) {
            if ($linha->pedido_externo_id !== null) {
                $porPedido[$linha->pedido_externo_id] ??= (int) $linha->repasse_id;
            }

            $porIdExterno[$linha->id_externo] ??= (int) $linha->repasse_id;
        }

        return new self($porPedido, $porIdExterno);
    }

    /** O repasse confirmado que já levou o pedido (ou o id do app), ou null. */
    public function de(?int $pedidoExternoId, string $idExterno): ?int
    {
        $doPedido = $pedidoExternoId === null ? null : ($this->porPedido[$pedidoExternoId] ?? null);

        return $doPedido ?? $this->porIdExterno[$idExterno] ?? null;
    }
}

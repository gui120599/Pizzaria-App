<?php

namespace App\Services\Integracao\Pedidos;

use App\Models\PedidoExterno;

/**
 * Corpo da situação de um pedido de app: a resposta do
 * GET /pedidos/{id_externo} e os `dados` dos eventos `pedido.*` (D34), para o
 * app usar um parser só.
 */
class SituacaoPedidoExterno
{
    /**
     * @return array{pedido_id: int, id_externo: string, status: string, status_atualizado_em: ?string, tempo_estimado_minutos: ?int, motivo: ?string, alertas: list<array<string, mixed>>}
     */
    public static function de(PedidoExterno $pedidoExterno): array
    {
        return [
            'pedido_id' => (int) $pedidoExterno->pedido_id,
            'id_externo' => $pedidoExterno->id_externo,
            'status' => $pedidoExterno->status_externo,
            'status_atualizado_em' => $pedidoExterno->status_atualizado_em?->toIso8601String(),
            'tempo_estimado_minutos' => $pedidoExterno->tempo_estimado_minutos,
            'motivo' => self::motivo($pedidoExterno),
            'alertas' => $pedidoExterno->alertas ?? [],
        ];
    }

    /** Motivo do ERP (rótulo e observação) quando o pedido foi recusado ou cancelado. */
    private static function motivo(PedidoExterno $pedidoExterno): ?string
    {
        if (! in_array($pedidoExterno->status_externo, [StatusExternoPedido::RECUSADO, StatusExternoPedido::CANCELADO], true)) {
            return null;
        }

        $pedido = $pedidoExterno->pedido;
        $rotulo = $pedido->pedido_motivo_cancelamento?->label();
        $observacao = filled($pedido->pedido_motivo_cancelamento_observacao) ? (string) $pedido->pedido_motivo_cancelamento_observacao : null;

        if ($rotulo !== null && $observacao !== null) {
            return "{$rotulo} ({$observacao})";
        }

        return $rotulo ?? $observacao;
    }
}

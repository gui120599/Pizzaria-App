<?php

namespace App\Services\Integracao\Pedidos;

use App\Enums\StatusPedidoEnum;
use App\Models\Pedido;
use App\Models\PedidoExterno;

/**
 * Mapa do status do pedido no ERP para o status do contrato com os apps de
 * delivery (D27). Sem status novo no ERP: o pedido de app segue o fluxo de
 * retirada (sem opção de entrega), então ENTREGUE é "retirado".
 *
 * CANCELADO vira "recusado" só quando a equipe recusou: o pedido nunca passou
 * de INICIADO (pelo histórico de status) e o cancelamento não foi pedido pelo
 * app. Vira "cancelado" quando já tinha sido aceito ou quando o próprio app
 * pediu o cancelamento (`pedidos_externos.cancelamento_solicitado_em`,
 * gravado pelo CancelamentoPedidoExterno), mesmo em aguardando_aceite.
 */
class StatusExternoPedido
{
    public const AGUARDANDO_ACEITE = 'aguardando_aceite';

    public const ACEITO = 'aceito';

    public const EM_PREPARO = 'em_preparo';

    public const PRONTO = 'pronto';

    public const RETIRADO = 'retirado';

    public const CONCLUIDO = 'concluido';

    public const RECUSADO = 'recusado';

    public const CANCELADO = 'cancelado';

    /**
     * EM TRANSPORTE não acontece em pedido de app (sem opção de entrega, D16);
     * se acontecer, o pedido já saiu da loja, então vale como "retirado".
     *
     * Pedido de teste (D45) não é recalculado: devolve o próprio status_externo.
     *
     * @param  PedidoExterno|null  $pedidoExterno  os dados do app do pedido; null lê pela relação
     */
    public static function de(Pedido $pedido, ?PedidoExterno $pedidoExterno = null): string
    {
        if ($pedidoExterno?->ehTeste()) {
            return (string) $pedidoExterno->status_externo;
        }

        return match (StatusPedidoEnum::from((string) $pedido->pedido_status)) {
            StatusPedidoEnum::INICIADO => self::AGUARDANDO_ACEITE,
            StatusPedidoEnum::ABERTO => self::ACEITO,
            StatusPedidoEnum::PREPARANDO => self::EM_PREPARO,
            StatusPedidoEnum::PRONTO => self::PRONTO,
            StatusPedidoEnum::EM_TRANSPORTE, StatusPedidoEnum::ENTREGUE => self::RETIRADO,
            StatusPedidoEnum::FINALIZADO => self::CONCLUIDO,
            StatusPedidoEnum::CANCELADO => self::foiAceito($pedido) || self::appPediuCancelamento($pedido, $pedidoExterno) ? self::CANCELADO : self::RECUSADO,
        };
    }

    /** Rótulo em pt-BR do status do contrato (simulador de pedidos de teste). */
    public static function rotulo(string $status): string
    {
        return match ($status) {
            self::AGUARDANDO_ACEITE => 'Aguardando aceite',
            self::ACEITO => 'Aceito',
            self::EM_PREPARO => 'Em preparo',
            self::PRONTO => 'Pronto',
            self::RETIRADO => 'Retirado',
            self::CONCLUIDO => 'Concluído',
            self::RECUSADO => 'Recusado',
            self::CANCELADO => 'Cancelado',
            default => $status,
        };
    }

    private static function appPediuCancelamento(Pedido $pedido, ?PedidoExterno $pedidoExterno): bool
    {
        return ($pedidoExterno ?? $pedido->pedidoExterno)?->cancelamento_solicitado_em !== null;
    }

    /** Se o histórico registra alguma passagem para além de INICIADO (fora o próprio cancelamento). */
    private static function foiAceito(Pedido $pedido): bool
    {
        return $pedido->historicoStatus()
            ->whereNotIn('hsp_status_para', [StatusPedidoEnum::INICIADO->value, StatusPedidoEnum::CANCELADO->value])
            ->exists();
    }
}

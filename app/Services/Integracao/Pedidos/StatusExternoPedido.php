<?php

namespace App\Services\Integracao\Pedidos;

use App\Enums\StatusPedidoEnum;
use App\Models\Pedido;

/**
 * Mapa do status do pedido no ERP para o status do contrato com os apps de
 * delivery (D27). Sem status novo no ERP: o pedido de app segue o fluxo de
 * retirada (sem opção de entrega), então ENTREGUE é "retirado".
 *
 * CANCELADO vira "recusado" quando o pedido nunca passou de INICIADO (a loja
 * não aceitou), pelo histórico de status, e "cancelado" quando já tinha sido
 * aceito.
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
     */
    public static function de(Pedido $pedido): string
    {
        return match (StatusPedidoEnum::from((string) $pedido->pedido_status)) {
            StatusPedidoEnum::INICIADO => self::AGUARDANDO_ACEITE,
            StatusPedidoEnum::ABERTO => self::ACEITO,
            StatusPedidoEnum::PREPARANDO => self::EM_PREPARO,
            StatusPedidoEnum::PRONTO => self::PRONTO,
            StatusPedidoEnum::EM_TRANSPORTE, StatusPedidoEnum::ENTREGUE => self::RETIRADO,
            StatusPedidoEnum::FINALIZADO => self::CONCLUIDO,
            StatusPedidoEnum::CANCELADO => self::foiAceito($pedido) ? self::CANCELADO : self::RECUSADO,
        };
    }

    /** Se o histórico registra alguma passagem para além de INICIADO (fora o próprio cancelamento). */
    private static function foiAceito(Pedido $pedido): bool
    {
        return $pedido->historicoStatus()
            ->whereNotIn('hsp_status_para', [StatusPedidoEnum::INICIADO->value, StatusPedidoEnum::CANCELADO->value])
            ->exists();
    }
}

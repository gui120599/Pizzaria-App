<?php

namespace App\Exceptions;

use App\Models\PedidoExterno;
use App\Services\Integracao\Pedidos\StatusExternoPedido;
use RuntimeException;

/**
 * O pedido do app não entra em repasse (Fase 5A): é pedido de teste, não tem
 * pedido no ERP ou ainda não foi retirado ou concluído (inclusive recusado ou
 * cancelado). Lançada por PrevisaoRepasse::prever().
 */
class PedidoForaDoRepasseException extends RuntimeException
{
    public static function para(PedidoExterno $pedidoExterno): self
    {
        if ($pedidoExterno->ehTeste() || $pedidoExterno->pedido_id === null) {
            return new self("O pedido {$pedidoExterno->id_externo} é de teste e não entra em repasse.");
        }

        $status = StatusExternoPedido::rotulo((string) $pedidoExterno->status_externo);

        return new self("O pedido {$pedidoExterno->id_externo} está {$status}: só pedido retirado ou concluído entra em repasse.");
    }
}

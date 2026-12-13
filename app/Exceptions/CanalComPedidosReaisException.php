<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * O canal de integração tem pedidos reais (pedidos_externos ligados a pedidos
 * do ERP) e não pode ser apagado definitivamente: o registro do pedido do app
 * é histórico da operação. Só a exclusão comum (lixeira) vale para ele.
 */
class CanalComPedidosReaisException extends RuntimeException
{
    public const MENSAGEM = 'Este canal tem pedidos reais e não pode ser apagado definitivamente.';

    public static function make(): self
    {
        return new self(self::MENSAGEM);
    }
}

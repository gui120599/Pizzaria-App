<?php

namespace App\Services\Integracao\Pedidos;

use App\Models\Pedido;
use App\Models\PedidoExterno;

/**
 * Resultado de CriadorDePedidoExterno::criar(): o pedido do ERP, os dados do
 * app ligados a ele e se foi criado agora (`criado = false` quando o mesmo
 * id_externo já tinha chegado pelo canal: idempotência do POST /pedidos).
 * Pedido de teste (D45) não tem pedido no ERP: `pedido` é null.
 */
final class ResultadoPedidoExterno
{
    public function __construct(
        public readonly ?Pedido $pedido,
        public readonly PedidoExterno $pedidoExterno,
        public readonly bool $criado,
    ) {}
}

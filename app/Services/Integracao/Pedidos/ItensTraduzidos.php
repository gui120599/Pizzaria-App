<?php

namespace App\Services\Integracao\Pedidos;

use App\Services\LinhaPrecificada;

/**
 * Resultado de TradutorItensExternos: uma linha por item do app, na ordem do
 * payload, pronta para LancamentoItemPedidoService::gravar(), e os alertas
 * que não impedem o pedido (divergência de preço, produto pausado).
 *
 * @phpstan-type Alerta array{tipo: string, mensagem: string, item: int}
 */
final class ItensTraduzidos
{
    /**
     * @param  list<LinhaPrecificada>  $linhas
     * @param  list<Alerta>  $alertas  `item` é o índice do item no payload
     */
    public function __construct(
        public readonly array $linhas,
        public readonly array $alertas,
    ) {}
}

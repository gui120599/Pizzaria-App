<?php

namespace App\Http\Requests\Concerns;

use App\Models\Pedido;
use Closure;
use Illuminate\Validation\Validator;

/**
 * Form Request das telas legadas que gravam item de pedido com preço do
 * balcão (ItensPedidoController, AdicionaisItemPedidoController): recusa,
 * com 422 e a mensagem em "pedido", quando o pedido é de app de delivery
 * parceiro (D21). Itens e preço desse pedido vêm do app.
 */
trait RecusaPedidoDeAppParceiro
{
    /** Pedido que a requisição altera; null quando não se acha (a ação trata). */
    abstract protected function pedidoAlterado(): ?Pedido;

    /** @return list<Closure(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $pedido = $this->pedidoAlterado();

                if ($pedido?->ehDeAppParceiro()) {
                    $validator->errors()->add('pedido', $pedido->avisoEdicaoAppParceiro());
                }
            },
        ];
    }
}

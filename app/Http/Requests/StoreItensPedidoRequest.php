<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\RecusaPedidoDeAppParceiro;
use App\Models\Pedido;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreItensPedidoRequest extends FormRequest
{
    use RecusaPedidoDeAppParceiro;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            //
        ];
    }

    protected function pedidoAlterado(): ?Pedido
    {
        return Pedido::find($this->integer('item_pedido_pedido_id'));
    }
}

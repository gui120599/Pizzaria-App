<?php

namespace App\Http\Requests\Parceiros;

use App\Exceptions\PedidoExternoInvalidoException;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Formato do corpo do POST /api/parceiros/v1/pedidos (contrato da Fase 2,
 * §3): campos obrigatórios e tipos. As regras que dependem do cadastro
 * (produto do canal, sabores, perguntas, adicionais e totais) ficam no
 * TradutorItensExternos. Falha de validação responde no mesmo formato 422
 * do tradutor: {"erro": "pedido_invalido", "mensagem", "erros"}.
 */
class ArmazenarPedidoParceiroRequest extends FormRequest
{
    /** O canal já foi autenticado pelo middleware parceiro.canal. */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * A quantidade do item é inteira: o subtotal do contrato é quantidade ×
     * (preço + opções), e o ERP cobra o adicional por unidade inteira.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'id_externo' => ['required', 'string', 'max:100'],
            'criado_em' => ['nullable', 'date'],
            'cliente' => ['required', 'array'],
            'cliente.nome' => ['required', 'string', 'max:150'],
            'cliente.telefone' => ['nullable', 'string', 'max:30'],
            'itens' => ['required', 'array', 'min:1'],
            'itens.*' => ['array'],
            'itens.*.produto_id' => ['required', 'integer'],
            'itens.*.quantidade' => ['required', 'integer', 'min:1', 'max:999'],
            'itens.*.preco_unitario' => ['required', 'numeric', 'min:0'],
            'itens.*.observacao' => ['nullable', 'string', 'max:500'],
            'itens.*.opcoes' => ['nullable', 'array'],
            'itens.*.opcoes.*' => ['array'],
            'itens.*.opcoes.*.opcao_id' => ['required', 'string', 'max:60'],
            'itens.*.opcoes.*.quantidade' => ['required', 'integer', 'min:1'],
            'itens.*.opcoes.*.preco' => ['required', 'numeric', 'min:0'],
            'valores' => ['required', 'array'],
            'valores.subtotal' => ['required', 'numeric', 'min:0'],
            'valores.desconto' => ['required', 'numeric', 'min:0', 'lte:valores.subtotal'],
            'valores.taxa_entrega' => ['required', 'numeric', 'min:0'],
            'valores.total' => ['required', 'numeric', 'min:0'],
            'pagamento' => ['required', 'array'],
            'pagamento.pago_online' => ['required', 'accepted'],
            'pagamento.metodo' => ['nullable', 'string', 'max:30'],
            'pagamento.valor' => ['required', 'numeric', 'min:0'],
            'observacao' => ['nullable', 'string', 'max:500'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'pagamento.pago_online.accepted' => 'Só são aceitos pedidos pagos online (pago_online = true).',
            'valores.desconto.lte' => 'O desconto não pode ser maior que o subtotal.',
            'itens.*.opcoes.*.quantidade.min' => 'A quantidade da opção deve ser pelo menos 1.',
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'id_externo' => 'id_externo',
            'criado_em' => 'criado_em',
            'cliente' => 'cliente',
            'cliente.nome' => 'nome do cliente',
            'cliente.telefone' => 'telefone do cliente',
            'itens' => 'itens',
            'itens.*.produto_id' => 'produto do item',
            'itens.*.quantidade' => 'quantidade do item',
            'itens.*.preco_unitario' => 'preço unitário do item',
            'itens.*.observacao' => 'observação do item',
            'itens.*.opcoes' => 'opções do item',
            'itens.*.opcoes.*.opcao_id' => 'id da opção',
            'itens.*.opcoes.*.quantidade' => 'quantidade da opção',
            'itens.*.opcoes.*.preco' => 'preço da opção',
            'valores' => 'valores',
            'valores.subtotal' => 'subtotal',
            'valores.desconto' => 'desconto',
            'valores.taxa_entrega' => 'taxa de entrega',
            'valores.total' => 'total',
            'pagamento' => 'pagamento',
            'pagamento.pago_online' => 'pago online',
            'pagamento.metodo' => 'método de pagamento',
            'pagamento.valor' => 'valor pago',
            'observacao' => 'observação',
        ];
    }

    /** @throws PedidoExternoInvalidoException */
    protected function failedValidation(Validator $validator): void
    {
        throw new PedidoExternoInvalidoException(
            $validator->errors()->toArray(),
            'O pedido tem campos ausentes ou em formato inválido.',
        );
    }
}

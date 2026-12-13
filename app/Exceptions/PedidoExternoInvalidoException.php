<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pedido recebido de um app de delivery recusado pela validação (D19): o app
 * corrige na integração. Os erros vêm por caminho do payload, no formato do
 * Laravel (`'itens.0.opcoes.1.opcao_id' => ['mensagem']`), para a resposta
 * 422 apontar exatamente o que está errado.
 *
 * Lançada pelo TradutorItensExternos (regras do cadastro) e pelo
 * ArmazenarPedidoParceiroRequest (formato), e renderizada aqui no formato do
 * contrato: {"erro": "pedido_invalido", "mensagem", "erros"}. Erro do
 * cliente da API: fica fora do log (Handler::$dontReport).
 */
class PedidoExternoInvalidoException extends RuntimeException
{
    /**
     * @param  array<string, list<string>>  $erros  caminho no payload => mensagens em pt-BR
     */
    public function __construct(public readonly array $erros, string $mensagem = 'O pedido tem itens ou valores inválidos.')
    {
        parent::__construct($mensagem);
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'erro' => 'pedido_invalido',
            'mensagem' => $this->getMessage(),
            'erros' => $this->erros,
        ], Response::HTTP_UNPROCESSABLE_ENTITY, options: JSON_UNESCAPED_UNICODE);
    }
}

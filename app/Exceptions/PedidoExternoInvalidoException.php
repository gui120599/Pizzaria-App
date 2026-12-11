<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Pedido recebido de um app de delivery recusado pela validação (D19): o app
 * corrige na integração. Os erros vêm por caminho do payload, no formato do
 * Laravel (`'itens.0.opcoes.1.opcao_id' => ['mensagem']`), para a resposta
 * 422 apontar exatamente o que está errado.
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
}

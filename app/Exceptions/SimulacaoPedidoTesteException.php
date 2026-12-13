<?php

namespace App\Exceptions;

use App\Models\PedidoExterno;
use RuntimeException;

/**
 * O simulador de pedidos de teste (Fase 4, D46) recusou a operação: o pedido
 * não é de teste ou a transição não vale para o status atual do contrato
 * (por exemplo, outra pessoa ou o avanço automático já mudou o pedido).
 */
class SimulacaoPedidoTesteException extends RuntimeException
{
    public static function naoEhTeste(PedidoExterno $pedidoExterno): self
    {
        return new self("O pedido {$pedidoExterno->id_externo} não é de teste: só pedidos de teste podem ser simulados.");
    }

    /**
     * @param  string  $acao  o que se tentou, no infinitivo depois de "não pode" (ex.: "ser aceito")
     * @param  string  $statusAtual  rótulo do status atual do contrato
     */
    public static function transicaoInvalida(PedidoExterno $pedidoExterno, string $acao, string $statusAtual): self
    {
        return new self("O pedido {$pedidoExterno->id_externo} não pode {$acao}: o status atual é \"{$statusAtual}\".");
    }

    public static function tempoInvalido(int $minutos): self
    {
        return new self("O tempo estimado precisa ficar entre 5 e 240 minutos (informado: {$minutos}).");
    }
}

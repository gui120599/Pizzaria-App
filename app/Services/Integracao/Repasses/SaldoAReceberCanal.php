<?php

namespace App\Services\Integracao\Repasses;

/**
 * Conferência do saldo da conta "A receber – <app>" (D60): o saldo da conta
 * da forma do canal × o bruto (valor da venda) dos pedidos do canal que
 * entram em repasse e ainda não foram repassados. Diferença zero = a conta
 * guarda exatamente o que o app ainda deve. É só informativa: pedido de
 * sessão ainda não contabilizada, por exemplo, ainda não está na conta.
 * `saldo` e `diferenca` são null quando a forma do canal não tem conta.
 */
final readonly class SaldoAReceberCanal
{
    public function __construct(
        public ?int $contaId,
        public ?float $saldo,
        public float $brutoPendente,
        public int $pedidosPendentes,
        public ?float $diferenca,
    ) {}
}

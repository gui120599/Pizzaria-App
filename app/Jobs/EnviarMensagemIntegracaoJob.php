<?php

namespace App\Jobs;

use App\Models\IntegracaoMensagem;
use App\Services\Integracao\Saida\EnviadorDeWebhook;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Primeira tentativa de envio de uma mensagem de saída, logo depois da
 * resposta HTTP (dispatchAfterResponse, D31), para não atrasar quem originou
 * o fato. Só chama o enviador: a reserva da linha, a ordem por pedido e as
 * retentativas ficam com ele, e o que não sair aqui o comando
 * integracao:enviar-mensagens reprocessa.
 */
class EnviarMensagemIntegracaoJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $mensagemId) {}

    public function handle(EnviadorDeWebhook $enviador): void
    {
        $mensagem = IntegracaoMensagem::find($this->mensagemId);

        if ($mensagem === null) {
            return;
        }

        $enviador->enviar($mensagem);
    }
}

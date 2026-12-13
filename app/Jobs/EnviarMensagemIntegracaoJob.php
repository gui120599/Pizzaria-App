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
 *
 * Não tenta enquanto o canal está na trava de "app sem conexão"
 * (EnviadorDeWebhook::canalSemConexao, 60 s depois de uma falha de conexão):
 * a mensagem fica pendente e o comando assume, para um app fora do ar não
 * segurar um processo PHP a cada fato.
 */
class EnviarMensagemIntegracaoJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $mensagemId) {}

    public function handle(EnviadorDeWebhook $enviador): void
    {
        $mensagem = IntegracaoMensagem::find($this->mensagemId);

        if ($mensagem === null || ($mensagem->canal_id !== null && EnviadorDeWebhook::canalSemConexao($mensagem->canal_id))) {
            return;
        }

        $enviador->enviar($mensagem);
    }
}

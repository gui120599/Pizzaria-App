<?php

namespace App\Jobs;

use App\Models\Venda;
use App\Services\Stone\StoneRecebimentoService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Mantém as ordens Listado da venda iguais ao saldo depois de um pagamento
 * (fecha a parcial e reenvia pelo que falta). Roda depois da resposta do
 * webhook (dispatchAfterResponse), que precisa responder rápido; as chamadas
 * à Stone acontecem aqui. Idempotente — o stone:conciliar-pedidos refaz o
 * que falhar.
 */
class AjustarCobrancaListadoJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $vendaId) {}

    public function handle(StoneRecebimentoService $recebimento): void
    {
        $venda = Venda::find($this->vendaId);

        if (! $venda) {
            return;
        }

        try {
            $recebimento->ajustarCobrancasListadoAoSaldo($venda);
        } catch (\Throwable $e) {
            Log::channel('stone')->error('Falha inesperada ao ajustar a ordem Listado ao saldo', [
                'venda_id' => $this->vendaId, 'erro' => $e->getMessage(),
            ]);
        }
    }
}

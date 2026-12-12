<?php

namespace App\Console\Commands;

use App\Models\Pedido;
use App\Notifications\Integracao\AceiteAtrasadoNotification;
use App\Services\Cozinha\ProducaoService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

/**
 * Avisa os gestores (uma vez por pedido) quando um pedido de app de delivery
 * passa do minutos_alerta_aceite do canal ainda em INICIADO (D29). Só avisa:
 * não recusa nem mexe no status. O tempo conta do created_at do pedido (a
 * entrada no ERP), a mesma referência do relógio do card e do beep repetido
 * do Painel de Pedidos (Pedido::scopeAppAguardandoAceiteAtrasado).
 */
class IntegracaoAlertarAceite extends Command
{
    protected $signature = 'integracao:alertar-aceite';

    protected $description = 'Notifica os gestores sobre pedidos de app de delivery aguardando aceite além do limite do canal';

    public function handle(): int
    {
        $agora = Carbon::now();

        $pedidos = Pedido::query()
            ->appAguardandoAceiteAtrasado($agora)
            ->with(['pedidoExterno:id,pedido_id,canal_id', 'pedidoExterno.canal' => fn ($q) => $q->withTrashed()->select(['id', 'nome'])])
            ->orderBy('id')
            ->get(['id', 'created_at']);

        if ($pedidos->isEmpty()) {
            $this->info('Nenhum pedido de app aguardando aceite além do limite.');

            return self::SUCCESS;
        }

        $gestores = ProducaoService::gestores();
        $alertados = 0;

        foreach ($pedidos as $pedido) {
            if (! Cache::add("integracao:aceite-atrasado-notificado:{$pedido->id}", true, $agora->copy()->addDay())) {
                continue;
            }

            Notification::send($gestores, new AceiteAtrasadoNotification(
                $pedido,
                $pedido->pedidoExterno?->canal?->nome ?? 'App de delivery',
                (int) $pedido->created_at->diffInMinutes($agora),
            ));
            $alertados++;
        }

        $this->info("{$alertados} pedido(s) de app aguardando aceite notificado(s).");

        return self::SUCCESS;
    }
}

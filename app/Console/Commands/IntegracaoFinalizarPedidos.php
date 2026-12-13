<?php

namespace App\Console\Commands;

use App\Enums\PedidoOrigemEnum;
use App\Enums\StatusPedidoEnum;
use App\Models\Pedido;
use App\Services\Integracao\Pedidos\FinalizadorVendaPedidoExterno;
use Illuminate\Console\Command;

/**
 * Tenta de novo a venda dos pedidos de app de delivery retirados (ENTREGUE)
 * que ficaram sem venda: canal sem forma de pagamento na hora do "Retirado"
 * ou erro ao criar a venda (D23). Agendado a cada 5 minutos no Kernel e
 * também manual, depois de corrigir a causa. Não notifica: o aviso aos
 * gestores sai uma vez no "Retirado" (PedidoExternoStatusObserver); aqui as
 * falhas só aparecem na saída, e o comando termina com FAILURE.
 */
class IntegracaoFinalizarPedidos extends Command
{
    protected $signature = 'integracao:finalizar-pedidos';

    protected $description = 'Cria e finaliza a venda dos pedidos de app de delivery retirados que ficaram sem venda';

    public function handle(FinalizadorVendaPedidoExterno $finalizador): int
    {
        $pedidos = Pedido::where('pedido_origem', PedidoOrigemEnum::APP_PARCEIRO->value)
            ->where('pedido_status', StatusPedidoEnum::ENTREGUE->value)
            ->whereNull('pedido_venda_id')
            ->orderBy('id')
            ->get();

        if ($pedidos->isEmpty()) {
            $this->info('Nenhum pedido de app retirado sem venda.');

            return self::SUCCESS;
        }

        $concluidos = 0;
        $falhas = [];

        foreach ($pedidos as $pedido) {
            $motivo = $finalizador->finalizar($pedido);

            if ($motivo === null) {
                $concluidos++;

                continue;
            }

            $falhas[] = [$pedido->id, $motivo];
        }

        $this->info("Vendas concluídas: {$concluidos}. Falharam: ".count($falhas).'.');

        if ($falhas !== []) {
            $this->table(['Pedido', 'Motivo'], $falhas);
        }

        return $falhas === [] ? self::SUCCESS : self::FAILURE;
    }
}

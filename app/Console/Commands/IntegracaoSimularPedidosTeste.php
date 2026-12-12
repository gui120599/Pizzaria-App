<?php

namespace App\Console\Commands;

use App\Models\CanalIntegracao;
use App\Models\PedidoExterno;
use App\Services\Integracao\Pedidos\SimuladorPedidoTeste;
use Illuminate\Console\Command;
use Throwable;

/**
 * Avanço automático dos pedidos de teste (Fase 4, D47): a cada execução, um
 * passo em cada pedido de teste ainda não terminal dos canais ativos em modo
 * teste com a simulação automática ligada (CanalIntegracao::
 * simulacaoAutomaticaLigada, ligada quando a configuração não existe). Assim
 * o parceiro homologa o ciclo inteiro sozinho, a qualquer hora.
 *
 * Um pedido com erro é reportado e não impede os outros.
 */
class IntegracaoSimularPedidosTeste extends Command
{
    protected $signature = 'integracao:simular-pedidos-teste';

    protected $description = 'Avança um passo nos pedidos de teste dos canais em homologação com simulação automática';

    public function handle(SimuladorPedidoTeste $simulador): int
    {
        $canalIds = CanalIntegracao::query()
            ->ativos()
            ->where('modo_teste', true)
            ->get(['id', 'configuracoes'])
            ->filter(fn (CanalIntegracao $canal): bool => $canal->simulacaoAutomaticaLigada())
            ->modelKeys();

        $pedidos = $canalIds === []
            ? collect()
            : PedidoExterno::query()
                ->teste()
                ->whereIn('canal_id', $canalIds)
                ->whereNotIn('status_externo', SimuladorPedidoTeste::TERMINAIS)
                ->orderBy('id')
                ->get();

        $avancados = 0;
        $falhas = 0;

        foreach ($pedidos as $pedidoExterno) {
            try {
                if ($simulador->avancarUmPasso($pedidoExterno)) {
                    $avancados++;
                }
            } catch (Throwable $erro) {
                report($erro);
                $falhas++;
            }
        }

        $this->info(sprintf('Pedidos de teste avançados: %d. Com erro: %d.', $avancados, $falhas));

        return self::SUCCESS;
    }
}

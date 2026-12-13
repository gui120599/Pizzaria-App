<?php

namespace App\Console\Commands;

use App\Enums\DirecaoMensagemEnum;
use App\Enums\StatusMensagemEnum;
use App\Models\CanalIntegracao;
use App\Models\IntegracaoMensagem;
use App\Models\PedidoExterno;
use App\Services\Integracao\Pedidos\SimuladorPedidoTeste;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Throwable;

/**
 * Avanço automático dos pedidos de teste (Fase 4, D47): a cada execução, um
 * passo em cada pedido de teste ainda não terminal dos canais ativos em modo
 * teste com a simulação automática ligada (CanalIntegracao::
 * simulacaoAutomaticaLigada, ligada quando a configuração não existe). Assim
 * o parceiro homologa o ciclo inteiro sozinho, a qualquer hora.
 *
 * No máximo LIMITE_POR_EXECUCAO pedidos por execução, os mais antigos
 * primeiro (ordem de id): o resto anda no minuto seguinte. O pedido com
 * aviso `pedido.*` ainda pendente fica fora do lote (o simulador não o
 * avançaria), para não ocupar lugar dos outros. Um pedido com erro
 * é reportado e não impede os outros.
 */
class IntegracaoSimularPedidosTeste extends Command
{
    /** Pedidos de teste avançados, no máximo, a cada execução. */
    public const LIMITE_POR_EXECUCAO = 50;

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
                ->whereNotExists(fn (QueryBuilder $query) => $query
                    ->selectRaw('1')
                    ->from('integracao_mensagens')
                    ->whereColumn('integracao_mensagens.canal_id', 'pedidos_externos.canal_id')
                    ->whereNull('integracao_mensagens.pedido_id')
                    ->where('integracao_mensagens.tipo', 'like', IntegracaoMensagem::PREFIXO_EVENTO_PEDIDO.'%')
                    ->whereColumn('integracao_mensagens.payload->dados->id_externo', 'pedidos_externos.id_externo')
                    ->where('integracao_mensagens.direcao', DirecaoMensagemEnum::SAIDA->value)
                    ->where('integracao_mensagens.status', StatusMensagemEnum::PENDENTE->value))
                ->orderBy('id')
                ->limit(self::LIMITE_POR_EXECUCAO)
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

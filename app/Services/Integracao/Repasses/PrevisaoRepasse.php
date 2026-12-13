<?php

namespace App\Services\Integracao\Repasses;

use App\Exceptions\PedidoForaDoRepasseException;
use App\Models\CanalIntegracao;
use App\Models\PedidoExterno;
use App\Services\Integracao\Pedidos\StatusExternoPedido;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Previsão do repasse de um pedido de app (Fase 5A, D56): comissão, taxa fixa,
 * líquido e data esperada, pelas condições comerciais do canal.
 *
 * **Quem entra:** pedido real (não de teste, com pedido no ERP) com o status
 * do contrato `retirado` ou `concluido` (StatusExternoPedido, mantido em
 * `pedidos_externos.status_externo` pelo observer a cada troca de status). É o
 * mesmo ponto em que o FinalizadorVendaPedidoExterno cria a venda. Recusado,
 * cancelado ou ainda em andamento fica fora: `prever()` lança
 * PedidoForaDoRepasseException e `preverVarios()` só conta como ignorado.
 *
 * **Valor da venda (F2):** o `venda_valor_total` da venda do pedido, que já
 * exclui a taxa de entrega do app. Pedido retirado cuja venda ainda não foi
 * criada (forma do canal faltando ou erro; o integracao:finalizar-pedidos
 * tenta de novo) usa `valor_subtotal − valor_desconto` do pedido externo, que
 * é o mesmo total sem a taxa de entrega.
 *
 * **Comissão:** % × venda, arredondada a 2 casas (meio centavo para cima),
 * calculada em centavos para não sofrer com o arredondamento de float.
 *
 * **Data prevista**, a partir da data do pedido (`created_at` do pedido
 * externo, a chegada no ERP, sempre preenchida):
 * - só prazo: data + `repasse_prazo_dias` (0 = no mesmo dia);
 * - só dia da semana: o próximo `repasse_dia_semana` estritamente depois da
 *   data do pedido (pedido feito no próprio dia vai para a semana seguinte);
 * - os dois: o prazo é o mínimo e o dia da semana é quando o app paga, ou
 *   seja, o primeiro `repasse_dia_semana` em ou depois de data + prazo (com
 *   prazo mínimo de 1 dia, como no caso só do dia da semana);
 * - nenhum: null.
 */
class PrevisaoRepasse
{
    /** Status do contrato em que o pedido do app já pode entrar em repasse. */
    public const STATUS_QUE_ENTRAM = [StatusExternoPedido::RETIRADO, StatusExternoPedido::CONCLUIDO];

    /** Relações que o cálculo lê; carregadas de uma vez em preverVarios(). */
    private const RELACOES = ['canal', 'pedido.vendas'];

    /** Se o pedido do app entra em repasse: real, com pedido no ERP, retirado ou concluído. */
    public static function entraNoRepasse(PedidoExterno $pedidoExterno): bool
    {
        return ! $pedidoExterno->ehTeste()
            && $pedidoExterno->pedido_id !== null
            && in_array($pedidoExterno->status_externo, self::STATUS_QUE_ENTRAM, true);
    }

    /**
     * @throws PedidoForaDoRepasseException quando o pedido não entra em repasse
     */
    public function prever(PedidoExterno $pedidoExterno): PrevisaoPedidoRepasse
    {
        if (! self::entraNoRepasse($pedidoExterno)) {
            throw PedidoForaDoRepasseException::para($pedidoExterno);
        }

        $pedidoExterno->loadMissing(self::RELACOES);

        return $this->calcular($pedidoExterno);
    }

    /**
     * Previsão de vários pedidos, com os totais. Carrega canal, pedido e venda
     * de todos de uma vez (sem N+1) e ignora os que não entram em repasse.
     *
     * @param  Collection<int, PedidoExterno>  $pedidosExternos
     */
    public function preverVarios(Collection $pedidosExternos): TotaisPrevisaoRepasse
    {
        $queEntram = new EloquentCollection($pedidosExternos->filter(self::entraNoRepasse(...))->values()->all());
        $queEntram->loadMissing(self::RELACOES);

        $previsoes = [];

        foreach ($queEntram as $pedidoExterno) {
            $previsoes[$pedidoExterno->id] = $this->calcular($pedidoExterno);
        }

        return TotaisPrevisaoRepasse::somar($previsoes, $pedidosExternos->count() - $queEntram->count());
    }

    private function calcular(PedidoExterno $pedidoExterno): PrevisaoPedidoRepasse
    {
        $canal = $pedidoExterno->canal;
        $vendaCentavos = $this->centavos($this->valorVenda($pedidoExterno));
        $comissaoCentavos = $this->percentualEmCentavos($vendaCentavos, (float) ($canal->comissao_percentual ?? 0));
        $taxaFixaCentavos = $this->centavos((float) ($canal->taxa_fixa_pedido ?? 0));

        return new PrevisaoPedidoRepasse(
            pedidoExternoId: $pedidoExterno->id,
            valorVenda: $vendaCentavos / 100,
            comissao: $comissaoCentavos / 100,
            taxaFixa: $taxaFixaCentavos / 100,
            liquido: ($vendaCentavos - $comissaoCentavos - $taxaFixaCentavos) / 100,
            dataPrevista: $this->dataPrevista($canal, $pedidoExterno->created_at),
        );
    }

    /** O total da venda do pedido ou, sem venda ainda, subtotal − desconto do app (F2). */
    private function valorVenda(PedidoExterno $pedidoExterno): float
    {
        $pedido = $pedidoExterno->pedido;

        if ($pedido?->pedido_venda_id !== null) {
            return (float) $pedido->vendas->venda_valor_total;
        }

        return (float) $pedidoExterno->valor_subtotal - (float) $pedidoExterno->valor_desconto;
    }

    private function dataPrevista(CanalIntegracao $canal, CarbonInterface $criadoEm): ?CarbonImmutable
    {
        $prazoDias = $canal->repasse_prazo_dias;
        $diaSemana = $canal->repasse_dia_semana;
        $dataPedido = CarbonImmutable::parse($criadoEm->toDateString());

        if ($diaSemana === null) {
            return $prazoDias === null ? null : $dataPedido->addDays($prazoDias);
        }

        $dataMinima = $dataPedido->addDays(max($prazoDias ?? 0, 1));

        return $dataMinima->dayOfWeek === $diaSemana ? $dataMinima : $dataMinima->next($diaSemana);
    }

    private function centavos(float $valor): int
    {
        return (int) round($valor * 100);
    }

    /**
     * Percentual (2 casas) de um valor em centavos, arredondado ao centavo com
     * meio para cima, só com inteiros.
     */
    private function percentualEmCentavos(int $centavos, float $percentual): int
    {
        $produto = $centavos * (int) round($percentual * 100);
        $resultado = intdiv($produto, 10000);

        return ($produto % 10000) * 2 >= 10000 ? $resultado + 1 : $resultado;
    }
}

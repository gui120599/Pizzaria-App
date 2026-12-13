<?php

namespace App\Services\Integracao\Repasses;

use App\Enums\StatusRepasseApp;
use App\Models\CanalIntegracao;
use App\Models\IntegracaoRepasse;
use App\Models\PedidoExterno;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Quadro "A receber dos apps" (D61) e base do aviso de atraso: para cada
 * canal de produção, o que o app ainda deve à loja. Poucas consultas para
 * todos os canais juntos: os canais (com forma e conta), os pedidos
 * pendentes (PrevisaoRepasse::preverVarios carrega canal, pedido e venda de
 * uma vez) e o último repasse confirmado de cada canal (agregado).
 *
 * Pendente = pedido real, com pedido no ERP, retirado ou concluído e sem
 * `repasse_id`: o mesmo critério do ConfirmacaoRepasse::saldoAReceber, então
 * a diferença daqui é a mesma da conferência do saldo.
 */
class QuadroAReceberApps
{
    public function __construct(private readonly PrevisaoRepasse $previsao) {}

    /**
     * @param  EloquentCollection<int, CanalIntegracao>|null  $canais  padrão: todos os canais de produção
     * @return Collection<int, LinhaAReceberCanal> por id do canal
     */
    public function linhas(?EloquentCollection $canais = null, ?CarbonInterface $hoje = null): Collection
    {
        $hoje = CarbonImmutable::parse(($hoje ?? today())->toDateString());
        $canais ??= CanalIntegracao::query()->deProducao()->orderBy('nome')->get();
        $canais->loadMissing('formaPagamento.contaFinanceira');

        if ($canais->isEmpty()) {
            return collect();
        }

        $previsoes = $this->previsoesPorCanal($canais);

        $ultimos = IntegracaoRepasse::query()
            ->whereIn('canal_id', $canais->modelKeys())
            ->where('status', StatusRepasseApp::CONFIRMADO)
            ->groupBy('canal_id')
            ->selectRaw('canal_id, MAX(data_credito) as ultimo_credito')
            ->pluck('ultimo_credito', 'canal_id');

        return $canais->mapWithKeys(function (CanalIntegracao $canal) use ($previsoes, $ultimos, $hoje): array {
            $doCanal = $previsoes->get($canal->id, collect());
            $atrasados = $doCanal->filter(fn (PrevisaoPedidoRepasse $previsao): bool => $previsao->dataPrevista !== null && $previsao->dataPrevista->lt($hoje));
            $bruto = self::somar($doCanal, 'valorVenda');
            $conta = $canal->formaPagamento?->contaFinanceira;
            $saldo = $conta === null ? null : round((float) $conta->saldo_atual, 2);
            $ultimo = $ultimos[$canal->id] ?? null;

            return [$canal->id => new LinhaAReceberCanal(
                canalId: $canal->id,
                canal: $canal->nome,
                pedidos: $doCanal->count(),
                bruto: $bruto,
                liquidoPrevisto: self::somar($doCanal, 'liquido'),
                pedidosAtrasados: $atrasados->count(),
                brutoAtrasado: self::somar($atrasados, 'valorVenda'),
                diasAtrasoMaximo: (int) $atrasados->map(fn (PrevisaoPedidoRepasse $previsao): int => (int) $previsao->dataPrevista->diffInDays($hoje))->max(),
                ultimoRepasse: $ultimo === null ? null : CarbonImmutable::parse($ultimo),
                saldo: $saldo,
                diferenca: $saldo === null ? null : round($saldo - $bruto, 2),
                temPrazo: $canal->repasse_prazo_dias !== null || $canal->repasse_dia_semana !== null,
            )];
        });
    }

    /**
     * Pedidos atrasados há mais de `$dias` dias além da data prevista, por
     * canal (aviso de atraso, D61): quantidade e bruto. Canais sem atraso
     * ficam de fora.
     *
     * @return Collection<int, array{canal: CanalIntegracao, pedidos: int, bruto: float, dias_atraso_maximo: int}>
     */
    public function atrasadosAlemDe(int $dias, ?CarbonInterface $hoje = null): Collection
    {
        $hoje = CarbonImmutable::parse(($hoje ?? today())->toDateString());
        $limite = $hoje->subDays($dias);
        $canais = CanalIntegracao::query()
            ->deProducao()
            ->where(fn (Builder $query): Builder => $query->whereNotNull('repasse_prazo_dias')->orWhereNotNull('repasse_dia_semana'))
            ->orderBy('nome')
            ->get();

        if ($canais->isEmpty()) {
            return collect();
        }

        return $this->previsoesPorCanal($canais)
            ->map(fn (Collection $previsoes, int $canalId): array => [
                'canal' => $canais->find($canalId),
                'atrasados' => $previsoes->filter(fn (PrevisaoPedidoRepasse $previsao): bool => $previsao->dataPrevista !== null && $previsao->dataPrevista->lt($limite)),
            ])
            ->filter(fn (array $linha): bool => $linha['atrasados']->isNotEmpty())
            ->map(fn (array $linha): array => [
                'canal' => $linha['canal'],
                'pedidos' => $linha['atrasados']->count(),
                'bruto' => self::somar($linha['atrasados'], 'valorVenda'),
                'dias_atraso_maximo' => (int) $linha['atrasados']->map(fn (PrevisaoPedidoRepasse $previsao): int => (int) $previsao->dataPrevista->diffInDays($hoje))->max(),
            ]);
    }

    /**
     * Previsão dos pedidos pendentes dos canais, agrupada por canal. Uma
     * consulta dos pedidos; a previsão carrega canal, pedido e venda juntos.
     *
     * @param  EloquentCollection<int, CanalIntegracao>  $canais
     * @return Collection<int, Collection<int, PrevisaoPedidoRepasse>>
     */
    private function previsoesPorCanal(EloquentCollection $canais): Collection
    {
        $pendentes = PedidoExterno::query()
            ->whereIn('canal_id', $canais->modelKeys())
            ->reais()
            ->whereNotNull('pedido_id')
            ->whereIn('status_externo', PrevisaoRepasse::STATUS_QUE_ENTRAM)
            ->semRepasse()
            ->get();

        $canalDoPedido = $pendentes->pluck('canal_id', 'id');

        return collect($this->previsao->preverVarios($pendentes)->previsoes)
            ->groupBy(fn (PrevisaoPedidoRepasse $previsao): int => (int) $canalDoPedido[$previsao->pedidoExternoId]);
    }

    /** @param  Collection<int, PrevisaoPedidoRepasse>  $previsoes */
    private static function somar(Collection $previsoes, string $campo): float
    {
        return $previsoes->sum(fn (PrevisaoPedidoRepasse $previsao): int => (int) round($previsao->{$campo} * 100)) / 100;
    }
}

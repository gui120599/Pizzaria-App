<?php

namespace App\Services\Integracao\Repasses;

use App\Enums\ModoRepasseApp;
use App\Enums\SituacaoItemRepasse;
use App\Enums\StatusRepasseApp;
use App\Enums\TratamentoItemRepasse;
use App\Exceptions\RepasseAppException;
use App\Models\CanalIntegracao;
use App\Models\ContaFinanceira;
use App\Models\IntegracaoRepasse;
use App\Models\IntegracaoRepasseItem;
use App\Models\PedidoExterno;
use App\Services\Integracao\Pedidos\StatusExternoPedido;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Montagem e conferência do rascunho de repasse de app (Fase 5A, D58 e D59).
 * Só mexe em repasse em rascunho (com lock no repasse): confirmado ou
 * estornado é recusado com RepasseAppException.
 *
 * **Pré-carga (`montar`):** os pedidos reais do canal que entram em repasse
 * (PrevisaoRepasse::entraNoRepasse: retirado ou concluído, com pedido no
 * ERP), com `created_at` no período e ainda sem `repasse_id`. Uma linha por
 * pedido, `conferido`, com o valor da venda (retrato) e a previsão. Montar de
 * novo o rascunho dado recomeça a conferência: apaga as linhas e os valores
 * informados. Um segundo rascunho do mesmo canal e período é recusado.
 * Pedido em outro rascunho também é pré-carregado: quem chega primeiro na
 * confirmação leva, e o outro é bloqueado (ConfirmacaoRepasse).
 *
 * **Valores do repasse:** `valor_bruto_informado` é o bruto do app;
 * `valor_ajustes` a soma das diferenças aceitas como ajuste mais os
 * arredondamentos automáticos (positivo = a favor da loja); `valor_bruto` o
 * bruto conferido = informado − ajustes, que é sempre a soma das vendas do
 * ERP das linhas que marcam pedido. Com isso a soma da D60 (bruto − comissão
 * − taxas ± ajustes = líquido) fecha sempre que o extrato do app fecha, e a
 * conta "A receber" não acumula centavos.
 *
 * **Modo por totais (`informarTotais`):** os totais digitados do extrato. O
 * bruto é comparado com a soma das vendas das linhas no repasse; qualquer
 * diferença vira a linha de diferença de total (sem pedido, `id_externo` =
 * IntegracaoRepasseItem::ID_DIFERENCA_TOTAL, `valor_bruto` = digitado,
 * `valor_venda` = soma das vendas): até R$ 0,01, `conferido` (arredondamento
 * automático); acima, `divergente`, tratada como qualquer divergência. Tirar um pedido do repasse refaz a comparação; se a diferença
 * mudar, a linha de total volta a ficar sem tratamento.
 *
 * **Modo por planilha (`importarPlanilha`):** cada linha da planilha
 * (LeitorPlanilhaRepasse) é casada pelo `id_externo` do canal e classificada
 * (D59):
 * - `conferido`: bruto = venda (diferença até R$ 0,01, que vira ajuste de
 *   arredondamento automático);
 * - `divergente`: bruto ≠ venda; ou pedido ainda em andamento no ERP (sem
 *   `valor_venda`: o ERP não tem a receber por ele);
 * - `nao_encontrado`: não existe pedido real do canal com esse id;
 * - `cancelado_cobrado`: o pedido existe e está cancelado ou recusado;
 * - `ja_repassado` (antes de tudo): o pedido ou o id do app já entrou em
 *   outro repasse confirmado (RepassesAnteriores), com o repasse em
 *   `repasse_anterior_id`. Vale também para os pedidos pré-carregados.
 * Os pedidos pré-carregados que não vieram na planilha saem do rascunho e
 * ficam pendentes. Os totais do repasse são a soma das linhas no repasse;
 * as outras taxas são bruto − comissão − líquido.
 *
 * **Tratamento (`tratar`, D59):** `ajuste` aceita a diferença (bruto
 * informado − venda, ou o bruto inteiro quando não há venda) e a situação
 * vira `ajustado`; `remover` tira a linha (tratamento `removido`, a situação
 * fica para registro) e os totais diminuem do que ela informava. Qualquer
 * linha pode ser removida, menos a de divergência de total. Linha
 * `ja_repassado` só é aceita como ajuste com justificativa (gravada na
 * linha). Comissão diferente da prevista é só aviso.
 */
class MontadorRepasse
{
    /**
     * Diferença entre o bruto do app e a venda do ERP que não é divergência:
     * vira ajuste de arredondamento automático (IntegracaoRepasseItem::ajusteEmCentavos).
     */
    public const TOLERANCIA_CENTAVOS = IntegracaoRepasseItem::ARREDONDAMENTO_MAXIMO_CENTAVOS;

    /** O líquido do app difere do previsto (aviso) acima deste valor e deste percentual. */
    private const AVISO_LIQUIDO_CENTAVOS = 50;

    private const AVISO_LIQUIDO_PERCENTUAL = 2;

    /** Quantos pedidos com o líquido diferente do previsto listar nos avisos. */
    private const AVISOS_LIQUIDO_POR_CONFERENCIA = 10;

    /** Tamanho mínimo da justificativa para aceitar de novo uma linha já repassada. */
    public const JUSTIFICATIVA_MINIMA = 5;

    public function __construct(
        private readonly PrevisaoRepasse $previsao,
        private readonly LeitorPlanilhaRepasse $leitor,
    ) {}

    /**
     * Cria o rascunho do canal no período (ou recomeça o rascunho dado, no
     * "Refazer conferência") com os pedidos pré-carregados. Sem `$repasse`,
     * recusa quando já existe um rascunho do mesmo canal e período. A conta
     * de destino nasce com a sugestão do canal.
     *
     * @throws RepasseAppException
     */
    public function montar(CanalIntegracao $canal, CarbonInterface|string $inicio, CarbonInterface|string $fim, ?IntegracaoRepasse $repasse = null): IntegracaoRepasse
    {
        $inicio = CarbonImmutable::parse($inicio)->startOfDay();
        $fim = CarbonImmutable::parse($fim)->startOfDay();

        if ($fim->lt($inicio)) {
            throw new RepasseAppException('O fim do período do repasse não pode ser antes do início.');
        }

        return DB::transaction(function () use ($canal, $inicio, $fim, $repasse): IntegracaoRepasse {
            $repasse = $this->rascunhoParaMontar($canal, $inicio, $fim, $repasse);
            $repasse->itens()->delete();

            $repasse->forceFill([
                'periodo_inicio' => $inicio->toDateString(),
                'periodo_fim' => $fim->toDateString(),
                'modo' => ModoRepasseApp::TOTAIS,
                'valor_bruto' => 0,
                'valor_bruto_informado' => null,
                'valor_comissao' => 0,
                'valor_taxas' => 0,
                'valor_ajustes' => 0,
                'valor_liquido' => 0,
            ])->save();

            $pedidos = $this->pedidosDoPeriodo($canal, $inicio, $fim);
            $previsoes = $this->previsao->preverVarios($pedidos)->previsoes;
            $anteriores = RepassesAnteriores::buscar(
                $canal->id,
                $repasse->id,
                $pedidos->pluck('id')->all(),
                $pedidos->map(static fn (PedidoExterno $pedidoExterno): string => (string) $pedidoExterno->id_externo)->all(),
            );

            foreach ($pedidos as $pedidoExterno) {
                $anterior = $anteriores->de($pedidoExterno->id, (string) $pedidoExterno->id_externo);
                $situacao = $anterior === null ? SituacaoItemRepasse::CONFERIDO : SituacaoItemRepasse::JA_REPASSADO;

                $this->criarItem($repasse, (string) $pedidoExterno->id_externo, $pedidoExterno, null, $situacao, $previsoes[$pedidoExterno->id], $anterior);
            }

            return $repasse->fresh('itens');
        });
    }

    /**
     * Modo por totais: grava os totais do extrato, a data do crédito e a conta
     * de destino, e compara o bruto com as vendas das linhas.
     *
     * @throws RepasseAppException
     */
    public function informarTotais(
        IntegracaoRepasse $repasse,
        float $bruto,
        float $comissao,
        float $taxas,
        float $liquido,
        CarbonInterface|string|null $dataCredito,
        ContaFinanceira|int|null $contaDestino,
    ): ResultadoConferenciaRepasse {
        if (min($bruto, $comissao, $taxas, $liquido) < 0) {
            throw new RepasseAppException('Os valores do extrato não podem ser negativos.');
        }

        return DB::transaction(function () use ($repasse, $bruto, $comissao, $taxas, $liquido, $dataCredito, $contaDestino): ResultadoConferenciaRepasse {
            $repasse = $this->travarRascunho($repasse);

            if ($repasse->modo !== ModoRepasseApp::TOTAIS) {
                throw new RepasseAppException('Este repasse foi conferido por planilha. Para usar os totais, monte o repasse de novo.');
            }

            $repasse->forceFill([
                'valor_bruto_informado' => round($bruto, 2),
                'valor_comissao' => round($comissao, 2),
                'valor_taxas' => round($taxas, 2),
                'valor_liquido' => round($liquido, 2),
            ])->save();

            $this->gravarCredito($repasse, $dataCredito, $contaDestino);
            $this->recalcular($repasse);

            return $this->conferencia($repasse);
        });
    }

    /**
     * Data do crédito e conta de destino, nos dois modos (a planilha não traz
     * esses dados). Obrigatórios só para confirmar.
     *
     * @throws RepasseAppException
     */
    public function informarCredito(IntegracaoRepasse $repasse, CarbonInterface|string|null $dataCredito, ContaFinanceira|int|null $contaDestino): IntegracaoRepasse
    {
        return DB::transaction(function () use ($repasse, $dataCredito, $contaDestino): IntegracaoRepasse {
            $repasse = $this->travarRascunho($repasse);
            $this->gravarCredito($repasse, $dataCredito, $contaDestino);

            return $repasse->fresh('itens');
        });
    }

    /**
     * Modo por planilha: lê o arquivo pelo mapeamento do canal e refaz as
     * linhas do rascunho a partir dele.
     *
     * @param  string|null  $extensao  csv, txt ou xlsx, quando o arquivo não tem a extensão no nome (upload temporário)
     *
     * @throws RepasseAppException planilha ilegível, coluna obrigatória faltando, valor inválido, repasse fora de rascunho
     */
    public function importarPlanilha(IntegracaoRepasse $repasse, string $caminhoArquivo, ?string $extensao = null): ResultadoConferenciaRepasse
    {
        $linhas = $this->leitor->ler($caminhoArquivo, $repasse->canal->repasseColunas(), $extensao);

        return DB::transaction(function () use ($repasse, $linhas): ResultadoConferenciaRepasse {
            $repasse = $this->travarRascunho($repasse);
            $preCarregados = $repasse->itens()->whereNotNull('pedido_externo_id')->whereNotNull('valor_venda')->pluck('pedido_externo_id');
            $repasse->itens()->delete();

            $pedidos = PedidoExterno::query()
                ->where('canal_id', $repasse->canal_id)
                ->whereIn('id_externo', array_map(static fn (array $linha): string => $linha['id_externo'], array_values($linhas)))
                ->with('repasse')
                ->get()
                ->keyBy(static fn (PedidoExterno $pedidoExterno): string => (string) $pedidoExterno->id_externo);

            $previsoes = $this->previsao->preverVarios(
                $pedidos->filter(fn (PedidoExterno $pedidoExterno): bool => $this->aReceber($pedidoExterno, $repasse))->values(),
            )->previsoes;
            $anteriores = RepassesAnteriores::buscar(
                $repasse->canal_id,
                $repasse->id,
                $pedidos->pluck('id')->all(),
                array_map(static fn (array $linha): string => (string) $linha['id_externo'], array_values($linhas)),
            );

            foreach ($linhas as $linha) {
                $idExterno = (string) $linha['id_externo'];
                $pedidoExterno = $pedidos->get($idExterno);
                $previsao = $pedidoExterno === null ? null : ($previsoes[$pedidoExterno->id] ?? null);
                $anterior = $anteriores->de($pedidoExterno?->id, $idExterno);

                $this->criarItem($repasse, $idExterno, $pedidoExterno, $linha, $this->classificar($pedidoExterno, $linha['bruto'], $previsao, $anterior), $previsao, $anterior);
            }

            $repasse->forceFill(['modo' => ModoRepasseApp::PLANILHA])->save();
            $this->recalcular($repasse);

            $marcados = $repasse->itens()->whereNotNull('valor_venda')->pluck('pedido_externo_id');
            $pendentes = $preCarregados->diff($marcados)->count();

            return $this->conferencia($repasse, $pendentes);
        });
    }

    /**
     * Trata uma linha (D59): `ajuste` aceita a diferença; `remover` tira a
     * linha do repasse. A linha já repassada só vira ajuste com justificativa.
     *
     * @param  TratamentoItemRepasse|string  $acao  ajuste, remover (ou removido)
     * @param  string|null  $justificativa  obrigatória para aceitar como ajuste uma linha `ja_repassado`
     *
     * @throws RepasseAppException
     */
    public function tratar(IntegracaoRepasseItem $item, TratamentoItemRepasse|string $acao, ?string $justificativa = null): ResultadoConferenciaRepasse
    {
        $tratamento = TratamentoItemRepasse::daAcao($acao)
            ?? throw new RepasseAppException('Tratamento inválido: use "ajuste" ou "remover".');
        $justificativa = trim((string) $justificativa);

        return DB::transaction(function () use ($item, $tratamento, $justificativa): ResultadoConferenciaRepasse {
            $repasse = $this->travarRascunho($item->repasse()->firstOrFail());
            $item = $repasse->itens()->whereKey($item->id)->firstOrFail();

            if ($item->tratamento !== null) {
                throw new RepasseAppException("A linha {$item->id_externo} já foi tratada ({$item->tratamento->label()}): desfaça o tratamento antes.");
            }

            if ($tratamento === TratamentoItemRepasse::AJUSTE) {
                if (! $item->divergenteSemTratamento()) {
                    throw new RepasseAppException("A linha {$item->id_externo} não tem divergência para aceitar como ajuste.");
                }

                $jaRepassado = $item->situacao === SituacaoItemRepasse::JA_REPASSADO;

                if ($jaRepassado && mb_strlen($justificativa) < self::JUSTIFICATIVA_MINIMA) {
                    throw new RepasseAppException("A linha {$item->id_externo} já entrou no repasse #{$item->repasse_anterior_id}: para aceitar de novo como ajuste, escreva a justificativa (por exemplo, \"o app pagou de novo\"). O caminho normal é tirar a linha do repasse.");
                }

                $item->forceFill([
                    'situacao' => SituacaoItemRepasse::AJUSTADO,
                    'tratamento' => TratamentoItemRepasse::AJUSTE,
                    'justificativa' => $jaRepassado ? Str::limit($justificativa, 500, '') : null,
                ])->save();
            } else {
                if ($item->ehDiferencaDeTotal()) {
                    throw new RepasseAppException('A diferença de total não sai do repasse: aceite como ajuste, corrija os totais ou tire do repasse os pedidos que o app não pagou.');
                }

                $item->forceFill(['tratamento' => TratamentoItemRepasse::REMOVIDO])->save();
            }

            $this->recalcular($repasse);

            return $this->conferencia($repasse);
        });
    }

    /**
     * Desfaz o tratamento da linha: a linha removida volta ao repasse e a
     * ajustada volta a ser divergência.
     *
     * @throws RepasseAppException
     */
    public function desfazerTratamento(IntegracaoRepasseItem $item): ResultadoConferenciaRepasse
    {
        return DB::transaction(function () use ($item): ResultadoConferenciaRepasse {
            $repasse = $this->travarRascunho($item->repasse()->firstOrFail());
            $item = $repasse->itens()->with('pedidoExterno')->whereKey($item->id)->firstOrFail();

            if ($item->tratamento === TratamentoItemRepasse::AJUSTE) {
                $item->situacao = match (true) {
                    $item->ehDiferencaDeTotal() => SituacaoItemRepasse::DIVERGENTE,
                    $item->repasse_anterior_id !== null => SituacaoItemRepasse::JA_REPASSADO,
                    $item->pedidoExterno === null, $item->pedidoExterno->ehTeste(), $item->pedidoExterno->pedido_id === null => SituacaoItemRepasse::NAO_ENCONTRADO,
                    self::cancelado($item->pedidoExterno) => SituacaoItemRepasse::CANCELADO_COBRADO,
                    default => SituacaoItemRepasse::DIVERGENTE,
                };
            }

            $item->tratamento = null;
            $item->justificativa = null;
            $item->save();

            $this->recalcular($repasse);

            return $this->conferencia($repasse);
        });
    }

    /** Situação atual do rascunho: divergências sem tratamento e avisos. */
    public function conferencia(IntegracaoRepasse $repasse, int $pendentes = 0): ResultadoConferenciaRepasse
    {
        $repasse = $repasse->fresh('itens');
        $avisos = $this->avisos($repasse);

        if ($pendentes > 0) {
            $avisos[] = $pendentes === 1
                ? '1 pedido do período não veio na planilha e continua pendente para o próximo repasse.'
                : "{$pendentes} pedidos do período não vieram na planilha e continuam pendentes para o próximo repasse.";
        }

        return new ResultadoConferenciaRepasse(
            repasse: $repasse,
            divergencias: $repasse->itens->filter->divergenteSemTratamento()->count(),
            avisos: $avisos,
            pendentes: $pendentes,
        );
    }

    /**
     * Avisos que não bloqueiam a confirmação, comparados só nas linhas que
     * marcam pedido: a comissão e as taxas informadas diferentes das previstas
     * pelas condições do canal (D59) e, no modo por planilha, o líquido do app
     * diferente do previsto (mais de R$ 0,50 e de 2%) em cada pedido.
     *
     * @return list<string>
     */
    public function avisos(IntegracaoRepasse $repasse): array
    {
        if ($repasse->valor_bruto_informado === null) {
            return [];
        }

        $comPedido = $repasse->itens->filter->marcaPedido();

        if ($comPedido->isEmpty()) {
            return [];
        }

        return array_values(array_filter([$this->avisoDaComissao($repasse, $comPedido), ...$this->avisosDoLiquido($repasse, $comPedido)]));
    }

    /**
     * Comissão e taxas informadas × as previstas (comissão + taxa fixa por
     * pedido, o mesmo número da prévia do novo repasse). Na planilha, a
     * comissão e as taxas de cada linha são bruto − líquido.
     *
     * @param  Collection<int, IntegracaoRepasseItem>  $comPedido
     */
    private function avisoDaComissao(IntegracaoRepasse $repasse, Collection $comPedido): ?string
    {
        $prevista = $comPedido->sum(static fn (IntegracaoRepasseItem $item): int => self::centavos($item->comissao_prevista) + self::centavos($item->taxa_prevista));
        $informada = $repasse->modo === ModoRepasseApp::PLANILHA
            ? $comPedido->sum(static fn (IntegracaoRepasseItem $item): int => self::centavos($item->valor_bruto) - self::centavos($item->valor_liquido))
            : self::centavos($repasse->valor_comissao) + self::centavos($repasse->valor_taxas);

        if (abs($informada - $prevista) <= self::TOLERANCIA_CENTAVOS) {
            return null;
        }

        return sprintf(
            'A comissão e as taxas informadas (R$ %s) são diferentes das previstas pelas condições do canal (comissão e taxas previstas: R$ %s), diferença de R$ %s. Confira o percentual e a taxa fixa do canal ou o extrato do app.',
            self::moeda($informada),
            self::moeda($prevista),
            self::moeda($informada - $prevista),
        );
    }

    /**
     * @param  Collection<int, IntegracaoRepasseItem>  $comPedido
     * @return list<string>
     */
    private function avisosDoLiquido(IntegracaoRepasse $repasse, Collection $comPedido): array
    {
        if ($repasse->modo !== ModoRepasseApp::PLANILHA) {
            return [];
        }

        $diferentes = $comPedido->filter(static function (IntegracaoRepasseItem $item): bool {
            if ($item->valor_liquido === null || $item->liquido_previsto === null) {
                return false;
            }

            $previsto = self::centavos($item->liquido_previsto);
            $diferenca = abs(self::centavos($item->valor_liquido) - $previsto);

            return $diferenca > self::AVISO_LIQUIDO_CENTAVOS && $diferenca * 100 > abs($previsto) * self::AVISO_LIQUIDO_PERCENTUAL;
        })->values();

        $avisos = $diferentes->take(self::AVISOS_LIQUIDO_POR_CONFERENCIA)->map(static fn (IntegracaoRepasseItem $item): string => sprintf(
            'Pedido %s: o líquido do app (R$ %s) é diferente do previsto (R$ %s), diferença de R$ %s.',
            $item->id_externo,
            self::moeda(self::centavos($item->valor_liquido)),
            self::moeda(self::centavos($item->liquido_previsto)),
            self::moeda(self::centavos($item->valor_liquido) - self::centavos($item->liquido_previsto)),
        ))->all();
        $resto = $diferentes->count() - self::AVISOS_LIQUIDO_POR_CONFERENCIA;

        if ($resto > 0) {
            $avisos[] = $resto === 1
                ? 'E mais 1 pedido com o líquido diferente do previsto.'
                : "E mais {$resto} pedidos com o líquido diferente do previsto.";
        }

        return $avisos;
    }

    /**
     * Refaz os totais do repasse a partir das linhas (e, no modo por totais,
     * a linha de divergência de total). Roda dentro da transação do chamador.
     */
    private function recalcular(IntegracaoRepasse $repasse): void
    {
        $itens = $repasse->itens()->get();

        if ($repasse->modo === ModoRepasseApp::PLANILHA) {
            $noRepasse = $itens->filter->estaNoRepasse();
            $informado = $noRepasse->sum(static fn (IntegracaoRepasseItem $item): int => self::centavos($item->valor_bruto));
            $comissao = $noRepasse->sum(static fn (IntegracaoRepasseItem $item): int => self::centavos($item->valor_comissao));
            $liquido = $noRepasse->sum(static fn (IntegracaoRepasseItem $item): int => self::centavos($item->valor_liquido));
            $ajustes = $noRepasse->sum(static fn (IntegracaoRepasseItem $item): int => $item->ajusteEmCentavos());

            $repasse->forceFill([
                'valor_bruto_informado' => $informado / 100,
                'valor_bruto' => ($informado - $ajustes) / 100,
                'valor_comissao' => $comissao / 100,
                'valor_taxas' => ($informado - $comissao - $liquido) / 100,
                'valor_ajustes' => $ajustes / 100,
                'valor_liquido' => $liquido / 100,
            ])->save();

            return;
        }

        $linhaTotal = $itens->first->ehDiferencaDeTotal();

        if ($repasse->valor_bruto_informado === null) {
            $linhaTotal?->delete();
            $repasse->forceFill(['valor_bruto' => 0, 'valor_ajustes' => 0])->save();

            return;
        }

        $informado = self::centavos($repasse->valor_bruto_informado);
        $vendas = $itens
            ->reject->ehDiferencaDeTotal()
            ->filter(static fn (IntegracaoRepasseItem $item): bool => $item->estaNoRepasse() && $item->valor_venda !== null)
            ->sum(static fn (IntegracaoRepasseItem $item): int => self::centavos($item->valor_venda));
        $situacao = abs($informado - $vendas) <= self::TOLERANCIA_CENTAVOS ? SituacaoItemRepasse::CONFERIDO : SituacaoItemRepasse::DIVERGENTE;
        $mesmaLinha = $linhaTotal !== null
            && self::centavos($linhaTotal->valor_bruto) === $informado
            && self::centavos($linhaTotal->valor_venda) === $vendas
            && ($linhaTotal->situacao === SituacaoItemRepasse::CONFERIDO) === ($situacao === SituacaoItemRepasse::CONFERIDO);

        if ($informado === $vendas) {
            $linhaTotal?->delete();
            $linhaTotal = null;
        } elseif (! $mesmaLinha) {
            $linhaTotal?->delete();
            $linhaTotal = IntegracaoRepasseItem::create([
                'repasse_id' => $repasse->id,
                'pedido_externo_id' => null,
                'id_externo' => IntegracaoRepasseItem::ID_DIFERENCA_TOTAL,
                'valor_bruto' => $informado / 100,
                'valor_comissao' => $repasse->valor_comissao,
                'valor_liquido' => $repasse->valor_liquido,
                'valor_venda' => $vendas / 100,
                'situacao' => $situacao,
            ]);
        }

        $ajustes = $linhaTotal?->ajusteEmCentavos() ?? 0;

        $repasse->forceFill([
            'valor_bruto' => ($informado - $ajustes) / 100,
            'valor_ajustes' => $ajustes / 100,
        ])->save();
    }

    /**
     * @param  array{bruto: int, comissao: int, liquido: int}|null  $linha  valores informados pelo app, em centavos (null na pré-carga)
     */
    private function criarItem(
        IntegracaoRepasse $repasse,
        string $idExterno,
        ?PedidoExterno $pedidoExterno,
        ?array $linha,
        SituacaoItemRepasse $situacao,
        ?PrevisaoPedidoRepasse $previsao,
        ?int $repasseAnteriorId = null,
    ): IntegracaoRepasseItem {
        return IntegracaoRepasseItem::create([
            'repasse_id' => $repasse->id,
            'pedido_externo_id' => $pedidoExterno?->id,
            'repasse_anterior_id' => $repasseAnteriorId,
            'id_externo' => $idExterno,
            'valor_bruto' => $linha === null ? null : $linha['bruto'] / 100,
            'valor_comissao' => $linha === null ? null : $linha['comissao'] / 100,
            'valor_liquido' => $linha === null ? null : $linha['liquido'] / 100,
            'valor_venda' => $previsao?->valorVenda,
            'comissao_prevista' => $previsao?->comissao,
            'taxa_prevista' => $previsao?->taxaFixa,
            'liquido_previsto' => $previsao?->liquido,
            'situacao' => $situacao,
        ]);
    }

    /**
     * Situação da linha da planilha (D59); `$previsao` só existe para pedido
     * que o ERP tem a receber e `$repasseAnterior` para o pedido (ou id do
     * app) que já entrou em outro repasse confirmado.
     */
    private function classificar(?PedidoExterno $pedidoExterno, int $brutoCentavos, ?PrevisaoPedidoRepasse $previsao, ?int $repasseAnterior): SituacaoItemRepasse
    {
        if ($repasseAnterior !== null) {
            return SituacaoItemRepasse::JA_REPASSADO;
        }

        if ($pedidoExterno === null || $pedidoExterno->ehTeste() || $pedidoExterno->pedido_id === null) {
            return SituacaoItemRepasse::NAO_ENCONTRADO;
        }

        if (self::cancelado($pedidoExterno)) {
            return SituacaoItemRepasse::CANCELADO_COBRADO;
        }

        if ($previsao === null) {
            return SituacaoItemRepasse::DIVERGENTE;
        }

        return abs($brutoCentavos - self::centavos($previsao->valorVenda)) <= self::TOLERANCIA_CENTAVOS
            ? SituacaoItemRepasse::CONFERIDO
            : SituacaoItemRepasse::DIVERGENTE;
    }

    /** O ERP tem a receber pelo pedido: entra em repasse e não foi repassado em outro repasse. */
    private function aReceber(PedidoExterno $pedidoExterno, IntegracaoRepasse $repasse): bool
    {
        return PrevisaoRepasse::entraNoRepasse($pedidoExterno)
            && ($pedidoExterno->repasse_id === null || $pedidoExterno->repasse_id === $repasse->id);
    }

    private static function cancelado(PedidoExterno $pedidoExterno): bool
    {
        return in_array($pedidoExterno->status_externo, [StatusExternoPedido::CANCELADO, StatusExternoPedido::RECUSADO], true);
    }

    /**
     * Prévia da pré-carga, sem gravar nada: os pedidos que `montar()`
     * carregaria no período, com a previsão somada (tela do novo repasse).
     */
    public function previa(CanalIntegracao $canal, CarbonInterface|string $inicio, CarbonInterface|string $fim): TotaisPrevisaoRepasse
    {
        return $this->previsao->preverVarios($this->pedidosDoPeriodo($canal, CarbonImmutable::parse($inicio), CarbonImmutable::parse($fim)));
    }

    /**
     * Pedidos reais do canal que entram em repasse, recebidos no período e
     * ainda sem repasse.
     *
     * @return Collection<int, PedidoExterno>
     */
    public function pedidosDoPeriodo(CanalIntegracao $canal, CarbonInterface $inicio, CarbonInterface $fim): Collection
    {
        $inicio = CarbonImmutable::parse($inicio);
        $fim = CarbonImmutable::parse($fim);

        return PedidoExterno::query()
            ->where('canal_id', $canal->id)
            ->reais()
            ->whereNotNull('pedido_id')
            ->whereIn('status_externo', PrevisaoRepasse::STATUS_QUE_ENTRAM)
            ->semRepasse()
            ->whereBetween('created_at', [$inicio->startOfDay(), $fim->endOfDay()])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * O rascunho que já existe para o canal e o período exatos, se houver
     * (o novo repasse não cria outro: abre-se o existente).
     */
    public function rascunhoDoPeriodo(CanalIntegracao $canal, CarbonInterface|string $inicio, CarbonInterface|string $fim, bool $travar = false): ?IntegracaoRepasse
    {
        return IntegracaoRepasse::query()
            ->where('canal_id', $canal->id)
            ->where('status', StatusRepasseApp::RASCUNHO)
            ->whereDate('periodo_inicio', CarbonImmutable::parse($inicio)->toDateString())
            ->whereDate('periodo_fim', CarbonImmutable::parse($fim)->toDateString())
            ->when($travar, fn ($query) => $query->lockForUpdate())
            ->orderBy('id')
            ->first();
    }

    /** @throws RepasseAppException */
    private function rascunhoParaMontar(CanalIntegracao $canal, CarbonImmutable $inicio, CarbonImmutable $fim, ?IntegracaoRepasse $repasse): IntegracaoRepasse
    {
        if ($repasse !== null) {
            $repasse = $this->travarRascunho($repasse);

            if ($repasse->canal_id !== $canal->id) {
                throw new RepasseAppException('O repasse é de outro canal.');
            }

            return $repasse;
        }

        $existente = $this->rascunhoDoPeriodo($canal, $inicio, $fim, travar: true);

        if ($existente !== null) {
            throw RepasseAppException::rascunhoJaExiste($existente->id);
        }

        return IntegracaoRepasse::create([
            'canal_id' => $canal->id,
            'periodo_inicio' => $inicio->toDateString(),
            'periodo_fim' => $fim->toDateString(),
            'conta_destino_id' => $canal->conta_destino_repasse_id,
        ]);
    }

    /**
     * Relê o repasse com lock e confere que ainda é rascunho.
     *
     * @throws RepasseAppException
     */
    private function travarRascunho(IntegracaoRepasse $repasse): IntegracaoRepasse
    {
        $repasse = IntegracaoRepasse::query()->lockForUpdate()->findOrFail($repasse->id);

        if (! $repasse->ehRascunho()) {
            throw RepasseAppException::naoEhRascunho(mb_strtolower($repasse->status->label()));
        }

        return $repasse;
    }

    private function gravarCredito(IntegracaoRepasse $repasse, CarbonInterface|string|null $dataCredito, ContaFinanceira|int|null $contaDestino): void
    {
        $repasse->forceFill([
            'data_credito' => $dataCredito === null ? null : CarbonImmutable::parse($dataCredito)->toDateString(),
            'conta_destino_id' => $contaDestino instanceof ContaFinanceira ? $contaDestino->id : $contaDestino,
        ])->save();
    }

    private static function centavos(mixed $valor): int
    {
        return (int) round((float) $valor * 100);
    }

    private static function moeda(int $centavos): string
    {
        return number_format($centavos / 100, 2, ',', '.');
    }
}

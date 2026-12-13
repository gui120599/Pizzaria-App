<?php

namespace App\Services\Integracao\Repasses;

use App\Enums\Financeiro\TipoMovimentacao;
use App\Enums\FormaPagamento;
use App\Enums\SituacaoItemRepasse;
use App\Enums\StatusLancamento;
use App\Enums\StatusRepasseApp;
use App\Enums\TipoLancamento;
use App\Exceptions\FinanceiroException;
use App\Exceptions\RepasseAppException;
use App\Models\CanalIntegracao;
use App\Models\IntegracaoRepasse;
use App\Models\IntegracaoRepasseItem;
use App\Models\Lancamento;
use App\Models\LancamentoPagamento;
use App\Models\MovimentacaoFinanceira;
use App\Models\PedidoExterno;
use App\Models\PlanoDespesa;
use App\Models\PlanoReceita;
use App\Models\SessaoCaixa;
use App\Models\User;
use App\Services\Financeiro\ContabilizacaoFechamentoService;
use App\Services\Financeiro\MovimentacaoService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Confirmação e estorno do repasse de app (Fase 5A, D60), nos moldes da
 * LiquidacaoRecebiveisService: tudo fora da sessão de caixa, na data do
 * crédito, a partir da conta "A receber – <app>" (a conta financeira da forma
 * do canal, onde o fechamento lançou a receita das vendas, D25).
 *
 * **Confirmar** (transação, lock no repasse e nos pedidos):
 * 1. ajuste a favor (soma das diferenças positivas aceitas): título a receber
 *    já pago, entrando na conta "A receber";
 * 2. comissão + taxas: um título a pagar já pago no plano de comissão do
 *    canal, saindo da conta "A receber";
 * 3. ajuste contra (soma das diferenças negativas): título a pagar já pago,
 *    saindo da conta "A receber";
 * 4. líquido: MovimentacaoService::transferir da "A receber" para a conta de
 *    destino, sem tocar sessão e sem conferir saldo (as travas abaixo já
 *    garantem que as vendas estão na conta);
 * 5. `repasse_id` nos pedidos das linhas com venda; status `confirmado`.
 * Os títulos ficam ligados ao repasse por `lancamentos.integracao_repasse_id`
 * e a transferência por `integracao_repasses.transferencia_uuid`.
 *
 * **Planos dos ajustes:** `configuracoes['repasse_plano_receita_ajuste_id']`
 * e `['repasse_plano_despesa_ajuste_id']` do canal, quando houver; senão o
 * ajuste a favor usa o plano de receita da forma do canal (a mesma receita
 * das vendas) e o ajuste contra usa o plano de despesa da comissão.
 *
 * **Bloqueios** (pendencias()): nenhum pedido do ERP no repasse; divergência
 * sem tratamento (a linha já repassada em outro repasse confirmado tem
 * mensagem própria); pedido ou id do app já levado por outro repasse
 * confirmado depois da conferência (RepassesAnteriores); sem data do
 * crédito ou conta de destino; forma do canal sem conta financeira; plano
 * faltando para comissão, taxas ou ajustes; bruto conferido diferente, em
 * centavos, da soma das vendas das linhas que marcam pedido (e bruto
 * informado ≠ vendas + ajustes); soma que não fecha (bruto − comissão −
 * taxas ± ajustes ≠ líquido, sem tolerância: o saldo "A receber" não pode
 * acumular centavos); líquido não positivo; data do crédito no futuro;
 * pedido já em outro repasse; pedido que deixou de estar retirado ou
 * concluído; venda do pedido alterada depois da conferência; e, pelo risco
 * da §6, pedido sem venda, venda sem sessão ou sessão de caixa ainda não
 * contabilizada (lista quais).
 *
 * **Avisos** (avisos(), não bloqueiam): linha já repassada aceita de novo
 * como ajuste, com a justificativa; ajustes a favor acima de
 * AJUSTE_A_FAVOR_ALERTA_PERCENTUAL da venda dos pedidos.
 *
 * **Estornar:** reverte a transferência (MovimentacaoService::estornar),
 * estorna a baixa dos títulos (Lancamento::estornarPagamento) e os deixa
 * Cancelados, sem apagar nada; solta os pedidos. Repasse estornado não volta:
 * para refazer, monta-se um novo.
 */
class ConfirmacaoRepasse
{
    private const MOTIVO_MINIMO = 5;

    /** Quantos ids de pedido listar numa mensagem antes de resumir. */
    private const IDS_POR_MENSAGEM = 10;

    /** Acima deste percentual da venda dos pedidos, os ajustes a favor viram aviso. */
    public const AJUSTE_A_FAVOR_ALERTA_PERCENTUAL = 5;

    public function __construct(
        private readonly MovimentacaoService $movimentacoes,
        private readonly ContabilizacaoFechamentoService $contabilizacao,
        private readonly PrevisaoRepasse $previsao,
    ) {}

    /**
     * O que impede confirmar o repasse agora (vazio = pode confirmar). A
     * confirmação refaz a conferência com lock.
     *
     * @return list<string>
     */
    public function pendencias(IntegracaoRepasse $repasse): array
    {
        $repasse = $repasse->fresh(['itens', 'canal.formaPagamento.contaFinanceira']);

        if (! $repasse->ehRascunho()) {
            return ['Só repasse em rascunho pode ser confirmado.'];
        }

        $pedidos = PedidoExterno::query()
            ->whereKey($this->idsDosPedidos($repasse))
            ->with('pedido.vendas')
            ->get();

        return $this->bloqueios($repasse, $pedidos);
    }

    /**
     * O que merece atenção antes de confirmar, sem impedir (modal da
     * confirmação): linhas já repassadas aceitas de novo como ajuste e
     * ajustes a favor altos em relação à venda dos pedidos.
     *
     * @return list<string>
     */
    public function avisos(IntegracaoRepasse $repasse): array
    {
        $repasse = $repasse->fresh('itens');
        $avisos = [];

        foreach ($repasse->itens->filter->estaNoRepasse()->filter->jaRepassadoJustificado() as $item) {
            $avisos[] = sprintf(
                'A linha %s já entrou no repasse #%d e foi aceita de novo como ajuste (R$ %s). Justificativa: "%s".',
                $item->id_externo,
                $item->repasse_anterior_id,
                self::moeda($item->ajusteEmCentavos()),
                $item->justificativa,
            );
        }

        [$aFavor] = $this->ajustesSeparados($repasse);
        $vendas = (int) $repasse->itens->filter->marcaPedido()->sum(static fn (IntegracaoRepasseItem $item): int => self::centavos($item->valor_venda));

        if ($aFavor > 0 && $aFavor * 100 > $vendas * self::AJUSTE_A_FAVOR_ALERTA_PERCENTUAL) {
            $avisos[] = sprintf(
                'Os ajustes a favor (R$ %s) passam de %d%% da venda dos pedidos do repasse (R$ %s). Confira se o app não está pagando pedidos que o ERP já recebeu.',
                self::moeda($aFavor),
                self::AJUSTE_A_FAVOR_ALERTA_PERCENTUAL,
                self::moeda($vendas),
            );
        }

        return $avisos;
    }

    /**
     * @throws RepasseAppException repasse fora de rascunho ou com pendências
     * @throws FinanceiroException conta desativada ou data antes do saldo inicial
     */
    public function confirmar(IntegracaoRepasse $repasse, User $usuario): ResultadoConfirmacaoRepasse
    {
        return DB::transaction(function () use ($repasse, $usuario): ResultadoConfirmacaoRepasse {
            $repasse = IntegracaoRepasse::query()->lockForUpdate()->findOrFail($repasse->id);

            if (! $repasse->ehRascunho()) {
                throw RepasseAppException::naoEhRascunho(mb_strtolower($repasse->status->label()));
            }

            $repasse->load(['itens', 'canal.formaPagamento.contaFinanceira', 'contaDestino']);
            $ids = $this->idsDosPedidos($repasse);
            $pedidos = PedidoExterno::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->load('pedido.vendas');

            $bloqueios = $this->bloqueios($repasse, $pedidos);

            if ($bloqueios !== []) {
                throw RepasseAppException::confirmacaoBloqueada($bloqueios);
            }

            $canal = $repasse->canal;
            $contaAReceber = $canal->formaPagamento->contaFinanceira;
            $data = $repasse->data_credito->copy()->startOfDay();
            $periodo = "{$repasse->periodo_inicio->format('d/m')} a {$repasse->periodo_fim->format('d/m/Y')}";
            [$aFavor, $contra] = $this->ajustesSeparados($repasse);
            $comissaoETaxas = self::centavos($repasse->valor_comissao) + self::centavos($repasse->valor_taxas);
            $lancamentos = collect();

            if ($aFavor > 0) {
                $lancamentos->push($this->tituloPago($repasse, TipoLancamento::Receber, $canal->planoReceitaAjusteRepasseId(), "Ajuste de repasse {$canal->nome} — repasse #{$repasse->id} ({$periodo})", $aFavor, $data, $contaAReceber->id));
            }

            if ($comissaoETaxas > 0) {
                $lancamentos->push($this->tituloPago($repasse, TipoLancamento::Pagar, $canal->plano_despesa_comissao_id, "Comissão e taxas {$canal->nome} — repasse #{$repasse->id} ({$periodo})", $comissaoETaxas, $data, $contaAReceber->id));
            }

            if ($contra > 0) {
                $lancamentos->push($this->tituloPago($repasse, TipoLancamento::Pagar, $canal->planoDespesaAjusteRepasseId(), "Ajuste de repasse {$canal->nome} (contra) — repasse #{$repasse->id} ({$periodo})", $contra, $data, $contaAReceber->id));
            }

            $transferencia = $this->movimentacoes->transferir(
                $contaAReceber,
                $repasse->contaDestino,
                (float) $repasse->valor_liquido,
                $data,
                "Repasse {$canal->nome} #{$repasse->id} ({$periodo})",
                $usuario,
                tocarSessao: false,
                validarSaldo: false,
            );

            PedidoExterno::query()->whereKey($ids)->update(['repasse_id' => $repasse->id]);

            $repasse->forceFill([
                'status' => StatusRepasseApp::CONFIRMADO,
                'transferencia_uuid' => $transferencia['saida']->transferencia_uuid,
                'confirmado_por' => $usuario->id,
                'confirmado_em' => now(),
            ])->save();

            return new ResultadoConfirmacaoRepasse(
                repasse: $repasse->fresh(['itens', 'lancamentos', 'pedidosExternos']),
                lancamentos: $lancamentos,
                saldo: $this->saldoAReceber($canal),
            );
        });
    }

    /**
     * @throws RepasseAppException motivo curto, repasse não confirmado ou baixa já conciliada
     * @throws FinanceiroException
     */
    public function estornar(IntegracaoRepasse $repasse, User $usuario, string $motivo): IntegracaoRepasse
    {
        $motivo = trim($motivo);

        if (mb_strlen($motivo) < self::MOTIVO_MINIMO) {
            throw new RepasseAppException('Informe o motivo do estorno (mínimo de 5 caracteres).');
        }

        return DB::transaction(function () use ($repasse, $usuario, $motivo): IntegracaoRepasse {
            $repasse = IntegracaoRepasse::query()->lockForUpdate()->findOrFail($repasse->id);

            if ($repasse->status !== StatusRepasseApp::CONFIRMADO) {
                throw new RepasseAppException('Só repasse confirmado pode ser estornado.');
            }

            $lancamentos = $repasse->lancamentos()->where('status', '!=', StatusLancamento::Cancelado)->lockForUpdate()->get();

            if (LancamentoPagamento::query()->whereIn('lancamento_id', $lancamentos->modelKeys())->whereNotNull('conciliado_em')->exists()) {
                throw new RepasseAppException('Há baixas deste repasse já conciliadas com o extrato. Desmarque a conciliação antes de estornar.');
            }

            $saida = $repasse->transferencia_uuid === null ? null : MovimentacaoFinanceira::query()
                ->where('transferencia_uuid', $repasse->transferencia_uuid)
                ->where('tipo', TipoMovimentacao::Saida)
                ->whereNull('estorno_de_id')
                ->first();

            if ($saida !== null && ! $saida->estorno()->exists()) {
                $this->movimentacoes->estornar($saida, "Estorno do repasse #{$repasse->id}: {$motivo}", $usuario);
            }

            foreach ($lancamentos as $lancamento) {
                $lancamento->estornarPagamento($motivo);
                $lancamento->update(['status' => StatusLancamento::Cancelado]);
            }

            PedidoExterno::query()->where('repasse_id', $repasse->id)->update(['repasse_id' => null]);

            $repasse->forceFill([
                'status' => StatusRepasseApp::ESTORNADO,
                'estornado_por' => $usuario->id,
                'estornado_em' => now(),
                'motivo_estorno' => Str::limit($motivo, 500, ''),
            ])->save();

            return $repasse->fresh(['itens', 'lancamentos']);
        });
    }

    /**
     * Saldo da conta "A receber – <app>" × o bruto dos pedidos do canal que
     * entram em repasse e ainda não foram repassados (D60, D61).
     */
    public function saldoAReceber(CanalIntegracao $canal): SaldoAReceberCanal
    {
        $conta = $canal->formaPagamento()->first()?->contaFinanceira()->first();

        $pendentes = PedidoExterno::query()
            ->where('canal_id', $canal->id)
            ->reais()
            ->whereNotNull('pedido_id')
            ->whereIn('status_externo', PrevisaoRepasse::STATUS_QUE_ENTRAM)
            ->semRepasse()
            ->get();

        $totais = $this->previsao->preverVarios($pendentes);
        $saldo = $conta === null ? null : round((float) $conta->saldo_atual, 2);

        return new SaldoAReceberCanal(
            contaId: $conta?->id,
            saldo: $saldo,
            brutoPendente: $totais->valorVenda,
            pedidosPendentes: $totais->quantidade,
            diferenca: $saldo === null ? null : round($saldo - $totais->valorVenda, 2),
        );
    }

    /**
     * @param  Collection<int, PedidoExterno>  $pedidos  os pedidos das linhas que marcam pedido, com pedido.vendas
     * @return list<string>
     */
    private function bloqueios(IntegracaoRepasse $repasse, Collection $pedidos): array
    {
        $bloqueios = [];
        $canal = $repasse->canal;
        $forma = $canal->formaPagamento;
        $contaAReceber = $forma?->contaFinanceira;

        if ($repasse->itens->filter->marcaPedido()->isEmpty()) {
            $bloqueios[] = 'O repasse não tem nenhum pedido do ERP.';
        }

        $semTratamento = $repasse->itens->filter->divergenteSemTratamento();
        $jaRepassadas = $semTratamento->filter(static fn (IntegracaoRepasseItem $item): bool => $item->situacao === SituacaoItemRepasse::JA_REPASSADO);
        $divergentes = $semTratamento->diff($jaRepassadas);

        if ($divergentes->isNotEmpty()) {
            $bloqueios[] = sprintf(
                'Há %s sem tratamento (%s): aceite como ajuste ou tire do repasse.',
                $divergentes->count() === 1 ? '1 divergência' : "{$divergentes->count()} divergências",
                self::lista($divergentes->pluck('id_externo')),
            );
        }

        if ($jaRepassadas->isNotEmpty()) {
            $bloqueios[] = sprintf(
                'Linhas já repassadas em outro repasse confirmado: %s. Tire-as do repasse; só aceite como ajuste, com a justificativa, se o app pagou de novo.',
                self::lista($jaRepassadas->map(static fn (IntegracaoRepasseItem $item): string => "{$item->id_externo} (repasse #{$item->repasse_anterior_id})")),
            );
        }

        if ($repasse->data_credito === null) {
            $bloqueios[] = 'Informe a data do crédito do repasse.';
        } elseif ($repasse->data_credito->isAfter(today())) {
            $bloqueios[] = "O crédito ainda não caiu (data do crédito {$repasse->data_credito->format('d/m/Y')}): confirme o repasse no dia do crédito ou depois.";
        }

        if ($repasse->conta_destino_id === null) {
            $bloqueios[] = 'Informe a conta de destino do repasse.';
        }

        if ($forma === null) {
            $bloqueios[] = "O canal {$canal->nome} não tem forma de pagamento: crie a forma do canal.";
        } elseif ($contaAReceber === null) {
            $bloqueios[] = "A forma de pagamento {$forma->opcaopag_nome} do canal não tem conta financeira (a conta \"A receber – {$canal->nome}\").";
        } elseif ($repasse->conta_destino_id === $contaAReceber->id) {
            $bloqueios[] = 'A conta de destino não pode ser a própria conta a receber do app.';
        }

        $bruto = self::centavos($repasse->valor_bruto);
        $comissao = self::centavos($repasse->valor_comissao);
        $taxas = self::centavos($repasse->valor_taxas);
        $ajustes = self::centavos($repasse->valor_ajustes);
        $liquido = self::centavos($repasse->valor_liquido);
        [$aFavor, $contra] = $this->ajustesSeparados($repasse);

        if ($comissao + $taxas > 0 && $canal->plano_despesa_comissao_id === null) {
            $bloqueios[] = "Configure o plano de despesa da comissão no canal {$canal->nome}: a comissão e as taxas do app viram despesa.";
        } elseif ($comissao + $taxas > 0 && ! PlanoDespesa::query()->whereKey($canal->plano_despesa_comissao_id)->exists()) {
            $bloqueios[] = "O plano de despesa da comissão do canal {$canal->nome} foi excluído: escolha outro na seção Repasse do canal.";
        }

        if ($contra > 0 && $canal->planoDespesaAjusteRepasseId() === null) {
            $bloqueios[] = "O ajuste contra vira despesa, mas o canal {$canal->nome} não tem plano de despesa da comissão: configure-o no canal.";
        } elseif ($contra > 0 && ! PlanoDespesa::query()->whereKey($canal->planoDespesaAjusteRepasseId())->exists()) {
            $bloqueios[] = "O plano de despesa dos ajustes contra do canal {$canal->nome} foi excluído: escolha outro na seção Repasse do canal.";
        }

        if ($aFavor > 0 && $canal->planoReceitaAjusteRepasseId() === null) {
            $bloqueios[] = 'O ajuste a favor vira receita, mas a forma de pagamento do canal está sem plano de receita: configure o plano de receita da forma.';
        } elseif ($aFavor > 0 && ! PlanoReceita::query()->whereKey($canal->planoReceitaAjusteRepasseId())->exists()) {
            $bloqueios[] = "O plano de receita dos ajustes a favor do canal {$canal->nome} foi excluído: escolha outro na seção Repasse do canal (ou na forma de pagamento do canal).";
        }

        if ($comissao < 0 || $taxas < 0) {
            $bloqueios[] = sprintf('A comissão (R$ %s) e as outras taxas (R$ %s) não podem ser negativas: confira os valores do extrato.', self::moeda($comissao), self::moeda($taxas));
        }

        if ($liquido <= 0) {
            $bloqueios[] = 'O líquido do repasse precisa ser maior que zero.';
        }

        $soma = $bruto - $comissao - $taxas + $ajustes;

        if ($semTratamento->isEmpty()) {
            array_push($bloqueios, ...$this->bloqueiosDoBruto($repasse));
        }

        if ($soma !== $liquido) {
            $bloqueios[] = sprintf(
                'A soma não fecha: bruto R$ %s − comissão R$ %s − taxas R$ %s %s ajustes R$ %s = R$ %s, mas o líquido informado é R$ %s. Corrija os totais do extrato (uma diferença de centavos do app entra nas outras taxas).',
                self::moeda($bruto),
                self::moeda($comissao),
                self::moeda($taxas),
                $ajustes < 0 ? '−' : '+',
                self::moeda(abs($ajustes)),
                self::moeda($soma),
                self::moeda($liquido),
            );
        }

        return array_values(array_unique([...$bloqueios, ...$this->bloqueiosDosPedidos($repasse, $pedidos)]));
    }

    /**
     * Pedidos que não podem ser marcados agora: corrida com outro repasse
     * (o pedido marcado ou o id do app aceito como ajuste num repasse
     * confirmado depois da conferência), status que mudou e o risco da §6
     * (a venda ainda não está na conta "A receber").
     *
     * @param  Collection<int, PedidoExterno>  $pedidos
     * @return list<string>
     */
    private function bloqueiosDosPedidos(IntegracaoRepasse $repasse, Collection $pedidos): array
    {
        $pedidos = $pedidos->keyBy('id');
        $jaRepassados = $this->repassadosDepoisDaConferencia($repasse);
        $previsoes = $this->previsao->preverVarios($pedidos->values())->previsoes;
        $vendaMudou = [];
        $foraDoRepasse = [];
        $semVenda = [];
        $semSessao = [];
        $sessoesIds = [];

        foreach ($repasse->itens->filter->marcaPedido() as $item) {
            $pedidoExterno = $pedidos->get($item->pedido_externo_id);

            if ($pedidoExterno === null) {
                $foraDoRepasse[] = $item->id_externo;
            } elseif ($pedidoExterno->repasse_id !== null && $pedidoExterno->repasse_id !== $repasse->id) {
                $jaRepassados[$item->id] = "{$item->id_externo} (repasse #{$pedidoExterno->repasse_id})";
            } elseif (! PrevisaoRepasse::entraNoRepasse($pedidoExterno)) {
                $foraDoRepasse[] = $item->id_externo;
            } elseif ($pedidoExterno->pedido?->pedido_venda_id === null) {
                $semVenda[] = $item->id_externo;
            } elseif ($pedidoExterno->pedido->vendas->venda_sessao_caixa_id === null) {
                $semSessao[] = $item->id_externo;
            } else {
                $sessoesIds[] = (int) $pedidoExterno->pedido->vendas->venda_sessao_caixa_id;
            }

            $previsao = $pedidoExterno === null ? null : ($previsoes[$pedidoExterno->id] ?? null);

            if ($previsao !== null && $pedidoExterno->pedido?->pedido_venda_id !== null && self::centavos($previsao->valorVenda) !== self::centavos($item->valor_venda)) {
                $vendaMudou[] = $item->id_externo;
            }
        }

        $bloqueios = [];

        if ($jaRepassados !== []) {
            ksort($jaRepassados);
            $bloqueios[] = 'Pedidos que já entraram em outro repasse confirmado: '.self::lista($jaRepassados).'. Tire-os deste repasse.';
        }

        if (count($vendaMudou) === 1) {
            $bloqueios[] = "A venda do pedido {$vendaMudou[0]} mudou depois da conferência; refaça a conferência.";
        } elseif ($vendaMudou !== []) {
            $bloqueios[] = 'A venda dos pedidos '.self::lista($vendaMudou).' mudou depois da conferência; refaça a conferência.';
        }

        if ($foraDoRepasse !== []) {
            $bloqueios[] = 'Pedidos que não estão mais retirados ou concluídos no ERP: '.self::lista($foraDoRepasse).'. Tire-os do repasse ou monte de novo.';
        }

        if ($semVenda !== []) {
            $bloqueios[] = 'Pedidos ainda sem venda no ERP (veja as Pendências da integração): '.self::lista($semVenda).'. Finalize a venda ou tire-os do repasse.';
        }

        if ($semSessao !== []) {
            $bloqueios[] = 'Pedidos com a venda fora de sessão de caixa: '.self::lista($semSessao).'. Vincule a venda a uma sessão e contabilize o fechamento, ou tire-os do repasse.';
        }

        $naoContabilizadas = SessaoCaixa::query()
            ->whereKey(array_unique($sessoesIds))
            ->orderBy('id')
            ->get()
            ->reject(fn (SessaoCaixa $sessao): bool => $this->contabilizacao->contabilizada($sessao))
            ->map(fn (SessaoCaixa $sessao): string => "#{$sessao->id}");

        if ($naoContabilizadas->count() === 1) {
            $bloqueios[] = "A sessão de caixa {$naoContabilizadas->first()} ainda não foi contabilizada: confirme o fechamento dela antes do repasse. Sem isso, as vendas não estão na conta a receber do app.";
        } elseif ($naoContabilizadas->isNotEmpty()) {
            $bloqueios[] = "As sessões de caixa {$naoContabilizadas->implode(', ')} ainda não foram contabilizadas: confirme o fechamento delas antes do repasse. Sem isso, as vendas não estão na conta a receber do app.";
        }

        return $bloqueios;
    }

    /**
     * O bruto conferido tem que ser exatamente, em centavos, a venda do ERP
     * das linhas que marcam pedido, e o bruto informado essa venda mais os
     * ajustes (aceitos e de arredondamento). Só é conferido sem divergência
     * pendente (a divergência já explica a diferença).
     *
     * @return list<string>
     */
    private function bloqueiosDoBruto(IntegracaoRepasse $repasse): array
    {
        if ($repasse->valor_bruto_informado === null) {
            return ['Informe os valores do extrato do app (os totais ou a planilha).'];
        }

        $noRepasse = $repasse->itens->filter->estaNoRepasse();
        $vendas = (int) $noRepasse->filter->marcaPedido()->sum(static fn (IntegracaoRepasseItem $item): int => self::centavos($item->valor_venda));
        $ajustes = (int) $noRepasse->sum(static fn (IntegracaoRepasseItem $item): int => $item->ajusteEmCentavos());
        $bruto = self::centavos($repasse->valor_bruto);

        if ($bruto === $vendas && self::centavos($repasse->valor_ajustes) === $ajustes && self::centavos($repasse->valor_bruto_informado) === $vendas + $ajustes) {
            return [];
        }

        return [sprintf(
            'O bruto conferido (R$ %s) não é igual à venda dos pedidos do repasse (R$ %s) mais os ajustes (R$ %s): refaça a conferência.',
            self::moeda($bruto),
            self::moeda($vendas),
            self::moeda($ajustes),
        )];
    }

    /**
     * Linhas no repasse cujo pedido ou id do app já foi levado por outro
     * repasse confirmado e que a conferência não marcou como `ja_repassado`
     * (o outro repasse foi confirmado depois). A linha já repassada aceita
     * como ajuste com justificativa passa.
     *
     * @return array<int, string> id da linha => "id do app (repasse #N)"
     */
    private function repassadosDepoisDaConferencia(IntegracaoRepasse $repasse): array
    {
        $linhas = $repasse->itens->filter->estaNoRepasse()->reject->ehDiferencaDeTotal();
        $anteriores = RepassesAnteriores::buscar(
            $repasse->canal_id,
            $repasse->id,
            $linhas->pluck('pedido_externo_id')->filter()->map(static fn (mixed $id): int => (int) $id)->values()->all(),
            $linhas->map(static fn (IntegracaoRepasseItem $item): string => (string) $item->id_externo)->values()->all(),
        );
        $repassados = [];

        foreach ($linhas as $item) {
            $anterior = $anteriores->de($item->pedido_externo_id, (string) $item->id_externo);

            if ($anterior !== null && $item->situacao !== SituacaoItemRepasse::JA_REPASSADO && ! $item->jaRepassadoJustificado()) {
                $repassados[$item->id] = "{$item->id_externo} (repasse #{$anterior})";
            }
        }

        return $repassados;
    }

    /**
     * Ajustes aceitos separados em a favor e contra, em centavos positivos.
     *
     * @return array{int, int}
     */
    private function ajustesSeparados(IntegracaoRepasse $repasse): array
    {
        $ajustes = $repasse->itens->filter->estaNoRepasse()->map(static fn (IntegracaoRepasseItem $item): int => $item->ajusteEmCentavos());

        return [
            (int) $ajustes->filter(static fn (int $valor): bool => $valor > 0)->sum(),
            (int) -$ajustes->filter(static fn (int $valor): bool => $valor < 0)->sum(),
        ];
    }

    /** @return list<int> */
    private function idsDosPedidos(IntegracaoRepasse $repasse): array
    {
        return $repasse->itens->filter->marcaPedido()->pluck('pedido_externo_id')->unique()->values()->all();
    }

    /** Título já pago na conta "A receber", fora da sessão de caixa, ligado ao repasse. */
    private function tituloPago(IntegracaoRepasse $repasse, TipoLancamento $tipo, int $planoId, string $descricao, int $centavos, Carbon $data, int $contaId): Lancamento
    {
        $titulo = Lancamento::create([
            'tipo' => $tipo,
            $tipo === TipoLancamento::Pagar ? 'plano_despesa_id' : 'plano_receita_id' => $planoId,
            'integracao_repasse_id' => $repasse->id,
            'descricao' => Str::limit($descricao, 255, ''),
            'valor' => $centavos / 100,
            'vencimento' => $data,
            'competencia' => $data->copy()->startOfMonth(),
            'status' => StatusLancamento::Pendente,
        ]);

        $titulo->registrarPagamento(
            valor: $centavos / 100,
            data: $data,
            forma: FormaPagamento::Transferencia,
            observacoes: "Baixa automática — repasse de app #{$repasse->id}.",
            contaFinanceiraId: $contaId,
            foraDaSessao: true,
        );

        return $titulo->refresh();
    }

    /** @param  iterable<string>  $ids */
    private static function lista(iterable $ids): string
    {
        $ids = collect($ids)->values();
        $mostrados = $ids->take(self::IDS_POR_MENSAGEM)->implode(', ');
        $resto = $ids->count() - self::IDS_POR_MENSAGEM;

        return $resto > 0 ? "{$mostrados} e mais {$resto}" : $mostrados;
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

<?php

namespace Tests\Feature\Integracao;

use App\Enums\Comportamento;
use App\Enums\Financeiro\NaturezaMovimentacao;
use App\Enums\Periodicidade;
use App\Enums\SituacaoItemRepasse;
use App\Enums\StatusLancamento;
use App\Enums\StatusRepasseApp;
use App\Enums\TipoLancamento;
use App\Enums\TratamentoItemRepasse;
use App\Exceptions\RepasseAppException;
use App\Models\CanalIntegracao;
use App\Models\IntegracaoRepasse;
use App\Models\IntegracaoRepasseItem;
use App\Models\Lancamento;
use App\Models\MovimentacaoFinanceira;
use App\Models\PedidoExterno;
use App\Models\PlanoDespesa;
use App\Models\PlanoReceita;
use App\Services\Financeiro\ContabilizacaoFechamentoService;
use App\Services\Integracao\Pedidos\StatusExternoPedido;
use App\Services\Integracao\Repasses\ConfirmacaoRepasse;
use App\Services\Integracao\Repasses\MontadorRepasse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Support\CenarioRepasseApp;
use Tests\TestCase;

/**
 * Fase 5A, D60 e §6: confirmação do repasse de app (comissão, ajustes,
 * transferência do líquido, pedidos marcados), bloqueios e estorno.
 *
 * Cenário base: pedidos de R$ 100 e R$ 50 na semana e um de R$ 30 fora dela,
 * todos na mesma sessão contabilizada (R$ 180 na conta "A receber").
 */
class ConfirmacaoRepasseTest extends TestCase
{
    use CenarioRepasseApp, RefreshDatabase;

    private MontadorRepasse $montador;

    private ConfirmacaoRepasse $confirmacao;

    private PedidoExterno $primeiro;

    private PedidoExterno $segundo;

    private PedidoExterno $pendente;

    protected function setUp(): void
    {
        parent::setUp();

        $this->montarCenarioRepasse();
        $this->montador = app(MontadorRepasse::class);
        $this->confirmacao = app(ConfirmacaoRepasse::class);
        $this->primeiro = $this->pedidoRetirado(100.00, 'A-1');
        $this->segundo = $this->pedidoRetirado(50.00, 'A-2');
        $this->pendente = $this->pedidoRetirado(30.00, 'PROXIMA', criadoEm: '2026-12-15 20:00:00');
        $this->contabilizar(180.00);
    }

    private function repassePorTotais(float $bruto = 150.00, float $comissao = 18.00, float $taxas = 2.00, float $liquido = 130.00): IntegracaoRepasse
    {
        $repasse = $this->montador->montar($this->canal, '2026-12-07', '2026-12-13');

        return $this->montador->informarTotais($repasse, $bruto, $comissao, $taxas, $liquido, today(), $this->banco)->repasse;
    }

    /** Rascunho do período conferido pela planilha (CSV com ";"), com crédito hoje no banco. */
    private function repassePorPlanilha(string $inicio, string $fim, string $conteudo): IntegracaoRepasse
    {
        $repasse = $this->montador->montar($this->canal, $inicio, $fim);
        $caminho = tempnam(sys_get_temp_dir(), 'repasse').'.csv';
        file_put_contents($caminho, $conteudo);

        try {
            $repasse = $this->montador->importarPlanilha($repasse, $caminho)->repasse;
        } finally {
            unlink($caminho);
        }

        return $this->montador->informarCredito($repasse, today(), $this->banco);
    }

    private function linha(IntegracaoRepasse $repasse, string $idExterno): IntegracaoRepasseItem
    {
        return $repasse->itens()->where('id_externo', $idExterno)->sole();
    }

    /** Confirma esperando o bloqueio e confere que nada foi gravado. */
    private function assertBloqueia(IntegracaoRepasse $repasse, string $trecho): void
    {
        $this->assertContains(true, array_map(fn (string $pendencia): bool => str_contains($pendencia, $trecho), $this->confirmacao->pendencias($repasse)), "Sem a pendência \"{$trecho}\".");

        try {
            $this->confirmacao->confirmar($repasse, $this->usuario);
            $this->fail('A confirmação não foi bloqueada.');
        } catch (RepasseAppException $erro) {
            $this->assertStringContainsString($trecho, $erro->getMessage());
            $this->assertNotEmpty($erro->pendencias);
        }

        $this->assertSame(StatusRepasseApp::RASCUNHO, $repasse->fresh()->status);
        $this->assertSame(0, Lancamento::whereNotNull('integracao_repasse_id')->count());
        $this->assertSame(0, PedidoExterno::whereNotNull('repasse_id')->count());
        $this->assertSame(180.0, $this->saldo($this->contaAReceber));
        $this->assertSame(0.0, $this->saldo($this->banco));
    }

    public function test_repasse_por_totais_sem_divergencia_lanca_comissao_transfere_o_liquido_e_marca_os_pedidos(): void
    {
        $repasse = $this->repassePorTotais();

        $resultado = $this->confirmacao->confirmar($repasse, $this->usuario);

        $repasse = $resultado->repasse;
        $this->assertSame(StatusRepasseApp::CONFIRMADO, $repasse->status);
        $this->assertSame($this->usuario->id, $repasse->confirmado_por);
        $this->assertNotNull($repasse->confirmado_em);
        $comissao = $resultado->lancamentos->sole();
        $this->assertTrue($comissao->is($repasse->lancamentos->sole()));
        $this->assertSame(TipoLancamento::Pagar, $comissao->tipo);
        $this->assertSame($this->planoComissao->id, $comissao->plano_despesa_id);
        $this->assertSame('20.00', $comissao->valor);
        $this->assertSame(StatusLancamento::Pago, $comissao->status);
        $this->assertNull($comissao->sessao_caixa_id);
        $this->assertSame(today()->toDateString(), $comissao->pagamentos->sole()->data_pagamento->toDateString());
        $this->assertSame($this->contaAReceber->id, $comissao->pagamentos->sole()->conta_financeira_id);

        $transferencia = MovimentacaoFinanceira::where('transferencia_uuid', $repasse->transferencia_uuid)->get();
        $this->assertCount(2, $transferencia);
        $this->assertSame(NaturezaMovimentacao::Transferencia, $transferencia->first()->natureza);
        $this->assertSame(['130.00'], $transferencia->pluck('valor')->unique()->values()->all());
        $this->assertNull($transferencia->first()->sessao_caixa_id);

        $this->assertSame(30.0, $this->saldo($this->contaAReceber));
        $this->assertSame(130.0, $this->saldo($this->banco));
        $this->assertSame($repasse->id, $this->primeiro->fresh()->repasse_id);
        $this->assertSame($repasse->id, $this->segundo->fresh()->repasse_id);
        $this->assertNull($this->pendente->fresh()->repasse_id);
        $this->assertSame(30.0, $resultado->saldo->saldo);
        $this->assertSame(30.0, $resultado->saldo->brutoPendente);
        $this->assertSame(1, $resultado->saldo->pedidosPendentes);
        $this->assertSame(0.0, $resultado->saldo->diferenca);
    }

    public function test_ajuste_a_favor_entra_como_receita_no_plano_da_forma(): void
    {
        $repasse = $this->repassePorTotais(bruto: 160.00, comissao: 19.20, taxas: 0, liquido: 140.80);
        $this->montador->tratar($repasse->itens()->where('id_externo', IntegracaoRepasseItem::ID_DIFERENCA_TOTAL)->sole(), 'ajuste');

        $resultado = $this->confirmacao->confirmar($repasse, $this->usuario);

        $receita = $resultado->lancamentos->firstWhere('tipo', TipoLancamento::Receber);
        $this->assertSame('10.00', $receita->valor);
        $this->assertSame($this->planoReceita->id, $receita->plano_receita_id);
        $this->assertSame(StatusLancamento::Pago, $receita->status);
        $this->assertSame('19.20', $resultado->lancamentos->firstWhere('tipo', TipoLancamento::Pagar)->valor);
        $this->assertSame(30.0, $this->saldo($this->contaAReceber));
        $this->assertSame(140.8, $this->saldo($this->banco));
        $this->assertSame(0.0, $resultado->saldo->diferenca);
    }

    public function test_ajuste_a_favor_acima_de_5_por_cento_da_venda_so_avisa(): void
    {
        $repasse = $this->repassePorTotais(bruto: 157.00, comissao: 18.84, taxas: 0, liquido: 138.16);
        $this->montador->tratar($this->linha($repasse, IntegracaoRepasseItem::ID_DIFERENCA_TOTAL), 'ajuste');
        $this->assertSame([], $this->confirmacao->avisos($repasse), 'R$ 7,00 sobre R$ 150,00 fica abaixo de 5%.');

        $repasse = $this->montador->informarTotais($repasse, 158.00, 18.96, 0, 139.04, today(), $this->banco)->repasse;
        $this->montador->tratar($this->linha($repasse, IntegracaoRepasseItem::ID_DIFERENCA_TOTAL), 'ajuste');

        $avisos = $this->confirmacao->avisos($repasse);
        $this->assertCount(1, $avisos);
        $this->assertStringContainsString('Os ajustes a favor (R$ 8,00) passam de 5% da venda dos pedidos do repasse (R$ 150,00)', $avisos[0]);
        $this->assertSame([], $this->confirmacao->pendencias($repasse));
    }

    public function test_repasse_sem_pedido_do_erp_bloqueia_mesmo_com_a_diferenca_aceita(): void
    {
        $repasse = $this->montador->montar($this->canal, '2026-11-02', '2026-11-08');
        $repasse = $this->montador->informarTotais($repasse, 100.00, 12.00, 0, 88.00, today(), $this->banco)->repasse;
        $this->montador->tratar($this->linha($repasse, IntegracaoRepasseItem::ID_DIFERENCA_TOTAL), 'ajuste');
        $this->assertSame('100.00', $repasse->fresh()->valor_ajustes);

        $this->assertBloqueia($repasse, 'O repasse não tem nenhum pedido do ERP.');
    }

    /**
     * QA da 5A: o app manda de novo, numa planilha nova, um pedido já
     * repassado e um cancelado já aceito como ajuste. Aceitar como ajuste
     * lançaria a receita de novo.
     */
    public function test_linha_ja_repassada_bloqueia_e_so_vira_ajuste_com_justificativa(): void
    {
        $cancelado = $this->pedidoRetirado(40.00, 'CANC', atributos: ['status_externo' => StatusExternoPedido::CANCELADO]);
        $primeiro = $this->repassePorPlanilha('2026-12-07', '2026-12-13', "pedido;bruto;comissao;liquido\nA-1;100,00;12,00;88,00\nA-2;50,00;6,00;44,00\nCANC;40,00;4,80;35,20\n");
        $this->assertSame($cancelado->id, $this->linha($primeiro, 'CANC')->pedido_externo_id, 'A linha cancelada e cobrada guarda o pedido do ERP.');
        $this->montador->tratar($this->linha($primeiro, 'CANC'), 'ajuste');
        $this->confirmacao->confirmar($primeiro, $this->usuario);
        $this->assertSame(30.0, $this->saldo($this->contaAReceber));

        $segundo = $this->repassePorPlanilha('2026-12-14', '2026-12-20', "pedido;bruto;comissao;liquido\nPROXIMA;30,00;3,60;26,40\nA-1;100,00;12,00;88,00\nCANC;40,00;4,80;35,20\n");

        $jaRepassado = $this->linha($segundo, 'A-1');
        $this->assertSame(SituacaoItemRepasse::JA_REPASSADO, $jaRepassado->situacao);
        $this->assertSame($primeiro->id, $jaRepassado->repasse_anterior_id);
        $this->assertSame("Já repassado (repasse #{$primeiro->id})", $jaRepassado->rotuloSituacao());
        $this->assertNull($jaRepassado->valor_venda);
        $canceladoDeNovo = $this->linha($segundo, 'CANC');
        $this->assertSame(SituacaoItemRepasse::JA_REPASSADO, $canceladoDeNovo->situacao);
        $this->assertSame($primeiro->id, $canceladoDeNovo->repasse_anterior_id);
        $this->assertSame(SituacaoItemRepasse::CONFERIDO, $this->linha($segundo, 'PROXIMA')->situacao);
        $this->assertContains(
            "Linhas já repassadas em outro repasse confirmado: A-1 (repasse #{$primeiro->id}), CANC (repasse #{$primeiro->id}). Tire-as do repasse; só aceite como ajuste, com a justificativa, se o app pagou de novo.",
            $this->confirmacao->pendencias($segundo),
        );

        try {
            $this->montador->tratar($canceladoDeNovo, 'ajuste', '  ');
            $this->fail('Aceitou como ajuste uma linha já repassada sem justificativa.');
        } catch (RepasseAppException $erro) {
            $this->assertStringContainsString("já entrou no repasse #{$primeiro->id}: para aceitar de novo como ajuste, escreva a justificativa", $erro->getMessage());
        }

        $this->montador->tratar($jaRepassado, 'remover');
        $this->montador->tratar($canceladoDeNovo, 'ajuste', 'o app pagou de novo');

        $canceladoDeNovo->refresh();
        $this->assertSame(SituacaoItemRepasse::AJUSTADO, $canceladoDeNovo->situacao);
        $this->assertSame('o app pagou de novo', $canceladoDeNovo->justificativa);
        $this->assertSame([], $this->confirmacao->pendencias($segundo));
        $this->assertStringContainsString("A linha CANC já entrou no repasse #{$primeiro->id} e foi aceita de novo como ajuste (R$ 40,00). Justificativa: \"o app pagou de novo\".", implode(' ', $this->confirmacao->avisos($segundo)));

        $this->confirmacao->confirmar($segundo, $this->usuario);

        $this->assertSame(0.0, $this->saldo($this->contaAReceber));
        $this->assertSame($primeiro->id, $this->primeiro->fresh()->repasse_id);
        $this->assertSame($segundo->id, $this->pendente->fresh()->repasse_id);
    }

    public function test_desfazer_o_ajuste_da_linha_ja_repassada_volta_a_situacao_e_apaga_a_justificativa(): void
    {
        $primeiro = $this->repassePorTotais();
        $this->confirmacao->confirmar($primeiro, $this->usuario);
        $segundo = $this->repassePorPlanilha('2026-12-14', '2026-12-20', "pedido;bruto;comissao;liquido\nPROXIMA;30,00;3,60;26,40\nA-2;50,00;6,00;44,00\n");
        $linha = $this->linha($segundo, 'A-2');
        $this->montador->tratar($linha, 'ajuste', 'o app pagou de novo');

        $this->montador->desfazerTratamento($linha);

        $linha->refresh();
        $this->assertSame(SituacaoItemRepasse::JA_REPASSADO, $linha->situacao);
        $this->assertNull($linha->tratamento);
        $this->assertNull($linha->justificativa);
    }

    public function test_pre_carga_marca_ja_repassado_o_pedido_aceito_como_ajuste_em_outro_repasse(): void
    {
        $emPreparo = $this->pedidoRetirado(20.00, 'ATRASADO', atributos: ['status_externo' => StatusExternoPedido::EM_PREPARO]);
        $primeiro = $this->repassePorPlanilha('2026-12-07', '2026-12-13', "pedido;bruto;comissao;liquido\nA-1;100,00;12,00;88,00\nA-2;50,00;6,00;44,00\nATRASADO;20,00;2,40;17,60\n");
        $this->assertSame(SituacaoItemRepasse::DIVERGENTE, $this->linha($primeiro, 'ATRASADO')->situacao);
        $this->montador->tratar($this->linha($primeiro, 'ATRASADO'), 'ajuste');
        $this->confirmacao->confirmar($primeiro, $this->usuario);
        $emPreparo->update(['status_externo' => StatusExternoPedido::RETIRADO]);

        $segundo = $this->montador->montar($this->canal, '2026-12-07', '2026-12-13');

        $linha = $this->linha($segundo, 'ATRASADO');
        $this->assertSame(SituacaoItemRepasse::JA_REPASSADO, $linha->situacao);
        $this->assertSame($primeiro->id, $linha->repasse_anterior_id);
        $this->assertSame('20.00', $linha->valor_venda);
        $segundo = $this->montador->informarTotais($segundo, 20.00, 2.40, 0, 17.60, today(), $this->banco)->repasse;
        $this->expectException(RepasseAppException::class);
        $this->expectExceptionMessage("Linhas já repassadas em outro repasse confirmado: ATRASADO (repasse #{$primeiro->id})");

        $this->confirmacao->confirmar($segundo, $this->usuario);
    }

    public function test_pedido_aceito_como_ajuste_em_outro_repasse_depois_da_conferencia_bloqueia_no_lock(): void
    {
        $repasse = $this->repassePorTotais();
        $outro = IntegracaoRepasse::factory()->doCanal($this->canal)->confirmado()->create();
        IntegracaoRepasseItem::factory()->for($outro, 'repasse')->doPedidoExterno($this->segundo)->create([
            'valor_venda' => null,
            'situacao' => SituacaoItemRepasse::AJUSTADO,
            'tratamento' => TratamentoItemRepasse::AJUSTE,
        ]);

        $this->assertBloqueia($repasse, "Pedidos que já entraram em outro repasse confirmado: A-2 (repasse #{$outro->id}). Tire-os deste repasse.");
    }

    public function test_ajuste_contra_sai_como_despesa_no_plano_da_comissao_ou_no_configurado(): void
    {
        $planoAjuste = PlanoDespesa::create(['nome' => 'Ajustes de apps', 'comportamento' => Comportamento::Variavel, 'periodicidade' => Periodicidade::Eventual]);
        $this->canal->update(['configuracoes' => [CanalIntegracao::CONFIG_PLANO_DESPESA_AJUSTE => $planoAjuste->id]]);
        $repasse = $this->repassePorTotais(bruto: 140.00, comissao: 16.80, taxas: 0, liquido: 123.20);
        $this->montador->tratar($repasse->itens()->where('id_externo', IntegracaoRepasseItem::ID_DIFERENCA_TOTAL)->sole(), 'ajuste');
        $this->assertSame('-10.00', $repasse->fresh()->valor_ajustes);

        $resultado = $this->confirmacao->confirmar($repasse, $this->usuario);

        $this->assertCount(2, $resultado->lancamentos);
        $ajuste = $resultado->lancamentos->firstWhere('plano_despesa_id', $planoAjuste->id);
        $this->assertSame('10.00', $ajuste->valor);
        $this->assertStringContainsString('(contra)', $ajuste->descricao);
        $this->assertSame('16.80', $resultado->lancamentos->firstWhere('plano_despesa_id', $this->planoComissao->id)->valor);
        $this->assertSame(30.0, $this->saldo($this->contaAReceber));
        $this->assertSame(123.2, $this->saldo($this->banco));
    }

    public function test_planilha_com_ajustes_e_linha_removida(): void
    {
        $repasse = $this->montador->montar($this->canal, '2026-12-07', '2026-12-13');
        $caminho = tempnam(sys_get_temp_dir(), 'repasse').'.csv';
        file_put_contents($caminho, "pedido;bruto;comissao;liquido\nA-1;110,00;13,20;96,80\nA-2;45,00;5,40;39,60\nNAO-EXISTE;20,00;2,40;17,60\n");
        $repasse = $this->montador->importarPlanilha($repasse, $caminho)->repasse;
        unlink($caminho);
        $this->montador->informarCredito($repasse, today(), $this->banco);
        $itens = $repasse->itens->keyBy('id_externo');
        $this->montador->tratar($itens['A-1'], 'ajuste');
        $this->montador->tratar($itens['A-2'], 'ajuste');
        $this->montador->tratar($itens['NAO-EXISTE'], 'remover');

        $resultado = $this->confirmacao->confirmar($repasse, $this->usuario);

        $this->assertSame('10.00', $resultado->lancamentos->firstWhere('tipo', TipoLancamento::Receber)->valor);
        $this->assertSame(['18.60', '5.00'], $resultado->lancamentos->where('tipo', TipoLancamento::Pagar)->pluck('valor')->values()->all());
        $this->assertSame(30.0, $this->saldo($this->contaAReceber));
        $this->assertSame(136.4, $this->saldo($this->banco));
        $this->assertSame(2, PedidoExterno::where('repasse_id', $repasse->id)->count());
    }

    public function test_divergencia_sem_tratamento_bloqueia(): void
    {
        $this->assertBloqueia($this->repassePorTotais(bruto: 160.00, comissao: 19.20, taxas: 0, liquido: 140.80), 'Há 1 divergência sem tratamento');
    }

    public function test_sem_data_do_credito_ou_conta_de_destino_bloqueia(): void
    {
        $repasse = $this->montador->montar($this->canal, '2026-12-07', '2026-12-13');
        $repasse = $this->montador->informarTotais($repasse, 150.00, 18.00, 2.00, 130.00, null, null)->repasse;

        $this->assertBloqueia($repasse, 'Informe a data do crédito');
        $this->assertBloqueia($repasse, 'Informe a conta de destino');
    }

    public function test_canal_sem_plano_de_comissao_bloqueia_quando_ha_comissao(): void
    {
        $repasse = $this->repassePorTotais();
        $this->canal->update(['plano_despesa_comissao_id' => null]);

        $this->assertBloqueia($repasse, 'Configure o plano de despesa da comissão no canal AppX');
    }

    public function test_canal_sem_plano_de_comissao_confirma_quando_nao_ha_comissao_nem_taxas(): void
    {
        $this->canal->update(['plano_despesa_comissao_id' => null, 'comissao_percentual' => null]);
        $repasse = $this->repassePorTotais(comissao: 0, taxas: 0, liquido: 150.00);

        $resultado = $this->confirmacao->confirmar($repasse, $this->usuario);

        $this->assertCount(0, $resultado->lancamentos);
        $this->assertSame(150.0, $this->saldo($this->banco));
    }

    public function test_forma_do_canal_sem_conta_financeira_bloqueia(): void
    {
        $repasse = $this->repassePorTotais();
        $this->forma->update(['conta_financeira_id' => null]);

        $this->assertBloqueia($repasse, 'não tem conta financeira');
    }

    public function test_ajuste_a_favor_sem_plano_de_receita_bloqueia(): void
    {
        $repasse = $this->repassePorTotais(bruto: 160.00, comissao: 19.20, taxas: 0, liquido: 140.80);
        $this->montador->tratar($repasse->itens()->where('id_externo', IntegracaoRepasseItem::ID_DIFERENCA_TOTAL)->sole(), 'ajuste');
        $this->forma->update(['plano_receita_id' => null]);

        $this->assertBloqueia($repasse, 'O ajuste a favor vira receita');

        $this->canal->update(['configuracoes' => [CanalIntegracao::CONFIG_PLANO_RECEITA_AJUSTE => PlanoReceita::create(['nome' => 'Ajustes de apps'])->id]]);
        $this->assertSame([], $this->confirmacao->pendencias($repasse));
    }

    public function test_soma_que_nao_fecha_bloqueia(): void
    {
        $this->assertBloqueia(
            $this->repassePorTotais(liquido: 132.00),
            'A soma não fecha: bruto R$ 150,00 − comissão R$ 18,00 − taxas R$ 2,00 + ajustes R$ 0,00 = R$ 130,00, mas o líquido informado é R$ 132,00.',
        );
    }

    public function test_conta_de_destino_igual_a_conta_a_receber_bloqueia(): void
    {
        $repasse = $this->repassePorTotais();
        $this->montador->informarCredito($repasse, today(), $this->contaAReceber);

        $this->assertBloqueia($repasse, 'A conta de destino não pode ser a própria conta a receber do app.');
    }

    public function test_plano_configurado_e_excluido_vira_pendencia_e_nao_erro(): void
    {
        $planoAjuste = PlanoReceita::create(['nome' => 'Ajustes de apps']);
        $this->canal->update(['configuracoes' => [CanalIntegracao::CONFIG_PLANO_RECEITA_AJUSTE => $planoAjuste->id]]);
        $repasse = $this->repassePorTotais(bruto: 160.00, comissao: 19.20, taxas: 0, liquido: 140.80);
        $this->montador->tratar($this->linha($repasse, IntegracaoRepasseItem::ID_DIFERENCA_TOTAL), 'ajuste');
        $planoAjuste->forceDelete();
        $this->planoComissao->delete();

        $this->assertBloqueia($repasse, 'O plano de receita dos ajustes a favor do canal AppX foi excluído');
        $this->assertBloqueia($repasse, 'O plano de despesa da comissão do canal AppX foi excluído');
    }

    public function test_estorno_que_falha_no_meio_nao_deixa_nada_pela_metade(): void
    {
        $repasse = $this->repassePorTotais(bruto: 160.00, comissao: 19.20, taxas: 0, liquido: 140.80);
        $this->montador->tratar($this->linha($repasse, IntegracaoRepasseItem::ID_DIFERENCA_TOTAL), 'ajuste');
        $this->confirmacao->confirmar($repasse, $this->usuario);
        Lancamento::updating(function (Lancamento $lancamento): void {
            if ($lancamento->status === StatusLancamento::Cancelado) {
                throw new \RuntimeException('Falha simulada no meio do estorno.');
            }
        });

        try {
            $this->confirmacao->estornar($repasse, $this->usuario, 'Extrato digitado errado');
            $this->fail('O estorno não falhou.');
        } catch (\RuntimeException $erro) {
            $this->assertSame('Falha simulada no meio do estorno.', $erro->getMessage());
        }

        $repasse->refresh();
        $this->assertSame(StatusRepasseApp::CONFIRMADO, $repasse->status);
        $this->assertSame(30.0, $this->saldo($this->contaAReceber));
        $this->assertSame(140.8, $this->saldo($this->banco));
        $this->assertSame(0, MovimentacaoFinanceira::whereNotNull('estorno_de_id')->count());
        $this->assertTrue($repasse->lancamentos->every(fn (Lancamento $lancamento): bool => $lancamento->status === StatusLancamento::Pago && $lancamento->pagamentos()->exists()));
        $this->assertSame(2, PedidoExterno::where('repasse_id', $repasse->id)->count());
    }

    public function test_sessao_com_pedido_em_repasse_confirmado_nao_estorna_a_contabilizacao(): void
    {
        $repasse = $this->repassePorTotais();
        $this->confirmacao->confirmar($repasse, $this->usuario);

        try {
            app(ContabilizacaoFechamentoService::class)->estornar($this->sessao, 'Contagem errada');
            $this->fail('Estornou a contabilização de uma sessão com pedido em repasse confirmado.');
        } catch (ValidationException $erro) {
            $this->assertStringContainsString("estorne antes o repasse #{$repasse->id}", collect($erro->errors())->flatten()->first());
        }

        $this->assertSame(30.0, $this->saldo($this->contaAReceber));
        $this->assertSame(StatusLancamento::Pago, Lancamento::where('sessao_caixa_id', $this->sessao->id)->sole()->status);
    }

    public function test_repasse_confirmado_ou_estornado_nao_se_exclui_nem_pelo_admin(): void
    {
        $repasse = $this->repassePorTotais();
        $this->confirmacao->confirmar($repasse, $this->usuario);

        try {
            $repasse->fresh()->delete();
            $this->fail('Excluiu um repasse confirmado.');
        } catch (RepasseAppException $erro) {
            $this->assertStringContainsString("O repasse #{$repasse->id} está confirmado e não pode ser excluído", $erro->getMessage());
        }

        $this->confirmacao->estornar($repasse, $this->usuario, 'Extrato digitado errado');
        $this->expectException(RepasseAppException::class);

        try {
            $repasse->fresh()->delete();
        } finally {
            $this->assertModelExists($repasse);
            $this->assertSame(2, $repasse->itens()->count());
        }
    }

    public function test_soma_que_nao_fecha_por_um_centavo_bloqueia(): void
    {
        $this->assertBloqueia($this->repassePorTotais(liquido: 130.01), 'A soma não fecha');
    }

    public function test_data_do_credito_no_futuro_bloqueia(): void
    {
        $repasse = $this->repassePorTotais();
        $this->montador->informarCredito($repasse, today()->addDay(), $this->banco);

        $this->assertBloqueia($repasse, 'O crédito ainda não caiu (data do crédito '.today()->addDay()->format('d/m/Y').')');
    }

    public function test_venda_alterada_depois_da_conferencia_bloqueia(): void
    {
        $repasse = $this->repassePorTotais();
        $this->primeiro->pedido->vendas->update(['venda_valor_total' => 110.00]);

        $this->assertBloqueia($repasse, 'A venda do pedido A-1 mudou depois da conferência; refaça a conferência.');
    }

    public function test_por_totais_um_centavo_a_mais_vira_ajuste_e_o_saldo_fecha_exato(): void
    {
        $repasse = $this->repassePorTotais(bruto: 150.01, liquido: 130.01);
        $this->assertSame([], $this->confirmacao->pendencias($repasse));

        $resultado = $this->confirmacao->confirmar($repasse, $this->usuario);

        $this->assertSame('0.01', $resultado->lancamentos->firstWhere('tipo', TipoLancamento::Receber)->valor);
        $this->assertSame(30.0, $this->saldo($this->contaAReceber));
        $this->assertSame(130.01, $this->saldo($this->banco));
        $this->assertSame(0.0, $resultado->saldo->diferenca);
    }

    /**
     * Revisão da 5A: com tolerância de 1 centavo por linha, 200 pedidos com
     * o bruto do app 1 centavo acima da venda deixavam a conta "A receber"
     * R$ 2,00 fora para sempre. Cada centavo vira ajuste automático.
     */
    public function test_duzentas_linhas_com_um_centavo_a_mais_deixam_o_saldo_a_receber_exato(): void
    {
        $linhas = ['pedido;bruto;comissao;liquido', 'A-1;100,01;12,00;88,01', 'A-2;50,01;6,00;44,01'];

        for ($i = 1; $i <= 200; $i++) {
            $this->pedidoRetirado(10.00, "C-{$i}", criadoEm: '2026-12-10 20:00:00');
            $linhas[] = "C-{$i};10,01;1,20;8,81";
        }

        $this->contabilizar(2000.00);
        $repasse = $this->repassePorPlanilha('2026-12-07', '2026-12-13', implode("\n", $linhas)."\n");
        $this->assertSame(0, $repasse->itens->filter->divergenteSemTratamento()->count());
        $this->assertSame('2150.00', $repasse->valor_bruto);
        $this->assertSame('2.02', $repasse->valor_ajustes);

        $resultado = $this->confirmacao->confirmar($repasse, $this->usuario);

        $this->assertSame('2.02', $resultado->lancamentos->firstWhere('tipo', TipoLancamento::Receber)->valor);
        $this->assertSame(30.0, $this->saldo($this->contaAReceber));
        $this->assertSame(1, $resultado->saldo->pedidosPendentes);
        $this->assertSame(0.0, $resultado->saldo->diferenca);
    }

    public function test_venda_em_sessao_nao_contabilizada_bloqueia_e_lista_as_sessoes(): void
    {
        $outraSessao = $this->novaSessao();
        $terceiraSessao = $this->novaSessao();
        $this->pedidoRetirado(40.00, 'A-3', sessao: $outraSessao);
        $this->pedidoRetirado(10.00, 'A-4', sessao: $terceiraSessao);

        $repasse = $this->repassePorTotais(bruto: 200.00, comissao: 24.00, taxas: 0, liquido: 176.00);

        $this->assertBloqueia($repasse, "As sessões de caixa #{$outraSessao->id}, #{$terceiraSessao->id} ainda não foram contabilizadas");
    }

    public function test_pedido_sem_venda_ou_com_venda_fora_de_sessao_bloqueia(): void
    {
        $this->pedidoRetirado(40.00, 'SEM-VENDA', comVenda: false);
        $this->pedidoRetirado(10.00, 'SEM-SESSAO', sessao: false);

        $repasse = $this->repassePorTotais(bruto: 200.00, comissao: 24.00, taxas: 0, liquido: 176.00);

        $this->assertBloqueia($repasse, 'Pedidos ainda sem venda no ERP (veja as Pendências da integração): SEM-VENDA');
        $this->assertBloqueia($repasse, 'Pedidos com a venda fora de sessão de caixa: SEM-SESSAO');
    }

    public function test_dois_repasses_nao_pegam_o_mesmo_pedido(): void
    {
        $primeiro = $this->repassePorTotais();
        $segundo = $this->montador->montar($this->canal, '2026-12-08', '2026-12-13');
        $segundo = $this->montador->informarTotais($segundo, 150.00, 18.00, 2.00, 130.00, today(), $this->banco)->repasse;
        $this->assertFalse($primeiro->is($segundo));

        $this->confirmacao->confirmar($primeiro, $this->usuario);

        try {
            $this->confirmacao->confirmar($segundo, $this->usuario);
            $this->fail('O segundo repasse levou pedidos já repassados.');
        } catch (RepasseAppException $erro) {
            $this->assertStringContainsString("Pedidos que já entraram em outro repasse confirmado: A-1 (repasse #{$primeiro->id}), A-2 (repasse #{$primeiro->id})", $erro->getMessage());
        }

        $this->assertSame(StatusRepasseApp::RASCUNHO, $segundo->fresh()->status);
        $this->assertSame(2, PedidoExterno::where('repasse_id', $primeiro->id)->count());
        $this->assertSame(130.0, $this->saldo($this->banco));
        $this->assertCount(0, $this->montador->montar($this->canal, '2026-12-07', '2026-12-13')->itens);
    }

    public function test_repasse_confirmado_nao_confirma_de_novo(): void
    {
        $repasse = $this->repassePorTotais();
        $this->confirmacao->confirmar($repasse, $this->usuario);

        $this->expectException(RepasseAppException::class);
        $this->expectExceptionMessage('Este repasse está confirmado e não pode ser alterado');

        $this->confirmacao->confirmar($repasse, $this->usuario);
    }

    public function test_estorno_deixa_saldos_e_pedidos_como_antes(): void
    {
        $repasse = $this->repassePorTotais(bruto: 160.00, comissao: 19.20, taxas: 0, liquido: 140.80);
        $this->montador->tratar($repasse->itens()->where('id_externo', IntegracaoRepasseItem::ID_DIFERENCA_TOTAL)->sole(), 'ajuste');
        $this->confirmacao->confirmar($repasse, $this->usuario);
        $this->assertSame(140.8, $this->saldo($this->banco));

        $estornado = $this->confirmacao->estornar($repasse, $this->usuario, 'Extrato digitado errado');

        $this->assertSame(StatusRepasseApp::ESTORNADO, $estornado->status);
        $this->assertSame($this->usuario->id, $estornado->estornado_por);
        $this->assertNotNull($estornado->estornado_em);
        $this->assertSame('Extrato digitado errado', $estornado->motivo_estorno);
        $this->assertSame(180.0, $this->saldo($this->contaAReceber));
        $this->assertSame(0.0, $this->saldo($this->banco));
        $this->assertSame(0, PedidoExterno::whereNotNull('repasse_id')->count());
        $this->assertCount(2, $estornado->lancamentos);
        $this->assertTrue($estornado->lancamentos->every(fn (Lancamento $lancamento): bool => $lancamento->status === StatusLancamento::Cancelado && $lancamento->pagamentos()->doesntExist()));
        $this->assertSame(2, MovimentacaoFinanceira::where('transferencia_uuid', $repasse->fresh()->transferencia_uuid)->whereNotNull('estorno_de_id')->count());

        $novo = $this->montador->montar($this->canal, '2026-12-07', '2026-12-13');
        $this->assertCount(2, $novo->itens);
        $this->assertFalse($novo->is($repasse));
    }

    public function test_estorno_exige_motivo_e_repasse_confirmado(): void
    {
        $repasse = $this->repassePorTotais();

        try {
            $this->confirmacao->estornar($repasse, $this->usuario, 'Motivo válido');
            $this->fail('Estornou um rascunho.');
        } catch (RepasseAppException $erro) {
            $this->assertSame('Só repasse confirmado pode ser estornado.', $erro->getMessage());
        }

        $this->confirmacao->confirmar($repasse, $this->usuario);

        $this->expectException(RepasseAppException::class);
        $this->expectExceptionMessage('Informe o motivo do estorno');

        $this->confirmacao->estornar($repasse, $this->usuario, 'erro');
    }
}

<?php

namespace Tests\Feature\Integracao;

use App\Enums\Comportamento;
use App\Enums\Financeiro\NaturezaMovimentacao;
use App\Enums\Periodicidade;
use App\Enums\StatusLancamento;
use App\Enums\StatusRepasseApp;
use App\Enums\TipoLancamento;
use App\Exceptions\RepasseAppException;
use App\Models\CanalIntegracao;
use App\Models\IntegracaoRepasse;
use App\Models\IntegracaoRepasseItem;
use App\Models\Lancamento;
use App\Models\MovimentacaoFinanceira;
use App\Models\PedidoExterno;
use App\Models\PlanoDespesa;
use App\Models\PlanoReceita;
use App\Services\Integracao\Repasses\ConfirmacaoRepasse;
use App\Services\Integracao\Repasses\MontadorRepasse;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

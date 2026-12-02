<?php

namespace Tests\Feature;

use App\Enums\FormaPagamento;
use App\Enums\MotivoCancelamentoEnum;
use App\Enums\StatusLancamento;
use App\Enums\TipoMovimentoHaverEnum;
use App\Exceptions\HaverClienteException;
use App\Filament\Pages\OperarVenda;
use App\Filament\Resources\Clientes\Pages\EditCliente;
use App\Filament\Resources\Clientes\RelationManagers\HaverMovimentosRelationManager;
use App\Filament\Resources\HaverClientes\Pages\ListHaverClientes;
use App\Models\Caixa;
use App\Models\Cliente;
use App\Models\ClienteHaverMovimento;
use App\Models\ContaFinanceira;
use App\Models\Lancamento;
use App\Models\OpcoesPagamento;
use App\Models\PagamentosVenda;
use App\Models\SessaoCaixa;
use App\Models\User;
use App\Models\Venda;
use App\Services\CancelamentoVendaService;
use App\Services\FechamentoCaixaService;
use App\Services\FinalizacaoVendaService;
use App\Services\HaverClienteService;
use App\Services\LancamentoPagamentosVendaService;
use App\Services\NfeIoService;
use App\Support\SaldoVenda;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use ReflectionMethod;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * EM HAVER: crédito pré-pago do cliente (pago a mais ou adiantado), usado
 * como forma de pagamento. Extrato append-only, saldo nunca negativo, tudo
 * idempotente — e separado do fiado.
 */
class HaverClienteTest extends TestCase
{
    use RefreshDatabase;

    private SessaoCaixa $sessao;

    private Cliente $cliente;

    private OpcoesPagamento $dinheiro;

    private OpcoesPagamento $debito;

    private HaverClienteService $haver;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->admin()->create(['name_first' => 'Caixa']);
        $this->actingAs($user);

        $this->sessao = SessaoCaixa::create([
            'sessaocaixa_caixa_id' => Caixa::create(['caixa_nome' => 'Caixa 1'])->id,
            'sessaocaixa_status' => 'ABERTA',
            'sessaocaixa_data_hora_abertura' => now()->subHour(),
            'sessaocaixa_saldo_inicial' => 0,
            'sessaocaixa_saldo_final' => 0,
            'sessaocaixa_user_id' => $user->id,
        ]);

        $this->cliente = Cliente::create(['cliente_nome' => 'Família 3', 'cliente_tipo' => 'PF']);
        $this->dinheiro = OpcoesPagamento::create(['opcaopag_nome' => 'Dinheiro', 'opcaopag_desc_nfe' => 'cash', 'opcaopag_tipo_taxa' => 'N/A', 'opcaopag_valor_percentual_taxa' => 0]);
        $this->debito = OpcoesPagamento::create(['opcaopag_nome' => 'Cartão Débito', 'opcaopag_desc_nfe' => 'debitCard', 'opcaopag_tipo_taxa' => 'N/A', 'opcaopag_valor_percentual_taxa' => 0]);
        $this->haver = app(HaverClienteService::class);
    }

    private function venda(float $total, float $pago = 0, array $atributos = []): Venda
    {
        return Venda::create($atributos + [
            'venda_status' => 'INICIADA',
            'venda_sessao_caixa_id' => $this->sessao->id,
            'venda_valor_itens' => $total,
            'venda_valor_total' => $total,
            'venda_valor_pago' => $pago,
        ]);
    }

    /** Venda 33611: R$ 643,72 com R$ 893,72 recebidos na maquininha. */
    private function vendaComExcedente(): Venda
    {
        $venda = $this->venda(643.72);

        foreach ([150, 100, 643.72] as $valor) {
            PagamentosVenda::create([
                'pg_venda_venda_id' => $venda->id,
                'pg_venda_opcaopagamento_id' => $this->debito->id,
                'pg_venda_tipo_integracao' => 'integrated',
                'pg_venda_valor_pagamento' => $valor,
                'pg_venda_valor_recebido' => $valor,
                'pg_venda_valor_pago_pelo_cliente' => $valor,
                'pg_venda_valor_troco' => 0,
            ]);
        }

        $venda->update(['venda_valor_pago' => 893.72]);

        return $venda->fresh();
    }

    private function creditar(float $valor): ClienteHaverMovimento
    {
        return $this->haver->ajustar($this->cliente, $valor, 'Saldo inicial do teste', auth()->user());
    }

    public function test_excedente_vira_haver_uma_vez_so_e_libera_a_finalizacao(): void
    {
        $venda = $this->vendaComExcedente();

        $primeiro = $this->haver->creditarExcedente($venda, $this->cliente, chave: 'excedente:venda:'.$venda->id);
        $repetido = $this->haver->creditarExcedente($venda, $this->cliente, chave: 'excedente:venda:'.$venda->id);

        $this->assertSame($primeiro->id, $repetido->id);
        $this->assertSame(1, ClienteHaverMovimento::count());
        $this->assertSame(250.0, $this->haver->saldo($this->cliente));
        $this->assertSame(TipoMovimentoHaverEnum::CREDITO_EXCEDENTE, $primeiro->chm_tipo);
        $this->assertSame($this->cliente->id, $venda->fresh()->venda_cliente_id);
        $this->assertSame(0.0, SaldoVenda::excedente($venda->fresh()));

        // Sem chave, o excedente já foi usado: não credita de novo.
        try {
            $this->haver->creditarExcedente($venda->fresh(), $this->cliente);
            $this->fail('Excedente já transformado em haver não pode ser creditado de novo.');
        } catch (HaverClienteException) {
        }

        $this->assertSame('FINALIZADA', app(FinalizacaoVendaService::class)->finalizar($venda->fresh())->venda_status);
    }

    public function test_valor_acima_do_excedente_e_recusado(): void
    {
        $this->expectException(HaverClienteException::class);

        $this->haver->creditarExcedente($this->vendaComExcedente(), $this->cliente, 250.01);
    }

    public function test_venda_sem_excedente_nao_gera_haver(): void
    {
        $this->expectException(HaverClienteException::class);

        $this->haver->creditarExcedente($this->venda(50, 50), $this->cliente);
    }

    public function test_extrato_e_append_only(): void
    {
        $movimento = $this->creditar(10);

        $this->expectException(\LogicException::class);
        $movimento->update(['chm_valor' => 999]);
    }

    public function test_pagamento_em_haver_parcial_e_integral_debita_o_saldo_e_entra_como_storecredict(): void
    {
        $this->creditar(250);
        $forma = OpcoesPagamento::formaHaver();
        $venda = $this->venda(393.72, 0, ['venda_cliente_id' => $this->cliente->id]);

        Livewire::test(OperarVenda::class, ['venda' => $venda])
            ->set('opcaoPagamentoSelecionadaId', $forma->id)
            ->assertSet('valorPagamento', 250.0)
            ->call('registrarPagamento')
            ->assertHasNoErrors();

        $this->assertSame(0.0, $this->haver->saldo($this->cliente));
        $this->assertSame(250.0, (float) $venda->fresh()->venda_valor_pago);
        $this->assertSame(250.0, SaldoVenda::pagoComHaver($venda->fresh()));
        $this->assertSame('storeCredict', $forma->opcaopag_desc_nfe);

        // O resto (143,72) em dinheiro e a venda fecha; o caixa só conta o dinheiro.
        app(LancamentoPagamentosVendaService::class)->gravar($venda->fresh(), $this->dinheiro, 143.72, 143.72);
        app(FinalizacaoVendaService::class)->finalizar($venda->fresh());

        $esperado = app(FechamentoCaixaService::class)->calcularEsperado($this->sessao->fresh());
        $this->assertEqualsWithDelta(143.72, $esperado['dinheiro'], 0.001);
        $this->assertEqualsWithDelta(0.0, $esperado['outros'], 0.001);
    }

    public function test_pagamento_em_haver_acima_do_saldo_e_recusado_e_saldo_nunca_fica_negativo(): void
    {
        $this->creditar(30);
        $venda = $this->venda(100, 0, ['venda_cliente_id' => $this->cliente->id]);

        Livewire::test(OperarVenda::class, ['venda' => $venda])
            ->set('opcaoPagamentoSelecionadaId', OpcoesPagamento::formaHaver()->id)
            ->set('valorPagamento', 50)
            ->call('registrarPagamento')
            ->assertHasErrors('valorPagamento');

        $this->assertSame(0, PagamentosVenda::count());
        $this->assertSame(30.0, $this->haver->saldo($this->cliente));

        $pagamento = app(LancamentoPagamentosVendaService::class)->gravar($venda, OpcoesPagamento::formaHaver(), 50, 50);
        $this->expectException(HaverClienteException::class);
        $this->haver->debitarConsumo($this->cliente, $pagamento, 50);
    }

    public function test_pagamento_em_haver_exige_cliente_na_venda(): void
    {
        $this->creditar(30);

        Livewire::test(OperarVenda::class, ['venda' => $this->venda(100)])
            ->set('opcaoPagamentoSelecionadaId', OpcoesPagamento::formaHaver()->id)
            ->set('valorPagamento', 10)
            ->call('registrarPagamento')
            ->assertHasErrors('valorPagamento');

        $this->assertSame(0, PagamentosVenda::count());
    }

    public function test_remover_o_pagamento_em_haver_devolve_o_saldo_uma_vez(): void
    {
        $this->creditar(80);
        $venda = $this->venda(100, 0, ['venda_cliente_id' => $this->cliente->id]);
        $pagamento = app(LancamentoPagamentosVendaService::class)->gravar($venda, OpcoesPagamento::formaHaver(), 80, 80);
        $this->haver->debitarConsumo($this->cliente, $pagamento, 80);
        $this->assertSame(0.0, $this->haver->saldo($this->cliente));

        $pagamento->delete();
        $this->haver->estornarDoPagamento($pagamento->id);

        $this->assertSame(80.0, $this->haver->saldo($this->cliente));
        $this->assertSame(1, ClienteHaverMovimento::where('chm_tipo', TipoMovimentoHaverEnum::ESTORNO_CONSUMO->value)->count());
    }

    public function test_cancelar_venda_paga_com_haver_devolve_o_consumo(): void
    {
        $this->creditar(60);
        $venda = $this->venda(60, 0, ['venda_cliente_id' => $this->cliente->id]);
        $pagamento = app(LancamentoPagamentosVendaService::class)->gravar($venda, OpcoesPagamento::formaHaver(), 60, 60);
        $this->haver->debitarConsumo($this->cliente, $pagamento, 60);

        app(FinalizacaoVendaService::class)->cancelar($venda->fresh(), MotivoCancelamentoEnum::CLIENTE_DESISTIU->value);

        $this->assertSame('CANCELADA', $venda->fresh()->venda_status);
        $this->assertSame(60.0, $this->haver->saldo($this->cliente));
    }

    public function test_cancelar_a_venda_geradora_com_o_credito_ja_consumido_e_bloqueado(): void
    {
        $geradora = $this->vendaComExcedente();
        $this->haver->creditarExcedente($geradora, $this->cliente);

        $outra = $this->venda(200, 0, ['venda_cliente_id' => $this->cliente->id]);
        $pagamento = app(LancamentoPagamentosVendaService::class)->gravar($outra, OpcoesPagamento::formaHaver(), 200, 200);
        $this->haver->debitarConsumo($this->cliente, $pagamento, 200);

        $this->assertNotNull(app(CancelamentoVendaService::class)->motivoBloqueioCancelamento($geradora->fresh()) ?? $this->haver->motivoBloqueioCancelamento($geradora->fresh()));

        try {
            app(FinalizacaoVendaService::class)->cancelar($geradora->fresh(), MotivoCancelamentoEnum::CLIENTE_DESISTIU->value);
            $this->fail('Não pode cancelar: o cliente já gastou R$ 200 dos R$ 250 de haver gerados por esta venda.');
        } catch (HaverClienteException) {
        }

        $this->assertSame('INICIADA', $geradora->fresh()->venda_status);
        $this->assertSame(50.0, $this->haver->saldo($this->cliente));
    }

    public function test_cancelar_a_venda_geradora_com_saldo_intacto_estorna_o_credito(): void
    {
        $geradora = $this->vendaComExcedente();
        $this->haver->creditarExcedente($geradora, $this->cliente);

        app(FinalizacaoVendaService::class)->cancelar($geradora->fresh(), MotivoCancelamentoEnum::CLIENTE_DESISTIU->value);

        $this->assertSame(0.0, $this->haver->saldo($this->cliente));
        $this->assertSame(1, ClienteHaverMovimento::where('chm_tipo', TipoMovimentoHaverEnum::ESTORNO_CREDITO->value)->count());
    }

    public function test_estorno_do_excedente_na_maquininha_retira_o_haver_gerado(): void
    {
        $venda = $this->vendaComExcedente();
        $this->haver->creditarExcedente($venda, $this->cliente);

        // O cliente recebeu os R$ 250 de volta no cartão: o pagamento sai e a venda volta a 643,72.
        $venda->update(['venda_valor_pago' => 643.72]);
        $this->haver->reconciliarCreditoComPagamentos($venda->fresh());
        $this->haver->reconciliarCreditoComPagamentos($venda->fresh());

        $this->assertSame(0.0, $this->haver->saldo($this->cliente));
        $this->assertSame(1, ClienteHaverMovimento::where('chm_tipo', TipoMovimentoHaverEnum::ESTORNO_CREDITO->value)->count());
    }

    public function test_estornar_credito_ja_consumido_e_recusado(): void
    {
        $credito = $this->haver->creditarExcedente($this->vendaComExcedente(), $this->cliente);
        $outra = $this->venda(100, 0, ['venda_cliente_id' => $this->cliente->id]);
        $pagamento = app(LancamentoPagamentosVendaService::class)->gravar($outra, OpcoesPagamento::formaHaver(), 100, 100);
        $this->haver->debitarConsumo($this->cliente, $pagamento, 100);

        $this->expectException(HaverClienteException::class);
        $this->haver->estornarCredito($credito, 'Lançado por engano', auth()->user());
    }

    public function test_ajuste_negativo_alem_do_saldo_e_recusado(): void
    {
        $this->creditar(20);

        $this->expectException(HaverClienteException::class);
        $this->haver->ajustar($this->cliente, -20.01, 'Correção de teste', auth()->user());
    }

    public function test_ajuste_sem_permissao_e_recusado(): void
    {
        Permission::firstOrCreate(['name' => HaverClienteService::PERMISSAO_AJUSTAR, 'guard_name' => 'web']);
        $caixa = User::factory()->create(['name_first' => 'Sem permissão']);

        $this->expectException(HaverClienteException::class);
        $this->haver->ajustar($this->cliente, 10, 'Tentativa sem permissão', $caixa);
    }

    public function test_adiantamento_entra_no_caixa_como_recebimento_e_vira_saldo(): void
    {
        ContaFinanceira::factory()->caixaPdv()->create();

        $movimento = $this->haver->creditarAdiantamento($this->cliente, 100, FormaPagamento::Dinheiro, $this->sessao->id, auth()->user());

        $this->assertSame(TipoMovimentoHaverEnum::CREDITO_ADIANTAMENTO, $movimento->chm_tipo);
        $this->assertSame(100.0, $this->haver->saldo($this->cliente));
        $titulo = Lancamento::findOrFail($movimento->chm_lancamento_id);
        $this->assertSame(StatusLancamento::Pago, $titulo->status);
        $this->assertSame(0.0, $this->cliente->fresh()->saldoDevedor(), 'Adiantamento não é fiado: não vira débito do cliente.');
        $this->assertEqualsWithDelta(100.0, app(FechamentoCaixaService::class)->calcularEsperado($this->sessao)['dinheiro'], 0.001);
    }

    public function test_nfce_da_venda_geradora_declara_o_excedente_como_troco(): void
    {
        $venda = $this->vendaComExcedente();
        $this->haver->creditarExcedente($venda, $this->cliente);

        $metodo = new ReflectionMethod(NfeIoService::class, 'montarPagamentos');
        [$grupo] = $metodo->invoke(app(NfeIoService::class), $venda->fresh()->load('pagamentos.opcaoPagamento'));

        $soma = collect($grupo['paymentDetail'])->sum('amount');
        $this->assertEqualsWithDelta(250.0, $grupo['payback'], 0.001);
        $this->assertEqualsWithDelta(643.72, $soma - $grupo['payback'], 0.001);
    }

    public function test_regularizacao_dry_run_nao_grava_e_aplicar_e_idempotente(): void
    {
        $venda = $this->vendaComExcedente();

        $this->artisan('haver:regularizar-excedente', ['venda' => $venda->id, '--cliente' => $this->cliente->id])
            ->expectsOutputToContain('Simulação: nada foi gravado')
            ->assertSuccessful();
        $this->assertSame(0, ClienteHaverMovimento::count());
        $this->assertNull($venda->fresh()->venda_cliente_id);

        $this->artisan('haver:regularizar-excedente', ['venda' => $venda->id, '--cliente' => $this->cliente->id, '--aplicar' => true])->assertSuccessful();
        $this->artisan('haver:regularizar-excedente', ['venda' => $venda->id, '--cliente' => $this->cliente->id, '--aplicar' => true])
            ->expectsOutputToContain('Já regularizada')
            ->assertSuccessful();

        $this->assertSame(1, ClienteHaverMovimento::count());
        $this->assertSame("excedente:venda:{$venda->id}", ClienteHaverMovimento::sole()->chm_chave_idempotencia);
        $this->assertSame(250.0, $this->haver->saldo($this->cliente));
        $this->assertSame('INICIADA', $venda->fresh()->venda_status, 'A regularização não finaliza a venda.');
    }

    public function test_relatorio_e_aba_em_haver_do_cliente_abrem_com_o_saldo(): void
    {
        $this->creditar(42.5);

        Livewire::test(ListHaverClientes::class)
            ->assertCanSeeTableRecords(ClienteHaverMovimento::all())
            ->assertSee('Família 3');

        Livewire::test(HaverMovimentosRelationManager::class, ['ownerRecord' => $this->cliente, 'pageClass' => EditCliente::class])
            ->assertSee('Saldo em haver: R$ 42,50');
    }

    public function test_gerar_haver_pelo_pdv_usa_o_cliente_da_venda(): void
    {
        $venda = $this->vendaComExcedente();
        $venda->update(['venda_cliente_id' => $this->cliente->id]);

        Livewire::test(OperarVenda::class, ['venda' => $venda])
            ->assertSee('Recebido R$ 250,00 a mais')
            ->call('abrirModalGerarHaver')
            ->assertSet('valorGerarHaver', 250.0)
            ->call('confirmarGerarHaver')
            ->assertHasNoErrors()
            ->assertSet('modalGerarHaverAberto', false);

        $this->assertSame(250.0, $this->haver->saldo($this->cliente));
    }
}

<?php

namespace Tests\Feature;

use App\Enums\StonePedidoModo;
use App\Enums\StonePedidoOrigem;
use App\Enums\StonePedidoStatus;
use App\Exceptions\PagamentoAcimaDoSaldoException;
use App\Exceptions\VendaNaoFinalizavelException;
use App\Filament\Pages\OperarVenda;
use App\Models\Caixa;
use App\Models\Maquininha;
use App\Models\OpcoesPagamento;
use App\Models\PagamentosVenda;
use App\Models\SessaoCaixa;
use App\Models\StonePedido;
use App\Models\User;
use App\Models\Venda;
use App\Services\FinalizacaoVendaService;
use App\Services\LancamentoPagamentosVendaService;
use App\Services\Stone\StoneRecebimentoService;
use App\Support\SaldoVenda;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Support\CenarioStone;
use Tests\TestCase;

/**
 * Venda 33611: mesa de R$ 643,72 paga em partes na mesma ordem Listado. A
 * maquininha sugere sempre o valor da ordem, então ela precisa ser fechada e
 * reenviada pelo saldo a cada pagamento parcial — e o que passar do total
 * tem de ser detectado e bloquear a finalização até ter destino.
 */
class StonePagamentoParcialListadoTest extends TestCase
{
    use CenarioStone;
    use RefreshDatabase;

    private Venda $venda;

    private Maquininha $sunmi;

    private OpcoesPagamento $credito;

    private OpcoesPagamento $dinheiro;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configurarStone();
        config(['services.stone.listado_renovar_saldo' => true]);

        $user = User::factory()->admin()->create(['name_first' => 'Caixa']);
        $this->actingAs($user);

        $sessao = SessaoCaixa::create([
            'sessaocaixa_caixa_id' => Caixa::create(['caixa_nome' => 'Caixa 1'])->id,
            'sessaocaixa_status' => 'ABERTA',
            'sessaocaixa_data_hora_abertura' => now(),
            'sessaocaixa_saldo_inicial' => 0,
            'sessaocaixa_saldo_final' => 0,
            'sessaocaixa_user_id' => $user->id,
        ]);

        $this->venda = Venda::create([
            'venda_status' => 'INICIADA',
            'venda_sessao_caixa_id' => $sessao->id,
            'venda_valor_itens' => 643.72,
            'venda_valor_total' => 643.72,
        ]);

        $this->sunmi = $this->maquininhaConnect('Sunmi', '111');
        $this->credito = $this->formaCredito();
        $this->dinheiro = OpcoesPagamento::create([
            'opcaopag_nome' => 'Dinheiro',
            'opcaopag_desc_nfe' => 'cash',
            'opcaopag_tipo_taxa' => 'N/A',
            'opcaopag_valor_percentual_taxa' => 0,
        ]);
    }

    private function cobrancaListado(string $orderId = 'or_1', float $valor = 643.72, array $atributos = []): StonePedido
    {
        return StonePedido::create($atributos + [
            'stp_venda_id' => $this->venda->id,
            'stp_maquininha_id' => $this->sunmi->id,
            'stp_origem' => StonePedidoOrigem::Venda,
            'stp_order_id' => $orderId,
            'stp_valor_solicitado' => $valor,
            'stp_status' => StonePedidoStatus::Aguardando,
            'stp_modo' => StonePedidoModo::Listado,
        ]);
    }

    private function chargePaid(string $orderId, int $centavos, string $chargeId, ?string $hook = null): void
    {
        $this->postJson('/api/webhook/stone-connect', [
            'id' => $hook ?? 'hook_'.$chargeId,
            'type' => 'charge.paid',
            'data' => [
                'id' => $chargeId, 'code' => '1', 'amount' => $centavos, 'paid_amount' => $centavos, 'status' => 'paid',
                'payment_method' => 'credit_card',
                'order' => ['id' => $orderId, 'code' => 'X', 'amount' => 64372, 'closed' => false, 'status' => 'pending'],
                'metadata' => ['authorization_code' => 'A1'],
            ],
        ])->assertOk();
    }

    /** @return list<int> valor (centavos) de cada ordem criada na Stone */
    private function valoresCriados(): array
    {
        return Http::recorded(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/orders'))
            ->map(fn (array $par): int => $par[0]['items'][0]['amount'])
            ->values()
            ->all();
    }

    /** @return list<string> */
    private function fechamentos(): array
    {
        return Http::recorded(fn (Request $request) => $request->method() === 'PATCH' && str_ends_with($request->url(), '/closed'))
            ->map(fn (array $par): string => str($par[0]->url())->between('/orders/', '/closed')->toString().':'.$par[0]['status'])
            ->values()
            ->all();
    }

    public function test_sem_pagamento_o_devido_e_o_total_e_nada_conta_como_recebido(): void
    {
        $this->cobrancaListado();

        $this->assertSame(643.72, SaldoVenda::restante($this->venda));
        $this->assertSame(643.72, SaldoVenda::aguardandoNaMaquininha($this->venda));
        $this->assertSame(0.0, (float) $this->venda->fresh()->venda_valor_pago);
        $this->assertSame(0, PagamentosVenda::count());
    }

    public function test_parcial_de_150_fecha_a_ordem_e_reenvia_pelo_saldo_de_493_72(): void
    {
        $this->fakeStoneCriaPedidos('or_2');
        $original = $this->cobrancaListado();

        $this->chargePaid('or_1', 15000, 'ch_1');

        $original->refresh();
        $this->assertSame(StonePedidoStatus::Pago, $original->stp_status);
        $this->assertSame(150.0, (float) $original->stp_valor_solicitado);
        $this->assertNotNull($original->stp_fechado_em);
        $this->assertSame(['or_1:paid'], $this->fechamentos());
        $this->assertSame([49372], $this->valoresCriados());

        $nova = StonePedido::where('stp_order_id', 'or_2')->sole();
        $this->assertSame($original->id, $nova->stp_substitui_id);
        $this->assertSame(StonePedidoModo::Listado, $nova->stp_modo);
        $this->assertSame(493.72, (float) $nova->stp_valor_solicitado);
        $this->assertSame(493.72, SaldoVenda::restante($this->venda->fresh()));
    }

    public function test_duas_parciais_150_e_100_deixam_a_ordem_em_393_72(): void
    {
        $this->fakeStoneCriaPedidos('or_2', 'or_3');
        $this->cobrancaListado();

        $this->chargePaid('or_1', 15000, 'ch_1');
        $this->chargePaid('or_2', 10000, 'ch_2');

        $this->assertSame([49372, 39372], $this->valoresCriados());
        $this->assertSame(['or_1:paid', 'or_2:paid'], $this->fechamentos());
        $this->assertSame(393.72, SaldoVenda::restante($this->venda->fresh()));
        $this->assertSame(393.72, (float) StonePedido::where('stp_order_id', 'or_3')->sole()->stp_valor_solicitado);
        $this->assertSame(250.0, (float) $this->venda->fresh()->venda_valor_pago);
    }

    public function test_venda_quitada_nao_aceita_nova_cobranca_nem_pagamento_manual(): void
    {
        $this->fakeStoneCriaPedidos();
        $this->cobrancaListado();
        $this->chargePaid('or_1', 64372, 'ch_1');

        $venda = $this->venda->fresh();
        $this->assertSame(0.0, SaldoVenda::restante($venda));
        $this->assertSame([], $this->valoresCriados(), 'Quitada: nenhuma ordem nova vai para a maquininha.');
        $this->assertFalse(app(StoneRecebimentoService::class)->elegibilidade($venda, $this->sunmi)['elegivel']);

        $this->expectException(PagamentoAcimaDoSaldoException::class);
        app(LancamentoPagamentosVendaService::class)->gravar($venda, $this->dinheiro, 10, 10);
    }

    /** O caso real: sem a renovação, a terceira família pagou a ordem cheia. */
    public function test_reproducao_33611_terceira_cobranca_cheia_vira_excedente_e_bloqueia_a_finalizacao(): void
    {
        config(['services.stone.listado_renovar_saldo' => false]);
        $this->fakeStoneCriaPedidos();
        $this->cobrancaListado();

        $this->chargePaid('or_1', 15000, 'ch_1');
        $this->chargePaid('or_1', 10000, 'ch_2');
        $this->chargePaid('or_1', 64372, 'ch_3');

        $venda = $this->venda->fresh();
        $this->assertSame(893.72, (float) $venda->venda_valor_pago);
        $this->assertSame(250.0, SaldoVenda::excedente($venda));
        $this->assertSame(3, PagamentosVenda::count());

        try {
            app(FinalizacaoVendaService::class)->finalizar($venda);
            $this->fail('Venda com R$ 250 a mais não pode ser finalizada sem destino para o excedente.');
        } catch (VendaNaoFinalizavelException $e) {
            $this->assertStringContainsString('250,00', $e->getMessage());
        }

        $this->assertSame('INICIADA', $venda->fresh()->venda_status);
    }

    public function test_mesmo_charge_entregue_duas_vezes_gera_um_unico_pagamento(): void
    {
        $this->fakeStoneCriaPedidos('or_2');
        $this->cobrancaListado();

        $this->chargePaid('or_1', 15000, 'ch_1', 'hook_a');
        $this->chargePaid('or_1', 15000, 'ch_1', 'hook_b');

        $this->assertSame(1, PagamentosVenda::count());
        $this->assertSame(150.0, (float) $this->venda->fresh()->venda_valor_pago);
    }

    public function test_indice_unico_impede_dois_pagamentos_do_mesmo_charge(): void
    {
        $dados = [
            'pg_venda_venda_id' => $this->venda->id,
            'pg_venda_opcaopagamento_id' => $this->credito->id,
            'pg_venda_tipo_integracao' => 'integrated',
            'pg_venda_stone_charge_id' => 'ch_dup',
            'pg_venda_valor_pagamento' => 10,
            'pg_venda_valor_recebido' => 10,
            'pg_venda_valor_pago_pelo_cliente' => 10,
            'pg_venda_valor_troco' => 0,
        ];
        PagamentosVenda::create($dados);

        $this->expectException(UniqueConstraintViolationException::class);
        PagamentosVenda::create($dados);
    }

    /** Caso 33222: pagamento lançado à mão enquanto a ordem Listado seguia com o total. */
    public function test_pagamento_manual_com_listado_pendente_reduz_a_ordem_pelo_saldo(): void
    {
        $this->fakeStoneCriaPedidos('or_2');
        $this->cobrancaListado();

        app(LancamentoPagamentosVendaService::class)->gravar($this->venda, $this->dinheiro, 143.72, 143.72);

        $this->assertSame(StonePedidoStatus::Cancelado, StonePedido::where('stp_order_id', 'or_1')->sole()->stp_status);
        $this->assertSame([50000], $this->valoresCriados());
        $this->assertSame(500.0, SaldoVenda::aguardandoNaMaquininha($this->venda->fresh()));
    }

    public function test_pagamento_manual_acima_do_restante_e_recusado_no_servidor(): void
    {
        $servico = app(LancamentoPagamentosVendaService::class);
        $servico->gravar($this->venda, $this->dinheiro, 600, 600);

        try {
            $servico->gravar($this->venda->fresh(), $this->dinheiro, 50, 50);
            $this->fail('R$ 50 passa do restante de R$ 43,72.');
        } catch (PagamentoAcimaDoSaldoException) {
        }

        $this->assertSame(1, PagamentosVenda::count());
        $this->assertSame(600.0, (float) $this->venda->fresh()->venda_valor_pago);
    }

    public function test_cobranca_direto_pendente_reserva_o_saldo_contra_pagamento_manual(): void
    {
        $this->cobrancaListado('or_d', 600, ['stp_modo' => StonePedidoModo::Direto, 'stp_opcaopagamento_id' => $this->credito->id]);

        $this->expectException(PagamentoAcimaDoSaldoException::class);
        app(LancamentoPagamentosVendaService::class)->gravar($this->venda, $this->dinheiro, 50, 50);
    }

    public function test_dinheiro_com_troco_conta_so_o_recebido(): void
    {
        app(LancamentoPagamentosVendaService::class)->gravar($this->venda, $this->dinheiro, 643.72, 700);

        $venda = $this->venda->fresh();
        $this->assertSame(643.72, (float) $venda->venda_valor_pago);
        $this->assertSame(0.0, SaldoVenda::excedente($venda));
        $this->assertSame('FINALIZADA', app(FinalizacaoVendaService::class)->finalizar($venda)->venda_status);
    }

    public function test_conciliacao_ajusta_a_ordem_paga_em_parte_que_ficou_aberta(): void
    {
        $this->fakeStoneCriaPedidos('or_2');
        $parcial = $this->cobrancaListado('or_1', 643.72, ['stp_status' => StonePedidoStatus::PagoParcial, 'stp_valor_pago' => 150]);
        $this->venda->update(['venda_valor_pago' => 150]);
        StonePedido::whereKey($parcial->id)->update(['updated_at' => now()->subMinutes(5)]);

        $this->artisan('stone:conciliar-pedidos')->assertSuccessful();

        $this->assertSame(['or_1:paid'], $this->fechamentos());
        $this->assertSame([49372], $this->valoresCriados());
    }

    public function test_tela_do_caixa_recalcula_o_restante_depois_do_pagamento_na_maquininha(): void
    {
        $this->fakeStoneCriaPedidos('or_2');
        $this->cobrancaListado();

        $tela = Livewire::test(OperarVenda::class, ['venda' => $this->venda]);
        $this->assertSame(643.72, $tela->instance()->valorRestante);
        $this->assertSame(643.72, $tela->instance()->valorAguardandoMaquininha);
        $this->assertSame(0.0, $tela->instance()->valorDevidoStone, 'O total já está na maquininha: nada a mais para enviar.');

        $this->chargePaid('or_1', 15000, 'ch_1');

        $tela->call('$refresh');
        $this->assertSame(493.72, $tela->instance()->valorRestante);
        $this->assertSame(493.72, $tela->instance()->valorAguardandoMaquininha);
        $tela->assertSee('Aguardando na maquininha');
    }
}

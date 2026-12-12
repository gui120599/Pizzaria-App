<?php

namespace Tests\Feature\Integracao;

use App\Filament\Pages\OperarVenda;
use App\Filament\Resources\CanaisIntegracao\Pages\EditCanalIntegracao;
use App\Filament\Resources\FechamentosCaixa\Pages\EditFechamentoCaixa;
use App\Livewire\EntregaPagamentoPicker;
use App\Models\Caixa;
use App\Models\CanalIntegracao;
use App\Models\OpcoesPagamento;
use App\Models\PagamentosVenda;
use App\Models\SessaoCaixa;
use App\Models\User;
use App\Models\Venda;
use App\Services\CardapioService;
use App\Services\FechamentoCaixaService;
use App\Services\RelatorioFechamentoCaixaService;
use App\Services\RelatorioSessaoCaixaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * D24: a forma do canal é "fora do caixa". O que o app recebeu não entra no
 * esperado do fechamento (só numa linha informativa "Recebido nos apps") e a
 * forma não aparece nas telas de recebimento manual.
 */
class CaixaFormaDoCanalTest extends TestCase
{
    use RefreshDatabase;

    private SessaoCaixa $sessao;

    private OpcoesPagamento $dinheiro;

    private OpcoesPagamento $formaDoApp;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = User::factory()->admin()->create(['name_first' => 'Admin']);
        $this->actingAs($admin);

        $this->sessao = SessaoCaixa::create([
            'sessaocaixa_caixa_id' => Caixa::create(['caixa_nome' => 'Caixa 1'])->id,
            'sessaocaixa_status' => 'ABERTA',
            'sessaocaixa_data_hora_abertura' => now()->subHours(4),
            'sessaocaixa_saldo_inicial' => 0,
            'sessaocaixa_user_id' => $admin->id,
        ]);

        $this->dinheiro = OpcoesPagamento::create(['opcaopag_nome' => 'Dinheiro', 'opcaopag_desc_nfe' => 'cash', 'opcaopag_aparece_cardapio' => true]);
        $this->formaDoApp = OpcoesPagamento::create([
            'opcaopag_nome' => 'Online – AppX',
            'opcaopag_desc_nfe' => 'others',
            'opcaopag_aparece_cardapio' => true,
            'opcaopag_fora_do_caixa' => true,
        ]);
    }

    private function vendaPaga(OpcoesPagamento $forma, float $valor): Venda
    {
        $venda = Venda::create([
            'venda_sessao_caixa_id' => $this->sessao->id,
            'venda_status' => 'FINALIZADA',
            'venda_valor_total' => $valor,
            'venda_valor_pago' => $valor,
            'venda_datahora_finalizada' => now()->subHour(),
        ]);

        PagamentosVenda::create([
            'pg_venda_venda_id' => $venda->id,
            'pg_venda_opcaopagamento_id' => $forma->id,
            'pg_venda_valor_pagamento' => $valor,
        ]);

        return $venda;
    }

    public function test_venda_do_app_fica_fora_do_esperado_e_aparece_como_recebido_nos_apps(): void
    {
        $this->vendaPaga($this->dinheiro, 50.00);
        $vendaDoApp = $this->vendaPaga($this->formaDoApp, 134.80);
        $service = app(FechamentoCaixaService::class);

        $esperado = $service->calcularEsperado($this->sessao);
        $this->assertEqualsWithDelta(50.00, $esperado['dinheiro'], 0.001);
        $this->assertEqualsWithDelta(0.0, $esperado['outros'], 0.001);
        $this->assertEqualsWithDelta(134.80, $service->calcularForaDoCaixa($this->sessao), 0.001);
        $this->assertEqualsWithDelta(184.80, $service->calcularReceitaVendas($this->sessao)->sum('total'), 0.001, 'É receita: a contabilização lança na conta da forma (D25).');

        $fechamento = $service->criarOuAtualizarRascunho($this->sessao);
        $this->assertEqualsWithDelta(50.00, $fechamento->refresh()->totalEsperadoGeral, 0.001);

        Livewire::test(EditFechamentoCaixa::class, ['record' => $fechamento->getKey()])
            ->assertSee('Recebido nos apps (fora do caixa)')
            ->assertSee('R$ 134,80');

        $relatorio = new RelatorioFechamentoCaixaService(['sessoes' => [$this->sessao->id]]);
        $this->assertNull($relatorio->fluxoCaixa()->firstWhere('key', 'outros'), 'Sem linha "Outros" no fluxo: o app não acusa falta.');
        $this->assertEqualsWithDelta(50.00, $relatorio->conferencia()->first()['esperado'], 0.001);

        $sessao = new RelatorioSessaoCaixaService(['sessoes' => [$this->sessao->id]]);
        $this->assertEqualsWithDelta(134.80, $sessao->resumo()['recebido_apps'], 0.001);
        $this->assertSame([], $sessao->vendas()->firstWhere('venda_id', $vendaDoApp->id)['avisos']);
    }

    public function test_forma_fora_do_caixa_nao_aparece_no_pdv_no_cardapio_nem_na_entrega(): void
    {
        $pdv = Livewire::test(OperarVenda::class)->instance()->opcoesPagamento->pluck('id')->all();
        $cardapio = collect(app(CardapioService::class)->dados()['opcoesPagamento'])->pluck('id')->all();
        $entrega = Livewire::test(EntregaPagamentoPicker::class, ['total' => 40])->viewData('opcoesPagamento')->pluck('id')->all();

        foreach (['PDV' => $pdv, 'cardápio' => $cardapio, 'entrega' => $entrega] as $tela => $ids) {
            $this->assertContains($this->dinheiro->id, $ids, $tela);
            $this->assertNotContains($this->formaDoApp->id, $ids, $tela);
        }
    }

    public function test_criar_forma_do_canal_cria_a_forma_fora_do_caixa_e_vincula_ao_canal(): void
    {
        $canal = CanalIntegracao::factory()->create(['nome' => 'AppY']);

        Livewire::test(EditCanalIntegracao::class, ['record' => $canal->getRouteKey()])
            ->callAction('criarFormaDoCanal')
            ->assertHasNoActionErrors()
            ->assertActionHidden('criarFormaDoCanal');

        $forma = $canal->refresh()->formaPagamento;
        $this->assertNotNull($forma);
        $this->assertSame('Online – AppY', $forma->opcaopag_nome);
        $this->assertSame('others', $forma->opcaopag_desc_nfe);
        $this->assertSame('N/A', $forma->opcaopag_tipo_taxa);
        $this->assertTrue($forma->opcaopag_fora_do_caixa);
        $this->assertFalse($forma->opcaopag_envio_automatico_nfe);
        $this->assertFalse($forma->opcaopag_aparece_cardapio);
        $this->assertFalse($forma->opcaopag_confirmavel_no_pedido);

        Livewire::test(EditCanalIntegracao::class, ['record' => $canal->getRouteKey()])
            ->assertActionHidden('criarFormaDoCanal');
    }
}

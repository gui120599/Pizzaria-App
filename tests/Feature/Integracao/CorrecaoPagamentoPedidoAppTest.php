<?php

namespace Tests\Feature\Integracao;

use App\Enums\PedidoOrigemEnum;
use App\Enums\StatusFechamentoCaixa;
use App\Exceptions\CorrecaoPagamentoException;
use App\Filament\Support\CorrecaoPagamentoFormulario;
use App\Models\Caixa;
use App\Models\FechamentoCaixa;
use App\Models\OpcoesPagamento;
use App\Models\PagamentosVenda;
use App\Models\Pedido;
use App\Models\SessaoCaixa;
use App\Models\User;
use App\Models\Venda;
use App\Services\CorrecaoPagamentoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Correção de pagamento e formas de app de delivery: a venda do pedido de app
 * só troca entre formas de canal (fora do caixa e sem NFC-e automática); as
 * demais vendas não recebem forma fora do caixa. Vale para as opções do
 * formulário e para o serviço.
 */
class CorrecaoPagamentoPedidoAppTest extends TestCase
{
    use RefreshDatabase;

    private CorrecaoPagamentoService $service;

    private SessaoCaixa $sessao;

    private OpcoesPagamento $dinheiro;

    private OpcoesPagamento $doApp;

    private OpcoesPagamento $outroApp;

    private OpcoesPagamento $foraComNfce;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->gerente()->create(['name_first' => 'Gerente']));
        $this->service = app(CorrecaoPagamentoService::class);

        $this->sessao = SessaoCaixa::create([
            'sessaocaixa_caixa_id' => Caixa::create(['caixa_nome' => 'Caixa 1'])->id,
            'sessaocaixa_status' => 'FECHADA',
            'sessaocaixa_data_hora_abertura' => now()->subHours(6),
            'sessaocaixa_data_hora_fechamento' => now(),
            'sessaocaixa_saldo_inicial' => 0,
            'sessaocaixa_user_id' => auth()->id(),
        ]);
        FechamentoCaixa::create(['sessao_caixa_id' => $this->sessao->id, 'user_id' => auth()->id(), 'status' => StatusFechamentoCaixa::Rascunho]);

        $this->dinheiro = $this->forma('Dinheiro', 'cash');
        $this->doApp = $this->forma('Online – AppX', 'others', foraDoCaixa: true);
        $this->outroApp = $this->forma('Online – AppY', 'others', foraDoCaixa: true);
        $this->foraComNfce = $this->forma('Fora com NFC-e', 'others', foraDoCaixa: true, envioNfe: true);
    }

    private function forma(string $nome, string $descNfe, bool $foraDoCaixa = false, bool $envioNfe = false): OpcoesPagamento
    {
        return OpcoesPagamento::create([
            'opcaopag_nome' => $nome,
            'opcaopag_desc_nfe' => $descNfe,
            'opcaopag_tipo_taxa' => 'N/A',
            'opcaopag_valor_percentual_taxa' => 0,
            'opcaopag_envio_automatico_nfe' => $envioNfe,
            'opcaopag_fora_do_caixa' => $foraDoCaixa,
        ]);
    }

    private function pagamento(OpcoesPagamento $forma, bool $deApp): PagamentosVenda
    {
        $venda = Venda::create([
            'venda_sessao_caixa_id' => $this->sessao->id,
            'venda_status' => 'FINALIZADA',
            'venda_valor_total' => 50,
            'venda_valor_pago' => 50,
            'venda_datahora_finalizada' => now(),
        ]);
        Pedido::create([
            'pedido_status' => 'FINALIZADO',
            'pedido_origem' => $deApp ? PedidoOrigemEnum::APP_PARCEIRO : PedidoOrigemEnum::ATENDENTE,
            'pedido_venda_id' => $venda->id,
        ]);

        return PagamentosVenda::create([
            'pg_venda_venda_id' => $venda->id,
            'pg_venda_opcaopagamento_id' => $forma->id,
            'pg_venda_valor_pagamento' => 50,
            'pg_venda_valor_recebido' => 50,
            'pg_venda_valor_pago_pelo_cliente' => 50,
            'pg_venda_valor_troco' => 0,
        ]);
    }

    public function test_formulario_oferece_so_formas_do_canal_para_venda_de_app_e_nenhuma_fora_do_caixa_para_as_demais(): void
    {
        $this->assertEqualsCanonicalizing(
            [$this->doApp->id, $this->outroApp->id],
            array_keys(CorrecaoPagamentoFormulario::opcoesSemTaxa(vendaDeApp: true)),
        );
        $daLoja = array_keys(CorrecaoPagamentoFormulario::opcoesSemTaxa());
        $this->assertContains($this->dinheiro->id, $daLoja);
        $this->assertEmpty(array_intersect([$this->doApp->id, $this->outroApp->id, $this->foraComNfce->id], $daLoja));
    }

    public function test_venda_de_app_troca_para_outra_forma_do_canal_mas_nao_para_forma_da_loja(): void
    {
        $pagamento = $this->pagamento($this->doApp, deApp: true);

        try {
            $this->service->trocarForma($pagamento, $this->dinheiro->id);
            $this->fail('Era para recusar forma da loja em venda de app.');
        } catch (CorrecaoPagamentoException $e) {
            $this->assertStringContainsString('app de delivery', $e->getMessage());
        }

        $this->expectException(CorrecaoPagamentoException::class);

        try {
            $this->service->trocarForma($pagamento->fresh(), $this->foraComNfce->id);
        } finally {
            $this->service->trocarForma($pagamento->fresh(), $this->outroApp->id);
            $this->assertSame($this->outroApp->id, $pagamento->fresh()->pg_venda_opcaopagamento_id);
        }
    }

    public function test_venda_da_loja_nao_aceita_forma_fora_do_caixa_nem_na_divisao(): void
    {
        $pagamento = $this->pagamento($this->dinheiro, deApp: false);

        $this->expectException(CorrecaoPagamentoException::class);

        try {
            $this->service->dividir($pagamento, [
                ['opcao_id' => $this->dinheiro->id, 'valor' => 20],
                ['opcao_id' => $this->doApp->id, 'valor' => 30],
            ]);
        } finally {
            $this->assertSame(1, PagamentosVenda::where('pg_venda_venda_id', $pagamento->pg_venda_venda_id)->count());
            $this->assertSame($this->dinheiro->id, $pagamento->fresh()->pg_venda_opcaopagamento_id);
        }
    }
}

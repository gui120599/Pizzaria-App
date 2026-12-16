<?php

namespace Tests\Feature;

use App\Enums\ProdutoTipoEnum;
use App\Models\Categoria;
use App\Models\Empresa;
use App\Models\ItensVenda;
use App\Models\OpcoesPagamento;
use App\Models\PagamentosVenda;
use App\Models\Produto;
use App\Models\User;
use App\Models\Venda;
use App\Services\Nfe\ConferenciaFiscalVendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConferenciaFiscalVendaTest extends TestCase
{
    use RefreshDatabase;

    private Categoria $categoria;

    protected function setUp(): void
    {
        parent::setUp();

        Empresa::create([
            'empresa_razao_social' => 'Pizzaria Teste LTDA',
            'empresa_cnpj' => '11222333000181',
            'empresa_api_nfeio_company_id' => 'company-teste',
            'empresa_api_nfeio_apikey' => 'chave-teste',
        ]);

        $this->categoria = Categoria::create(['categoria_nome' => 'Pizzas']);
    }

    /** @param  array<string, mixed>  $fiscal */
    private function produto(array $fiscal = []): Produto
    {
        return Produto::create(array_merge([
            'produto_descricao' => 'Calabresa',
            'produto_categoria_id' => $this->categoria->id,
            'produto_tipo' => ProdutoTipoEnum::PRODUZIDO->value,
            'produto_preco_venda' => 50.00,
            'produto_codigo_NCM' => '19059090',
            'produto_codigo_CEST' => '0000000',
            'produto_CFOP' => '5102',
            'produto_CSOSN' => '102',
            'produto_cod_origem_mercadoria' => '0',
            'produto_unidade_comercial' => 'UN',
        ], $fiscal));
    }

    private function venda(Produto $produto, string $descNfe = 'cash', float $valorPago = 50.00): Venda
    {
        $venda = Venda::create([
            'venda_status' => 'FINALIZADA',
            'venda_valor_total' => 50.00,
            'venda_valor_pago' => $valorPago,
            'venda_datahora_finalizada' => now(),
        ]);

        ItensVenda::create([
            'item_numero' => 1,
            'item_venda_venda_id' => $venda->id,
            'item_venda_produto_id' => $produto->id,
            'item_venda_quantidade' => 1,
            'item_venda_quantidade_tributavel' => 1,
            'item_venda_valor_unitario' => 50.00,
            'item_venda_desconto' => 0,
            'item_venda_valor' => 50.00,
            'item_venda_valor_base_calculo' => 50.00,
            'item_venda_status' => 'INSERIDO',
        ]);

        $opcao = OpcoesPagamento::create(['opcaopag_nome' => 'Forma teste', 'opcaopag_desc_nfe' => $descNfe]);
        PagamentosVenda::create([
            'pg_venda_venda_id' => $venda->id,
            'pg_venda_opcaopagamento_id' => $opcao->id,
            'pg_venda_valor_pagamento' => $valorPago,
            'pg_venda_valor_pago_pelo_cliente' => $valorPago,
        ]);

        return $venda->fresh();
    }

    public function test_venda_com_cadastro_correto_nao_tem_alertas(): void
    {
        $conferencia = app(ConferenciaFiscalVendaService::class)->montar($this->venda($this->produto()));

        $this->assertNull($conferencia['erro_montagem']);
        $this->assertSame(0, $conferencia['qtd_erros']);
        $this->assertSame(0, $conferencia['qtd_avisos']);
        $this->assertSame('19059090', $conferencia['itens'][0]['ncm']);
        $this->assertSame('01', $conferencia['pagamentos'][0]['tpag']);
    }

    public function test_aponta_campos_fiscais_errados_do_item(): void
    {
        $produto = $this->produto([
            'produto_codigo_NCM' => '1905',
            'produto_CFOP' => '6102',
            'produto_CSOSN' => '500',
            'produto_codigo_CEST' => '0000000',
        ]);

        $item = app(ConferenciaFiscalVendaService::class)->montar($this->venda($produto))['itens'][0];

        $this->assertEqualsCanonicalizing(['ncm', 'cfop', 'cest'], $item['campos_com_erro']);
        $this->assertSame(3, collect($item['alertas'])->where('nivel', 'erro')->count());
        // CSOSN 500 com CFOP diferente de 5405 é aviso, não erro.
        $this->assertTrue(collect($item['alertas'])->contains(fn (array $a): bool => $a['nivel'] === 'aviso' && $a['campo'] === 'cfop'));
    }

    public function test_aponta_forma_de_pagamento_sem_codigo_e_total_divergente(): void
    {
        $opcao = OpcoesPagamento::create(['opcaopag_nome' => 'Sem código', 'opcaopag_desc_nfe' => null]);
        $venda = $this->venda($this->produto(), 'cash', 30.00);
        PagamentosVenda::create([
            'pg_venda_venda_id' => $venda->id,
            'pg_venda_opcaopagamento_id' => $opcao->id,
            'pg_venda_valor_pagamento' => 10.00,
            'pg_venda_valor_pago_pelo_cliente' => 10.00,
        ]);
        $venda->update(['venda_valor_pago' => 50.00]);

        $conferencia = app(ConferenciaFiscalVendaService::class)->montar($venda->fresh());

        $semCodigo = collect($conferencia['pagamentos'])->firstWhere('forma', 'Sem código');
        $this->assertSame('erro', $semCodigo['alertas'][0]['nivel']);
        // 30 + 10 pagos contra nota de 50.
        $this->assertTrue(collect($conferencia['alertas_gerais'])->contains('nivel', 'erro'));
    }

    public function test_pagina_exige_permissao_de_emitir_nfe(): void
    {
        $venda = $this->venda($this->produto(['produto_codigo_NCM' => null]));

        $this->actingAs(User::factory()->create(['name_first' => 'Operador']))
            ->get(route('venda.conferencia_fiscal', ['id' => $venda->id]))
            ->assertForbidden();

        $this->actingAs(User::factory()->admin()->create(['name_first' => 'Admin']))
            ->get(route('venda.conferencia_fiscal', ['id' => $venda->id]))
            ->assertOk()
            ->assertSee('Conferência fiscal da venda nº '.$venda->id)
            ->assertSee('NCM não informado.');
    }

    public function test_fragmento_para_a_linha_da_tabela_traz_so_o_corpo(): void
    {
        $venda = $this->venda($this->produto(['produto_CFOP' => '6102']));

        $resposta = $this->actingAs(User::factory()->admin()->create(['name_first' => 'Admin']))
            ->get(route('venda.conferencia_fiscal', ['id' => $venda->id, 'fragmento' => 1]))
            ->assertOk()
            ->assertSee('class="conf-fiscal"', false)
            ->assertSee('não é de saída interna');

        $this->assertStringNotContainsString('<html', $resposta->getContent());
    }

    public function test_base_de_icms_em_csosn_sem_base_e_apontada(): void
    {
        // "000" é CST do regime normal: o item vai com base de ICMS, que só o CSOSN 900 tem.
        $produto = $this->produto(['produto_CSOSN' => '000', 'produto_valor_percentual_icms' => 19]);

        $conferencia = app(ConferenciaFiscalVendaService::class)->montar($this->venda($produto));
        $item = $conferencia['itens'][0];

        $this->assertEqualsWithDelta(50.0, $item['icms_base'], 0.001);
        $this->assertContains('icms_base', $item['campos_com_erro']);
        $this->assertTrue(collect($item['alertas'])->contains(fn (array $a): bool => $a['campo'] === 'icms_base' && str_contains($a['mensagem'], 'Total da BC ICMS')));
        $this->assertTrue(collect($item['alertas'])->contains(fn (array $a): bool => $a['campo'] === 'csosn' && str_contains($a['mensagem'], 'CST do regime normal')));
        $this->assertEqualsWithDelta(50.0, $conferencia['totais']['icms_base'], 0.001);
    }

    public function test_csosn_900_com_icms_coerente_nao_tem_alerta_de_icms(): void
    {
        $produto = $this->produto(['produto_CSOSN' => '900', 'produto_valor_percentual_icms' => 19]);
        $venda = $this->venda($produto);
        $venda->itensVenda()->update(['item_venda_valor_icms' => 9.50]);

        $item = app(ConferenciaFiscalVendaService::class)->montar($venda->fresh())['itens'][0];

        $this->assertSame([], collect($item['alertas'])->whereIn('campo', ['icms_base', 'icms_valor'])->all());
        $this->assertEqualsWithDelta(9.50, $item['icms_valor'], 0.001);
    }
}

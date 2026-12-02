<?php

namespace Tests\Feature;

use App\Enums\ProdutoTipoEnum;
use App\Models\Categoria;
use App\Models\Empresa;
use App\Models\ItensVenda;
use App\Models\Maquininha;
use App\Models\NfEmissao;
use App\Models\OpcoesPagamento;
use App\Models\PagamentosVenda;
use App\Models\Produto;
use App\Models\User;
use App\Models\Venda;
use App\Services\Nfe\NfNumeracaoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Reemissão em lote das NFC-e rejeitadas (rejeição 392 do Pix na maquininha Stone). */
class NfceReemitirRejeitadasTest extends TestCase
{
    use RefreshDatabase;

    private const URL_EMISSAO = 'api.nfse.io/v2/companies/company-teste/consumerinvoices';

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->admin()->create(['name_first' => 'Ana', 'name' => 'Ana']));
        Empresa::create([
            'empresa_razao_social' => 'Pizzaria Teste LTDA',
            'empresa_cnpj' => '11222333000181',
            'empresa_api_nfeio_company_id' => 'company-teste',
            'empresa_api_nfeio_apikey' => 'chave-teste',
        ]);
        Http::preventStrayRequests();
    }

    /** Venda finalizada cuja NFC-e foi rejeitada, paga com Pix (integrado ou não). */
    private function vendaRejeitada(bool $pixIntegrado = true, string $statusNota = 'Error'): Venda
    {
        $categoria = Categoria::firstOrCreate(['categoria_nome' => 'Geral']);
        $produto = Produto::firstOrCreate(['produto_descricao' => 'Calabresa'], ['produto_categoria_id' => $categoria->id, 'produto_tipo' => ProdutoTipoEnum::PRODUZIDO->value, 'produto_preco_venda' => 40, 'produto_codigo_NCM' => '19059090', 'produto_CFOP' => '5102', 'produto_CSOSN' => '102', 'produto_unidade_comercial' => 'UN']);
        $pix = OpcoesPagamento::firstOrCreate(['opcaopag_nome' => 'Pix QRCode'], ['opcaopag_desc_nfe' => 'InstantPayment', 'opcaopag_tipo_taxa' => 'N/A', 'opcaopag_valor_percentual_taxa' => 0]);
        $stone = Maquininha::firstOrCreate(['nome' => 'Sunmi'], ['operadora' => 'stone']);

        $venda = Venda::create([
            'venda_status' => 'FINALIZADA',
            'venda_valor_total' => 40,
            'venda_valor_pago' => 40,
            'venda_datahora_iniciada' => now()->subDays(3),
            'venda_datahora_finalizada' => now()->subDays(3),
            'venda_status_nfe' => $statusNota,
            'venda_id_nfe' => 'inv-antiga-'.uniqid(),
        ]);
        ItensVenda::create(['item_numero' => 1, 'item_venda_venda_id' => $venda->id, 'item_venda_produto_id' => $produto->id, 'item_venda_quantidade' => 1, 'item_venda_quantidade_tributavel' => 1, 'item_venda_valor_unitario' => 40, 'item_venda_valor' => 40, 'item_venda_status' => 'INSERIDO']);
        PagamentosVenda::create([
            'pg_venda_venda_id' => $venda->id,
            'pg_venda_opcaopagamento_id' => $pix->id,
            'pg_venda_tipo_integracao' => $pixIntegrado ? 'integrated' : 'notIntegrated',
            'pg_venda_maquininha_id' => $pixIntegrado ? $stone->id : null,
            'pg_venda_numero_autorizacao_cartao' => $pixIntegrado ? 'E2E123' : null,
            'pg_venda_valor_pagamento' => 40,
            'pg_venda_valor_recebido' => 40,
            'pg_venda_valor_pago_pelo_cliente' => 40,
            'pg_venda_valor_troco' => 0,
        ]);

        app(NfNumeracaoService::class)->reservarPara($venda, NfEmissao::DECISAO_AUTOMATICA)
            ->update(['status' => $statusNota, 'nfeio_id' => $venda->venda_id_nfe]);

        return $venda;
    }

    public function test_simulacao_lista_as_rejeitadas_e_nao_envia_nada(): void
    {
        Http::fake();
        $venda = $this->vendaRejeitada();

        $this->artisan('nfce:reemitir-rejeitadas')
            ->expectsOutputToContain('Simulação: nada foi enviado')
            ->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame('Error', $venda->fresh()->nfEmissaoAtual->status);
    }

    public function test_aplicar_fora_de_producao_e_recusado(): void
    {
        Http::fake();
        $this->vendaRejeitada();

        $this->artisan('nfce:reemitir-rejeitadas', ['--aplicar' => true])->assertFailed();

        Http::assertNothingSent();
    }

    public function test_aplicar_reemite_com_os_dados_do_pix_e_o_mesmo_numero(): void
    {
        $venda = $this->vendaRejeitada();
        $numero = $venda->nfEmissaoAtual->numero;
        Http::fake([
            self::URL_EMISSAO => Http::response(['id' => 'inv-nova', 'status' => 'Processing']),
            self::URL_EMISSAO.'/inv-nova' => Http::response(['status' => 'Issued']),
        ]);

        $this->artisan('nfce:reemitir-rejeitadas', ['--aplicar' => true, '--fora-de-producao' => true, '--espera' => 0])
            ->assertSuccessful();

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request['number'] === $numero
            && $request['payment'][0]['paymentDetail'][0]['card']['federalTaxNumber'] === '16501555000157'
            && $request['payment'][0]['paymentDetail'][0]['card']['integrationPaymentType'] === 'integrated');

        $venda->refresh();
        $this->assertSame('inv-nova', $venda->venda_id_nfe);
        $this->assertSame('Issued', $venda->venda_status_nfe);
        $this->assertSame(1, NfEmissao::where('venda_id', $venda->id)->count(), 'O número rejeitado é reaproveitado.');
    }

    public function test_sem_pix_integrado_so_entra_com_todas(): void
    {
        Http::fake();
        $outra = $this->vendaRejeitada(pixIntegrado: false);

        $this->artisan('nfce:reemitir-rejeitadas')
            ->expectsOutputToContain('Nenhuma NFC-e rejeitada')
            ->assertSuccessful();

        $this->artisan('nfce:reemitir-rejeitadas', ['--todas' => true])
            ->expectsOutputToContain((string) $outra->id)
            ->assertSuccessful();
    }

    public function test_nota_autorizada_nao_e_reemitida(): void
    {
        Http::fake();
        $this->vendaRejeitada(statusNota: 'Issued');

        $this->artisan('nfce:reemitir-rejeitadas', ['--aplicar' => true, '--fora-de-producao' => true, '--espera' => 0])
            ->expectsOutputToContain('Nenhuma NFC-e rejeitada')
            ->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_limite_por_rodada(): void
    {
        $primeira = $this->vendaRejeitada();
        $segunda = $this->vendaRejeitada();
        Http::fake([
            self::URL_EMISSAO => Http::response(['id' => 'inv-x', 'status' => 'Processing']),
            self::URL_EMISSAO.'/*' => Http::response(['status' => 'Processing']),
        ]);

        $this->artisan('nfce:reemitir-rejeitadas', ['--aplicar' => true, '--fora-de-producao' => true, '--espera' => 0, '--limite' => 1])
            ->assertSuccessful();

        $this->assertSame('Processing', $primeira->fresh()->nfEmissaoAtual->status);
        $this->assertSame('Error', $segunda->fresh()->nfEmissaoAtual->status);
    }
}

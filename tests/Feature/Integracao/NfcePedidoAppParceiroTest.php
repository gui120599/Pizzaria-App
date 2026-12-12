<?php

namespace Tests\Feature\Integracao;

use App\Enums\PedidoOrigemEnum;
use App\Enums\ProdutoTipoEnum;
use App\Exceptions\NfeIoException;
use App\Filament\Resources\Vendas\Pages\ListVendas;
use App\Models\Categoria;
use App\Models\Empresa;
use App\Models\ItensPedido;
use App\Models\ItensVenda;
use App\Models\NfEmissao;
use App\Models\OpcoesPagamento;
use App\Models\PagamentosVenda;
use App\Models\Pedido;
use App\Models\Produto;
use App\Models\User;
use App\Models\Venda;
use App\Services\Nfe\EmissaoNfeAutomaticaService;
use App\Services\Nfe\ReenvioNfeService;
use App\Services\NfeIoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Guarda de código da NFC-e: o ERP nunca emite nota de venda com pedido de
 * app de delivery (a nota é do app), nem pelo reenvio manual, nem pelo
 * automático, nem pelo envio em lote, nem chamando a NFe.io direto.
 */
class NfcePedidoAppParceiroTest extends TestCase
{
    use RefreshDatabase;

    private const URL_EMISSAO = 'api.nfse.io/v2/companies/company-teste/consumerinvoices';

    private Produto $produto;

    private OpcoesPagamento $pix;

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

        $categoria = Categoria::create(['categoria_nome' => 'Geral']);
        $this->produto = Produto::create(['produto_descricao' => 'Calabresa', 'produto_categoria_id' => $categoria->id, 'produto_tipo' => ProdutoTipoEnum::PRODUZIDO->value, 'produto_preco_venda' => 40, 'produto_codigo_NCM' => '19059090', 'produto_CFOP' => '5102', 'produto_CSOSN' => '102', 'produto_unidade_comercial' => 'UN']);
        $this->pix = OpcoesPagamento::create(['opcaopag_nome' => 'Pix', 'opcaopag_desc_nfe' => 'InstantPayment', 'opcaopag_envio_automatico_nfe' => true]);
    }

    /** Venda finalizada, paga no Pix (forma com NFC-e automática), sem nota. */
    private function venda(): Venda
    {
        $venda = Venda::create([
            'venda_status' => 'FINALIZADA',
            'venda_valor_itens' => 40,
            'venda_valor_total' => 40,
            'venda_valor_pago' => 40,
            'venda_datahora_iniciada' => now()->subHour(),
            'venda_datahora_finalizada' => now()->subMinutes(30),
        ]);
        ItensVenda::create(['item_numero' => 1, 'item_venda_venda_id' => $venda->id, 'item_venda_produto_id' => $this->produto->id, 'item_venda_quantidade' => 1, 'item_venda_quantidade_tributavel' => 1, 'item_venda_valor_unitario' => 40, 'item_venda_valor' => 40, 'item_venda_status' => 'INSERIDO']);
        PagamentosVenda::create(['pg_venda_venda_id' => $venda->id, 'pg_venda_opcaopagamento_id' => $this->pix->id, 'pg_venda_valor_pagamento' => 40, 'pg_venda_valor_pago_pelo_cliente' => 40, 'pg_venda_valor_troco' => 0]);

        return $venda;
    }

    /**
     * @param  bool  $soPelosItens  liga só pelos itens (lançados no caixa, antes de finalizar), sem pedido_venda_id
     */
    private function vendaDeApp(bool $soPelosItens = false): Venda
    {
        $venda = $this->venda();
        $pedido = Pedido::create([
            'pedido_status' => 'FINALIZADO',
            'pedido_origem' => PedidoOrigemEnum::APP_PARCEIRO,
            'pedido_venda_id' => $soPelosItens ? null : $venda->id,
        ]);
        ItensPedido::create([
            'item_pedido_pedido_id' => $pedido->id,
            'item_pedido_produto_id' => $this->produto->id,
            'item_pedido_venda_id' => $soPelosItens ? $venda->id : null,
            'item_pedido_quantidade' => 1,
            'item_pedido_valor_unitario' => 40,
            'item_pedido_valor' => 40,
            'item_pedido_desconto' => 0,
            'item_pedido_valor_adicionais' => 0,
            'item_pedido_status' => 'INSERIDO',
        ]);

        return $venda;
    }

    public function test_venda_reconhece_pedido_de_app_pelas_duas_ligacoes_e_mesmo_com_pedido_excluido(): void
    {
        $pedidoInteiro = $this->vendaDeApp();
        $peloItem = $this->vendaDeApp(soPelosItens: true);
        $normal = $this->venda();
        Pedido::create(['pedido_status' => 'FINALIZADO', 'pedido_origem' => PedidoOrigemEnum::ATENDENTE, 'pedido_venda_id' => $normal->id]);

        $this->assertTrue($pedidoInteiro->temPedidoDeAppParceiro());
        $this->assertTrue($peloItem->temPedidoDeAppParceiro());
        $this->assertFalse($normal->temPedidoDeAppParceiro());

        Pedido::where('pedido_venda_id', $pedidoInteiro->id)->first()->delete();
        $this->assertTrue($pedidoInteiro->temPedidoDeAppParceiro());
    }

    public function test_reenvio_manual_recusa_venda_de_app(): void
    {
        Http::preventStrayRequests();
        $venda = $this->vendaDeApp();
        $reenvio = app(ReenvioNfeService::class);

        $this->assertSame('Venda de pedido de app de delivery: a nota é do app, o ERP não emite.', $reenvio->motivoBloqueio($venda));
        $this->assertNull($reenvio->motivoBloqueio($this->venda()));

        $this->expectException(NfeIoException::class);
        $reenvio->reenviar($venda);
    }

    public function test_emissao_automatica_nao_sai_para_venda_de_app_mesmo_paga_em_forma_com_envio_automatico(): void
    {
        $emissao = app(EmissaoNfeAutomaticaService::class);

        $this->assertFalse($emissao->deveEmitir($this->vendaDeApp(soPelosItens: true)));
        $this->assertStringContainsString('app de delivery', (string) $emissao->motivoNaoEmitir($this->vendaDeApp()));
        $this->assertTrue($emissao->deveEmitir($this->venda()));
    }

    /** NfeVendaController, o "Reemitir" do relatório da sessão e o job chegam todos aqui. */
    public function test_nfe_io_service_recusa_venda_de_app_sem_chamar_a_nfe_io_nem_reservar_numero(): void
    {
        Http::preventStrayRequests();
        $venda = $this->vendaDeApp();

        try {
            app(NfeIoService::class)->emitir($venda);
            $this->fail('Era para recusar a venda de app.');
        } catch (NfeIoException $e) {
            $this->assertSame(Venda::MOTIVO_SEM_NFE_APP_PARCEIRO, $e->getMessage());
        }

        $this->assertFalse(NfEmissao::where('venda_id', $venda->id)->exists());
        Http::assertNothingSent();
    }

    public function test_envio_em_lote_pula_a_venda_de_app_e_envia_a_normal(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            self::URL_EMISSAO => Http::response(['id' => 'inv-ok', 'status' => 'Processing']),
            self::URL_EMISSAO.'/inv-ok' => Http::response(['status' => 'Processing']),
        ]);
        $deApp = $this->vendaDeApp();
        $normal = $this->venda();

        Livewire::test(ListVendas::class)
            ->assertTableActionHidden('enviarNfe', $deApp)
            ->callTableBulkAction('enviarNfeEmLote', [$deApp, $normal]);

        $this->assertNull($deApp->fresh()->venda_id_nfe);
        $this->assertFalse(NfEmissao::where('venda_id', $deApp->id)->exists());
        $this->assertSame('inv-ok', $normal->fresh()->venda_id_nfe);
        Http::assertSentCount(2);
    }
}

<?php

namespace Tests\Feature;

use App\Enums\CanalPromocaoDescontoEnum;
use App\Enums\ProdutoTipoEnum;
use App\Filament\Pages\OperarVenda;
use App\Models\Caixa;
use App\Models\Categoria;
use App\Models\ItensPedido;
use App\Models\ItensVenda;
use App\Models\OpcoesPagamento;
use App\Models\Pedido;
use App\Models\Produto;
use App\Models\PromocaoDescontoPedido;
use App\Models\SessaoCaixa;
use App\Models\User;
use App\Models\Venda;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * PDV (venda direta no caixa): o Desconto no Pedido incide só nas linhas
 * avulsas, rastreado em item_venda_desconto_promo_pedido dentro do desconto
 * da linha (que vai para a NFC-e).
 */
class OperarVendaDescontoPedidoTest extends TestCase
{
    use RefreshDatabase;

    private Produto $produto;

    private Venda $venda;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->admin()->create(['name_first' => 'Admin']);
        $this->actingAs($user);

        $sessaoCaixa = SessaoCaixa::create([
            'sessaocaixa_caixa_id' => Caixa::create(['caixa_nome' => 'Caixa 1'])->id,
            'sessaocaixa_status' => 'ABERTA',
            'sessaocaixa_data_hora_abertura' => now(),
            'sessaocaixa_saldo_inicial' => 0,
            'sessaocaixa_user_id' => $user->id,
        ]);

        $this->produto = Produto::create([
            'produto_descricao' => 'Pizza Calabresa',
            'produto_categoria_id' => Categoria::create(['categoria_nome' => 'Pizzas'])->id,
            'produto_tipo' => ProdutoTipoEnum::PRODUZIDO->value,
            'produto_preco_venda' => 50.00,
            'produto_valor_percentual_icms' => 10,
        ]);

        $this->venda = Venda::create(['venda_status' => 'INICIADA', 'venda_sessao_caixa_id' => $sessaoCaixa->id]);
    }

    private function pdv(): Testable
    {
        return Livewire::test(OperarVenda::class, ['venda' => $this->venda]);
    }

    private function linha(): ItensVenda
    {
        return ItensVenda::where('item_venda_venda_id', $this->venda->id)->sole();
    }

    public function test_produto_avulso_ganha_o_desconto_que_acompanha_a_quantidade(): void
    {
        PromocaoDescontoPedido::factory()->percentual(10)->create();

        $pdv = $this->pdv()->call('adicionarProdutoAvulso', $this->produto->id);

        $linha = $this->linha();
        $this->assertSame('5.00', $linha->item_venda_desconto_promo_pedido);
        $this->assertSame('5.00', $linha->item_venda_desconto);
        $this->assertSame('45.00', $linha->item_venda_valor);
        $this->assertSame(4.5, round((float) $linha->item_venda_valor_icms, 2));

        $pdv->call('atualizarQtdItem', $linha->id, 3);

        $linha = $this->linha();
        $this->assertSame('15.00', $linha->item_venda_desconto_promo_pedido);
        $this->assertSame('15.00', $linha->item_venda_desconto);
        $this->assertSame('135.00', $linha->item_venda_valor);
        $this->assertSame('135.00', $this->venda->fresh()->venda_valor_total);
    }

    public function test_canal_pdv_desmarcado_nao_da_desconto(): void
    {
        PromocaoDescontoPedido::factory()->nosCanais(CanalPromocaoDescontoEnum::CARDAPIO)->create();

        $this->pdv()->call('adicionarProdutoAvulso', $this->produto->id);

        $this->assertSame('0.00', $this->linha()->item_venda_desconto_promo_pedido);
        $this->assertSame('50.00', $this->linha()->item_venda_valor);
    }

    public function test_linha_vinda_de_pedido_nao_recebe_o_desconto_do_pdv(): void
    {
        PromocaoDescontoPedido::factory()->percentual(10)->create();
        $pedido = Pedido::create(['pedido_status' => 'ENTREGUE']);
        $linha = ItensVenda::create([
            'item_numero' => 1,
            'item_venda_venda_id' => $this->venda->id,
            'item_venda_produto_id' => $this->produto->id,
            'item_venda_quantidade' => 1,
            'item_venda_quantidade_tributavel' => 1,
            'item_venda_valor_unitario' => 50,
            'item_venda_desconto' => 0,
            'item_venda_valor' => 50,
            'item_venda_valor_base_calculo' => 50,
            'item_venda_status' => 'INSERIDO',
        ]);
        ItensPedido::create([
            'item_pedido_pedido_id' => $pedido->id,
            'item_pedido_produto_id' => $this->produto->id,
            'item_pedido_quantidade' => 1,
            'item_pedido_valor_unitario' => 50,
            'item_pedido_valor' => 50,
            'item_pedido_status' => 'INSERIDO',
            'item_pedido_venda_id' => $this->venda->id,
            'item_pedido_item_venda_id' => $linha->id,
        ]);

        $this->pdv()->call('adicionarProdutoAvulso', $this->produto->id);

        $this->assertSame('0.00', $linha->fresh()->item_venda_desconto_promo_pedido);
        $avulsa = ItensVenda::where('item_venda_venda_id', $this->venda->id)->whereKeyNot($linha->id)->sole();
        $this->assertSame('5.00', $avulsa->item_venda_desconto_promo_pedido);
    }

    public function test_forma_nao_aceita_tira_o_desconto_ao_registrar_o_pagamento(): void
    {
        $pix = OpcoesPagamento::create(['opcaopag_nome' => 'Pix', 'opcaopag_desc_nfe' => 'InstantPayment']);
        $cartao = OpcoesPagamento::create(['opcaopag_nome' => 'Crédito', 'opcaopag_desc_nfe' => 'creditCard']);
        PromocaoDescontoPedido::factory()->percentual(10)->create()->opcoesPagamento()->attach($pix->id);

        $pdv = $this->pdv()->call('adicionarProdutoAvulso', $this->produto->id);
        $this->assertSame('45.00', $this->venda->fresh()->venda_valor_total);

        $pdv->call('abrirModalPagamento')
            ->set('opcaoPagamentoSelecionadaId', $cartao->id)
            ->assertSet('valorPagamento', 50.0)
            ->call('registrarPagamento')
            ->assertHasNoErrors();

        $this->assertSame('0.00', $this->linha()->item_venda_desconto_promo_pedido);
        $this->assertSame('50.00', $this->venda->fresh()->venda_valor_total);
        $this->assertNull($this->venda->fresh()->venda_promocao_desconto_id);
    }

    public function test_desconto_percentual_manual_soma_por_cima_e_desfaz_sem_mexer_no_automatico(): void
    {
        PromocaoDescontoPedido::factory()->percentual(10)->create();

        $pdv = $this->pdv()->call('adicionarProdutoAvulso', $this->produto->id)
            ->call('aplicarDescontoPercentual', 20);

        // Manual: 20% de 50 = 10; automático: 10% dos 40 que sobraram = 4.
        $linha = $this->linha();
        $this->assertSame('4.00', $linha->item_venda_desconto_promo_pedido);
        $this->assertSame('14.00', $linha->item_venda_desconto);
        $this->assertSame('36.00', $linha->item_venda_valor);

        $pdv->call('desfazerDescontoPercentual');

        $linha = $this->linha();
        $this->assertSame('5.00', $linha->item_venda_desconto_promo_pedido);
        $this->assertSame('5.00', $linha->item_venda_desconto);
        $this->assertSame('45.00', $linha->item_venda_valor);
    }
}

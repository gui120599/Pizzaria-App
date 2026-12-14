<?php

namespace Tests\Feature;

use App\Enums\CanalPromocaoDescontoEnum;
use App\Enums\ProdutoTipoEnum;
use App\Filament\Pages\AtenderPedido;
use App\Livewire\PedidoProdutoSelector;
use App\Models\Categoria;
use App\Models\ItensPedido;
use App\Models\OpcoesEntregas;
use App\Models\OpcoesPagamento;
use App\Models\PagamentosPedido;
use App\Models\Pedido;
use App\Models\Produto;
use App\Models\PromocaoDescontoPedido;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/** Desconto no Pedido no Atender Pedido: prévia, gravação e forma de pagamento não aceita. */
class AtenderPedidoDescontoPedidoTest extends TestCase
{
    use RefreshDatabase;

    private Produto $pizza;

    private OpcoesEntregas $retirada;

    private OpcoesPagamento $pix;

    private OpcoesPagamento $cartao;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->admin()->create(['name_first' => 'Admin']));

        $this->pizza = Produto::create([
            'produto_descricao' => 'Calabresa',
            'produto_categoria_id' => Categoria::create(['categoria_nome' => 'Pizzas'])->id,
            'produto_tipo' => ProdutoTipoEnum::PRODUZIDO->value,
            'produto_preco_venda' => 100.00,
        ]);
        $this->retirada = OpcoesEntregas::create(['opcaoentrega_nome' => 'Retirada na loja', 'opcaoentrega_valor_frete' => 0, 'opcaoentrega_min_valor_frete' => 0]);
        $this->pix = OpcoesPagamento::create(['opcaopag_nome' => 'Pix', 'opcaopag_desc_nfe' => 'InstantPayment']);
        $this->cartao = OpcoesPagamento::create(['opcaopag_nome' => 'Crédito', 'opcaopag_desc_nfe' => 'creditCard']);
    }

    private function itemDaPrevia(): array
    {
        return Livewire::test(PedidoProdutoSelector::class)
            ->call('selecionarProduto', $this->pizza->id)
            ->call('confirmarItem')
            ->get('itens')[0];
    }

    private function salvar(OpcoesPagamento $forma, string $valor): Testable
    {
        return Livewire::test(AtenderPedido::class)
            ->set('itensCarrinho', [$this->itemDaPrevia()])
            ->set('clienteData', ['semCliente' => true])
            ->set('entregaPagamentoData', [
                'opcaoEntregaId' => $this->retirada->id,
                'pagamentos' => [['opcaoPagamentoId' => $forma->id, 'valor' => $valor, 'trocoPara' => null]],
            ])
            ->call('save');
    }

    public function test_pedido_novo_mostra_a_previa_e_grava_o_desconto(): void
    {
        $promocao = PromocaoDescontoPedido::factory()->create();

        Livewire::test(AtenderPedido::class)
            ->set('itensCarrinho', [$this->itemDaPrevia()])
            ->assertSet('totalPreview', 95.0);

        $this->salvar($this->pix, '95,00')->assertHasNoErrors();

        $pedido = Pedido::sole();
        $this->assertSame($promocao->id, $pedido->pedido_promocao_desconto_id);
        $this->assertSame('95.00', $pedido->pedido_valor_total);
        $this->assertSame('5.00', ItensPedido::sole()->item_pedido_desconto_promo_pedido);
    }

    public function test_canal_atendente_desmarcado_nao_da_desconto(): void
    {
        PromocaoDescontoPedido::factory()->nosCanais(CanalPromocaoDescontoEnum::CARDAPIO)->create();

        $this->salvar($this->pix, '100,00')->assertHasNoErrors();

        $this->assertSame('100.00', Pedido::sole()->pedido_valor_total);
    }

    public function test_forma_nao_aceita_pede_confirmacao_e_nao_grava(): void
    {
        PromocaoDescontoPedido::factory()->create()->opcoesPagamento()->attach($this->pix->id);

        $this->salvar($this->cartao, '95,00')
            ->assertActionMounted('confirmarSemDescontoPedido');

        $this->assertSame(0, Pedido::count());
    }

    public function test_forma_nao_aceita_confirmada_grava_sem_o_desconto_e_ajusta_o_pagamento(): void
    {
        PromocaoDescontoPedido::factory()->create()->opcoesPagamento()->attach($this->pix->id);

        $this->salvar($this->cartao, '95,00')
            ->callMountedAction()
            ->assertHasNoErrors();

        $pedido = Pedido::sole();
        $this->assertNull($pedido->pedido_promocao_desconto_id);
        $this->assertSame('100.00', $pedido->pedido_valor_total);
        $this->assertSame(100.0, (float) PagamentosPedido::sole()->pg_pedido_valor);
    }
}

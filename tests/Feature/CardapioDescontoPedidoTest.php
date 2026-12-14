<?php

namespace Tests\Feature;

use App\Enums\CanalPromocaoDescontoEnum;
use App\Enums\ModoCupomEnum;
use App\Enums\ProdutoTipoEnum;
use App\Enums\TipoDescontoEnum;
use App\Models\Categoria;
use App\Models\Cupom;
use App\Models\HorarioFuncionamento;
use App\Models\ItensPedido;
use App\Models\OpcoesEntregas;
use App\Models\OpcoesPagamento;
use App\Models\Pedido;
use App\Models\Produto;
use App\Models\PromocaoDescontoPedido;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Desconto no Pedido no cardápio web: prévia da sacola, checkout e cupom. */
class CardapioDescontoPedidoTest extends TestCase
{
    use RefreshDatabase;

    private Produto $pizza;

    private OpcoesEntregas $retirada;

    protected function setUp(): void
    {
        parent::setUp();

        HorarioFuncionamento::create([
            'horario_dia_semana' => now()->dayOfWeek,
            'horario_ativo' => true,
            'horario_abertura' => '00:00:00',
            'horario_fechamento' => '23:59:59',
        ]);

        $this->pizza = Produto::create([
            'produto_descricao' => 'Calabresa',
            'produto_categoria_id' => Categoria::create(['categoria_nome' => 'Pizzas', 'categoria_cardapio' => true])->id,
            'produto_tipo' => ProdutoTipoEnum::PRODUZIDO->value,
            'produto_preco_venda' => 100.00,
            'produto_cardapio' => true,
        ]);

        $this->retirada = OpcoesEntregas::create([
            'opcaoentrega_nome' => 'Retirada',
            'opcaoentrega_valor_frete' => 0,
            'opcaoentrega_min_valor_frete' => 0,
        ]);
    }

    private function checkout(array $extra = []): TestResponse
    {
        return $this->postJson(route('cardapio.checkout'), array_merge([
            'nome' => 'Cliente Teste',
            'telefone' => '11999998888',
            'opcao_entrega_id' => $this->retirada->id,
            'pagamento_nome' => 'Dinheiro',
            'itens' => [['id' => $this->pizza->id, 'qty' => 1]],
        ], $extra));
    }

    private function cupom10(): Cupom
    {
        return Cupom::create([
            'cupom_codigo' => 'DESC10',
            'cupom_tipo_desconto' => TipoDescontoEnum::PERCENTUAL->value,
            'cupom_valor_desconto' => 10,
            'cupom_ativo' => true,
        ]);
    }

    public function test_checkout_grava_o_vinculo_e_o_total_com_o_desconto(): void
    {
        $promocao = PromocaoDescontoPedido::factory()->create();

        $this->checkout()
            ->assertOk()
            ->assertJsonPath('valor_desconto_promocao', 5)
            ->assertJsonPath('promocao_desconto_nome', $promocao->pdp_nome);

        $pedido = Pedido::sole();
        $this->assertSame($promocao->id, $pedido->pedido_promocao_desconto_id);
        $this->assertSame('5.00', $pedido->pedido_valor_desconto_promocao);
        $this->assertSame('95.00', $pedido->pedido_valor_total);
        $this->assertSame('5.00', ItensPedido::sole()->item_pedido_desconto_promo_pedido);
    }

    public function test_checkout_com_forma_nao_aceita_sai_sem_o_desconto(): void
    {
        $pix = OpcoesPagamento::create(['opcaopag_nome' => 'Pix', 'opcaopag_desc_nfe' => 'InstantPayment']);
        $cartao = OpcoesPagamento::create(['opcaopag_nome' => 'Crédito', 'opcaopag_desc_nfe' => 'creditCard']);
        PromocaoDescontoPedido::factory()->create()->opcoesPagamento()->attach($pix->id);

        $this->checkout(['opcao_pagamento_id' => $cartao->id, 'pagamento_nome' => 'Crédito'])->assertOk();

        $pedido = Pedido::sole();
        $this->assertNull($pedido->pedido_promocao_desconto_id);
        $this->assertSame('100.00', $pedido->pedido_valor_total);
    }

    public function test_canal_cardapio_desmarcado_nao_da_desconto(): void
    {
        PromocaoDescontoPedido::factory()->nosCanais(CanalPromocaoDescontoEnum::ATENDENTE)->create();

        $this->checkout()->assertOk();

        $this->assertSame('100.00', Pedido::sole()->pedido_valor_total);
    }

    public function test_previa_da_sacola_traz_o_desconto_e_quanto_falta_para_o_minimo(): void
    {
        PromocaoDescontoPedido::factory()->create(['pdp_valor_minimo_pedido' => 150]);

        $this->postJson(route('cardapio.carrinho.precificar'), ['itens' => [['id' => $this->pizza->id, 'qty' => 1]]])
            ->assertOk()
            ->assertJsonPath('desconto_pedido.valor', 0)
            ->assertJsonPath('desconto_pedido.falta_para_minimo', 50);

        $this->postJson(route('cardapio.carrinho.precificar'), ['itens' => [['id' => $this->pizza->id, 'qty' => 2]]])
            ->assertOk()
            ->assertJsonPath('desconto_pedido.valor', 10);
    }

    public function test_cupom_que_substitui_tira_o_desconto_automatico(): void
    {
        PromocaoDescontoPedido::factory()->create(['pdp_modo_cupom' => ModoCupomEnum::SUBSTITUI]);
        $this->cupom10();

        $this->checkout(['codigo_cupom' => 'DESC10'])->assertOk();

        $pedido = Pedido::sole();
        $this->assertSame('0.00', $pedido->pedido_valor_desconto_promocao);
        $this->assertSame('10.00', $pedido->pedido_valor_desconto_cupom);
        $this->assertSame('90.00', $pedido->pedido_valor_total);
    }

    public function test_vale_o_maior_recusa_cupom_menor_e_nao_consome_o_cupom(): void
    {
        PromocaoDescontoPedido::factory()->percentual(15)->create(['pdp_modo_cupom' => ModoCupomEnum::MAIOR]);
        $this->cupom10();

        $this->checkout(['codigo_cupom' => 'DESC10'])
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $mensagem): bool => str_contains($mensagem, 'já dá um desconto maior'));

        // O uso do cupom é contado pelos pedidos: sem pedido, nada consumido.
        $this->assertSame(0, Pedido::count());
    }
}

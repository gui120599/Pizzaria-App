<?php

namespace Tests\Feature\Integracao;

use App\Enums\PedidoOrigemEnum;
use App\Enums\ProdutoTipoEnum;
use App\Http\Controllers\ItensVendaController;
use App\Models\Categoria;
use App\Models\ItensPedido;
use App\Models\ItensVenda;
use App\Models\Pedido;
use App\Models\Produto;
use App\Models\User;
use App\Models\Venda;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * D28 nas rotas legadas do PDV: o pedido de app de delivery não é lançado
 * numa venda do caixa (a venda dele nasce no "Retirado", com a forma do
 * canal e sem NFC-e).
 */
class PdvLegadoPedidoAppTest extends TestCase
{
    use RefreshDatabase;

    private Produto $produto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->admin()->create(['name_first' => 'Admin']));

        $this->produto = Produto::create([
            'produto_descricao' => 'Calabresa',
            'produto_categoria_id' => Categoria::create(['categoria_nome' => 'Pizzas'])->id,
            'produto_tipo' => ProdutoTipoEnum::PRODUZIDO->value,
            'produto_preco_venda' => 55.00,
        ]);
    }

    private function itemDePedido(PedidoOrigemEnum $origem): ItensPedido
    {
        $pedido = Pedido::create(['pedido_status' => 'PRONTO', 'pedido_origem' => $origem]);

        return ItensPedido::create([
            'item_pedido_pedido_id' => $pedido->id,
            'item_pedido_produto_id' => $this->produto->id,
            'item_pedido_quantidade' => 1,
            'item_pedido_valor_unitario' => 55.00,
            'item_pedido_valor_adicionais' => 0,
            'item_pedido_valor' => 55.00,
            'item_pedido_desconto' => 0,
            'item_pedido_status' => 'INSERIDO',
        ]);
    }

    public function test_add_pedido_recusa_pedido_de_app_e_nao_mexe_na_venda(): void
    {
        $item = $this->itemDePedido(PedidoOrigemEnum::APP_PARCEIRO);
        $venda = Venda::create(['venda_status' => 'INICIADA']);

        $this->post(route('item_venda.add_item_pedido'), ['pedido_id' => $item->item_pedido_pedido_id, 'venda_id' => $venda->id])
            ->assertStatus(422)
            ->assertJson(['error' => ItensVendaController::ERRO_PEDIDO_APP_PARCEIRO]);

        $this->assertFalse(ItensVenda::where('item_venda_venda_id', $venda->id)->exists());
        $this->assertNull($item->fresh()->item_pedido_venda_id);
    }

    public function test_add_pedido_continua_lancando_pedido_do_balcao(): void
    {
        $item = $this->itemDePedido(PedidoOrigemEnum::ATENDENTE);
        $venda = Venda::create(['venda_status' => 'INICIADA']);

        $this->post(route('item_venda.add_item_pedido'), ['pedido_id' => $item->item_pedido_pedido_id, 'venda_id' => $venda->id])
            ->assertOk();

        $this->assertTrue(ItensVenda::where('item_venda_venda_id', $venda->id)->exists());
        $this->assertSame($venda->id, $item->fresh()->item_pedido_venda_id);
    }

    public function test_add_por_selecao_pula_item_de_pedido_de_app(): void
    {
        $doApp = $this->itemDePedido(PedidoOrigemEnum::APP_PARCEIRO);
        $doBalcao = $this->itemDePedido(PedidoOrigemEnum::ATENDENTE);
        $venda = Venda::create(['venda_status' => 'INICIADA']);

        $this->post(route('item_venda.add_por_selecao'), ['item_ids' => [$doApp->id, $doBalcao->id], 'venda_id' => $venda->id])
            ->assertOk()
            ->assertJsonPath('cobrados', [$doBalcao->id]);

        $this->assertNull($doApp->fresh()->item_pedido_venda_id);
        $this->assertSame($venda->id, $doBalcao->fresh()->item_pedido_venda_id);
    }
}

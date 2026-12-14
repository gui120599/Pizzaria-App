<?php

namespace Tests\Feature;

use App\Enums\CanalPromocaoDescontoEnum;
use App\Enums\ProdutoTipoEnum;
use App\Livewire\PedidoProdutoSelector;
use App\Models\Categoria;
use App\Models\ItensPedido;
use App\Models\Mesa;
use App\Models\OpcoesEntregas;
use App\Models\OpcoesPagamento;
use App\Models\Pedido;
use App\Models\Produto;
use App\Models\PromocaoDescontoPedido;
use App\Models\User;
use App\Services\Garcom\AtendimentoMesaService;
use App\Services\Garcom\RetiradaService;
use App\Services\SessaoMesaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/** Desconto no Pedido no Painel do Garçom: retirada (no envio) e mesa (por rodada). */
class GarcomDescontoPedidoTest extends TestCase
{
    use RefreshDatabase;

    private User $garcom;

    private Produto $produto;

    private OpcoesEntregas $retirada;

    private OpcoesPagamento $pix;

    private OpcoesPagamento $cartao;

    protected function setUp(): void
    {
        parent::setUp();

        $this->garcom = User::factory()->garcom()->create(['name_first' => 'Ana']);
        $this->actingAs($this->garcom);
        $this->produto = Produto::create([
            'produto_descricao' => 'Calabresa',
            'produto_categoria_id' => Categoria::create(['categoria_nome' => 'Pizzas'])->id,
            'produto_tipo' => ProdutoTipoEnum::PRODUZIDO->value,
            'produto_preco_venda' => 50.00,
            'produto_cardapio_garcom' => true,
        ]);
        $this->retirada = OpcoesEntregas::create(['opcaoentrega_nome' => 'Retirada', 'opcaoentrega_valor_frete' => 0, 'opcaoentrega_min_valor_frete' => 0, 'opcaoentrega_requer_endereco' => false]);
        $this->pix = OpcoesPagamento::create(['opcaopag_nome' => 'Pix', 'opcaopag_desc_nfe' => 'InstantPayment']);
        $this->cartao = OpcoesPagamento::create(['opcaopag_nome' => 'Crédito', 'opcaopag_desc_nfe' => 'creditCard']);
    }

    private function item(Pedido $pedido): ItensPedido
    {
        return ItensPedido::create([
            'item_pedido_pedido_id' => $pedido->id,
            'item_pedido_produto_id' => $this->produto->id,
            'item_pedido_quantidade' => 1,
            'item_pedido_valor_unitario' => 50,
            'item_pedido_valor' => 50,
            'item_pedido_desconto' => 0,
            'item_pedido_valor_adicionais' => 0,
            'item_pedido_status' => 'INSERIDO',
        ]);
    }

    private function retiradaComItem(): Pedido
    {
        $rascunho = app(RetiradaService::class)->rascunho($this->garcom);
        $this->item($rascunho);

        return $rascunho;
    }

    private function promocaoSoPix(): PromocaoDescontoPedido
    {
        $promocao = PromocaoDescontoPedido::factory()->percentual(10)->create();
        $promocao->opcoesPagamento()->attach($this->pix->id);

        return $promocao;
    }

    public function test_lista_do_garcom_ja_mostra_o_desconto_ao_lancar_cada_item(): void
    {
        PromocaoDescontoPedido::factory()->percentual(10)->create();
        $rascunho = app(RetiradaService::class)->rascunho($this->garcom);

        $seletor = Livewire::test(PedidoProdutoSelector::class, ['pedidoId' => $rascunho->id])
            ->call('selecionarProduto', $this->produto->id)->call('confirmarItem')
            ->call('selecionarProduto', $this->produto->id)->call('confirmarItem');

        $this->assertSame([45.0, 45.0], collect($seletor->get('itens'))->pluck('valor')->all());
        $seletor->assertDispatched('itens-pedido-atualizados', fn (string $evento, array $dados): bool => (float) array_sum(array_column($dados['itens'], 'valor')) === 90.0);
    }

    public function test_retirada_com_forma_aceita_sai_com_o_desconto(): void
    {
        $promocao = $this->promocaoSoPix();
        $rascunho = $this->retiradaComItem();

        app(RetiradaService::class)->enviar($rascunho, 'João Silva', '(64) 99999-1234', $this->retirada->id, [
            ['opcaoPagamentoId' => $this->pix->id, 'valor' => '45,00', 'trocoPara' => null],
        ]);

        $pedido = $rascunho->fresh();
        $this->assertSame($promocao->id, $pedido->pedido_promocao_desconto_id);
        $this->assertSame('45.00', $pedido->pedido_valor_total);
    }

    public function test_retirada_com_forma_nao_aceita_sai_sem_o_desconto(): void
    {
        $this->promocaoSoPix();
        $rascunho = $this->retiradaComItem();

        app(RetiradaService::class)->enviar($rascunho, 'João Silva', '(64) 99999-1234', $this->retirada->id, [
            ['opcaoPagamentoId' => $this->cartao->id, 'valor' => '50,00', 'trocoPara' => null],
        ]);

        $pedido = $rascunho->fresh();
        $this->assertNull($pedido->pedido_promocao_desconto_id);
        $this->assertSame('50.00', $pedido->pedido_valor_total);
    }

    public function test_retirada_que_perdeu_o_desconto_pela_forma_explica_a_soma_recusada(): void
    {
        $this->promocaoSoPix();
        $rascunho = $this->retiradaComItem();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('vale só para Pix');

        app(RetiradaService::class)->enviar($rascunho, 'João Silva', '(64) 99999-1234', $this->retirada->id, [
            ['opcaoPagamentoId' => $this->cartao->id, 'valor' => '45,00', 'trocoPara' => null],
        ]);
    }

    public function test_rodada_da_mesa_recebe_o_desconto_com_minimo_por_rodada(): void
    {
        PromocaoDescontoPedido::factory()->percentual(10)->nosCanais(CanalPromocaoDescontoEnum::MESA)->create(['pdp_valor_minimo_pedido' => 80]);
        $mesas = app(AtendimentoMesaService::class);
        $sessao = app(SessaoMesaService::class)->abrir(Mesa::create(['mesa_nome' => 'Mesa 1', 'mesa_status' => 'LIBERADA'])->id, $this->garcom->id);

        $pequena = $mesas->rascunho($sessao, $this->garcom);
        $this->item($pequena);
        $mesas->enviarRodada($pequena);

        $grande = $mesas->rascunho($sessao, $this->garcom);
        $this->item($grande);
        $this->item($grande);
        $mesas->enviarRodada($grande);

        $this->assertSame('0.00', $pequena->fresh()->pedido_valor_desconto_promocao);
        $this->assertSame('10.00', $grande->fresh()->pedido_valor_desconto_promocao);
        $this->assertSame('90.00', $grande->fresh()->pedido_valor_total);
    }

    public function test_promocao_restrita_a_forma_nao_vale_na_mesa(): void
    {
        $this->promocaoSoPix();
        $mesas = app(AtendimentoMesaService::class);
        $sessao = app(SessaoMesaService::class)->abrir(Mesa::create(['mesa_nome' => 'Mesa 2', 'mesa_status' => 'LIBERADA'])->id, $this->garcom->id);

        $rodada = $mesas->rascunho($sessao, $this->garcom);
        $this->item($rodada);
        $mesas->enviarRodada($rodada);

        $this->assertNull($rodada->fresh()->pedido_promocao_desconto_id);
        $this->assertSame('50.00', $rodada->fresh()->pedido_valor_total);
    }
}

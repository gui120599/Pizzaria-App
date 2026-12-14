<?php

namespace Tests\Feature;

use App\Enums\CanalPromocaoDescontoEnum;
use App\Enums\ModoCupomEnum;
use App\Enums\ModoOutrasPromocoesEnum;
use App\Enums\PedidoOrigemEnum;
use App\Enums\ProdutoTipoEnum;
use App\Enums\TipoDescontoEnum;
use App\Exceptions\CupomInvalidoException;
use App\Models\Categoria;
use App\Models\Cupom;
use App\Models\ItensPedido;
use App\Models\OpcoesPagamento;
use App\Models\Pedido;
use App\Models\Produto;
use App\Models\PromocaoDescontoPedido;
use App\Services\CupomPedidoService;
use App\Services\PromocaoDescontoPedidoService;
use App\Services\TotaisPedidoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Desconto no Pedido (ex.: 5% em qualquer pedido): rateio nas linhas, regras
 * de vínculo (canal, pagamento, vigência) e convivência com cupom e outras
 * promoções.
 */
class PromocaoDescontoPedidoServiceTest extends TestCase
{
    use RefreshDatabase;

    private function servico(): PromocaoDescontoPedidoService
    {
        return app(PromocaoDescontoPedidoService::class);
    }

    private function produto(string $nome, float $preco, ?Categoria $categoria = null): Produto
    {
        return Produto::create([
            'produto_descricao' => $nome,
            'produto_categoria_id' => ($categoria ?? Categoria::firstOrCreate(['categoria_nome' => 'Diversos']))->id,
            'produto_tipo' => ProdutoTipoEnum::PRODUZIDO->value,
            'produto_preco_venda' => $preco,
            'produto_cardapio' => true,
        ]);
    }

    /**
     * @param  list<float|Produto>  $itens  valor (produto novo) ou produto (pelo preço de venda)
     */
    private function pedido(array $itens, PedidoOrigemEnum $origem = PedidoOrigemEnum::ATENDENTE): Pedido
    {
        $pedido = Pedido::create(['pedido_status' => 'ABERTO', 'pedido_origem' => $origem]);

        foreach ($itens as $i => $item) {
            $produto = $item instanceof Produto ? $item : $this->produto("Produto {$i}", $item);
            $valor = (float) $produto->produto_preco_venda;

            ItensPedido::create([
                'item_pedido_pedido_id' => $pedido->id,
                'item_pedido_produto_id' => $produto->id,
                'item_pedido_quantidade' => 1,
                'item_pedido_valor_unitario' => $valor,
                'item_pedido_valor' => $valor,
                'item_pedido_desconto' => 0,
                'item_pedido_valor_adicionais' => 0,
                'item_pedido_status' => 'INSERIDO',
            ]);
        }

        return $pedido;
    }

    private function partes(Pedido $pedido): float
    {
        return round((float) ItensPedido::where('item_pedido_pedido_id', $pedido->id)->sum('item_pedido_desconto_promo_pedido'), 2);
    }

    private function cupom(float $percentual): Cupom
    {
        return Cupom::create([
            'cupom_codigo' => 'CUPOM'.strtoupper(uniqid()),
            'cupom_tipo_desconto' => TipoDescontoEnum::PERCENTUAL->value,
            'cupom_valor_desconto' => $percentual,
        ]);
    }

    public function test_percentual_e_rateado_em_centavos_e_entra_no_total_do_pedido(): void
    {
        $pedido = $this->pedido([10.01, 20.03, 30.07]);

        $this->servico()->vincular($pedido, PromocaoDescontoPedido::factory()->percentual(5)->create());
        $totais = app(TotaisPedidoService::class)->recalcular($pedido);

        // 5% de 60,11 = 3,01 (arredondado), sem sobrar nem faltar centavo.
        $this->assertSame(3.01, $this->partes($pedido));
        $this->assertSame(3.01, $totais['desconto']);
        $this->assertSame(57.10, $totais['total']);
        $this->assertSame('3.01', $pedido->fresh()->pedido_valor_desconto_promocao);
    }

    public function test_desconto_respeita_o_teto(): void
    {
        $pedido = $this->pedido([200.00]);

        $this->servico()->vincular($pedido, PromocaoDescontoPedido::factory()->percentual(10)->create(['pdp_teto_desconto' => 15]));

        $this->assertSame(15.0, $this->partes($pedido));
    }

    public function test_pedido_abaixo_do_minimo_nao_recebe_e_informa_quanto_falta(): void
    {
        $promocao = PromocaoDescontoPedido::factory()->create(['pdp_valor_minimo_pedido' => 80]);
        $pedido = $this->pedido([30.00, 20.00]);

        $this->servico()->vincular($pedido, $promocao);
        $calculo = $this->servico()->calcular($this->servico()->linhasDoPedido($pedido->fresh()), $promocao);

        $this->assertSame(0.0, $this->partes($pedido));
        $this->assertSame(30.0, $calculo['falta_para_minimo']);
    }

    public function test_item_de_cortesia_fica_fora_da_base(): void
    {
        $pedido = $this->pedido([40.00, 60.00]);
        ItensPedido::where('item_pedido_pedido_id', $pedido->id)->orderByDesc('id')->first()
            ->update(['item_pedido_cortesia' => true, 'item_pedido_valor' => 0, 'item_pedido_desconto' => 60]);

        $this->servico()->vincular($pedido, PromocaoDescontoPedido::factory()->percentual(10)->create());

        $this->assertSame(4.0, $this->partes($pedido));
    }

    public function test_so_preco_cheio_deixa_o_item_em_promocao_fora_da_base(): void
    {
        $pedido = $this->pedido([50.00, 30.00]);
        // Preço promocional do produto: o item já vem com desconto.
        ItensPedido::where('item_pedido_pedido_id', $pedido->id)->orderByDesc('id')->first()
            ->update(['item_pedido_desconto' => 5, 'item_pedido_valor' => 25]);

        $this->servico()->vincular($pedido, PromocaoDescontoPedido::factory()->percentual(10)->create([
            'pdp_modo_outras_promocoes' => ModoOutrasPromocoesEnum::SO_PRECO_CHEIO,
        ]));

        $this->assertSame(5.0, $this->partes($pedido));
    }

    public function test_nao_aplica_com_item_em_promocao_zera_o_desconto(): void
    {
        $pedido = $this->pedido([50.00, 30.00]);
        ItensPedido::where('item_pedido_pedido_id', $pedido->id)->orderByDesc('id')->first()
            ->update(['item_pedido_desconto' => 5, 'item_pedido_valor' => 25]);

        $this->servico()->vincular($pedido, PromocaoDescontoPedido::factory()->percentual(10)->create([
            'pdp_modo_outras_promocoes' => ModoOutrasPromocoesEnum::NAO_APLICA,
        ]));

        $this->assertSame(0.0, $this->partes($pedido));
    }

    public function test_escopo_por_categoria_inclui_subcategoria_e_o_minimo_olha_o_pedido_inteiro(): void
    {
        $pizzas = Categoria::create(['categoria_nome' => 'Pizzas']);
        $doces = Categoria::create(['categoria_nome' => 'Doces', 'categoria_pai_id' => $pizzas->id]);
        $bebidas = Categoria::create(['categoria_nome' => 'Bebidas']);

        $promocao = PromocaoDescontoPedido::factory()->percentual(10)->create(['pdp_valor_minimo_pedido' => 60]);
        $promocao->categorias()->attach($pizzas->id);

        // Pizza doce (subcategoria) 50 + refri 20 = 70 ≥ mínimo; o desconto incide só na pizza.
        $pedido = $this->pedido([
            $this->produto('Chocolate', 50, $doces),
            $this->produto('Refrigerante', 20, $bebidas),
        ]);

        $this->servico()->vincular($pedido, $promocao->fresh());

        $this->assertSame(5.0, $this->partes($pedido));
    }

    public function test_promocao_sem_o_canal_nao_e_elegivel(): void
    {
        PromocaoDescontoPedido::factory()->nosCanais(CanalPromocaoDescontoEnum::CARDAPIO)->create();

        $this->assertNull($this->servico()->escolher(CanalPromocaoDescontoEnum::ATENDENTE, null, null));
        $this->assertNotNull($this->servico()->escolher(CanalPromocaoDescontoEnum::CARDAPIO, null, null));
    }

    public function test_pedido_de_app_de_delivery_nunca_recebe(): void
    {
        PromocaoDescontoPedido::factory()->create();
        $pedido = $this->pedido([50.00], PedidoOrigemEnum::APP_PARCEIRO);

        $this->assertNull($this->servico()->vincularPorRegras($pedido, null));
        $this->assertSame(0.0, $this->partes($pedido));
    }

    public function test_forma_restrita_vale_na_previa_e_recusa_outra_forma_ou_fiado(): void
    {
        $pix = OpcoesPagamento::create(['opcaopag_nome' => 'Pix', 'opcaopag_desc_nfe' => 'InstantPayment']);
        $cartao = OpcoesPagamento::create(['opcaopag_nome' => 'Crédito', 'opcaopag_desc_nfe' => 'creditCard']);
        PromocaoDescontoPedido::factory()->create()->opcoesPagamento()->attach($pix->id);

        $canal = CanalPromocaoDescontoEnum::ATENDENTE;

        $this->assertNotNull($this->servico()->escolher($canal, null, null), 'forma ainda não escolhida');
        $this->assertNotNull($this->servico()->escolher($canal, null, [$pix->id]));
        $this->assertNull($this->servico()->escolher($canal, null, [$pix->id, $cartao->id]), 'todas as formas precisam valer');
        $this->assertNull($this->servico()->escolher($canal, null, []), 'sem forma / fiado');
    }

    public function test_recorrente_fora_do_horario_nao_e_elegivel(): void
    {
        $this->travelTo(now()->setTime(17, 0));
        PromocaoDescontoPedido::factory()->recorrente([], '18:00', '23:00')->create();

        $this->assertNull($this->servico()->escolher(CanalPromocaoDescontoEnum::ATENDENTE, null, null));

        $this->travelTo(now()->setTime(19, 0));
        $this->assertNotNull($this->servico()->escolher(CanalPromocaoDescontoEnum::ATENDENTE, null, null));
    }

    public function test_com_duas_promocoes_vigentes_fica_a_de_maior_desconto(): void
    {
        PromocaoDescontoPedido::factory()->percentual(5)->create(['pdp_ordem' => 0]);
        $maior = PromocaoDescontoPedido::factory()->valorFixo(10)->create(['pdp_ordem' => 1]);
        $pedido = $this->pedido([100.00]);

        $escolhida = $this->servico()->vincularPorRegras($pedido, null);

        $this->assertTrue($escolhida->is($maior));
        $this->assertSame(10.0, $this->partes($pedido));
    }

    public function test_vinculo_continua_valendo_na_edicao_depois_do_horario(): void
    {
        $promocao = PromocaoDescontoPedido::factory()->create();
        $pedido = $this->pedido([100.00]);
        $this->servico()->vincularPorRegras($pedido, null);
        $promocao->update(['pdp_fim' => now()->subMinute()]);

        // Item lançado na edição, depois do fim da promoção.
        ItensPedido::create([
            'item_pedido_pedido_id' => $pedido->id,
            'item_pedido_produto_id' => $this->produto('Borda', 100)->id,
            'item_pedido_quantidade' => 1,
            'item_pedido_valor_unitario' => 100,
            'item_pedido_valor' => 100,
            'item_pedido_desconto' => 0,
            'item_pedido_valor_adicionais' => 0,
            'item_pedido_status' => 'INSERIDO',
        ]);
        app(TotaisPedidoService::class)->recalcular($pedido);

        $this->assertSame(10.0, $this->partes($pedido));
    }

    public function test_cupom_substitui_o_desconto_e_remover_o_cupom_traz_o_desconto_de_volta(): void
    {
        $pedido = $this->pedido([100.00]);
        $this->servico()->vincular($pedido, PromocaoDescontoPedido::factory()->create(['pdp_modo_cupom' => ModoCupomEnum::SUBSTITUI]));

        app(CupomPedidoService::class)->aplicar($pedido->fresh(), $this->cupom(10));
        $this->assertSame(0.0, $this->partes($pedido));
        $this->assertSame(10.0, round((float) ItensPedido::where('item_pedido_pedido_id', $pedido->id)->sum('item_pedido_desconto_cupom'), 2));

        app(CupomPedidoService::class)->remover($pedido->fresh());
        $this->assertSame(5.0, $this->partes($pedido));
    }

    public function test_cupom_acumula_incide_sobre_o_que_sobrou_do_desconto(): void
    {
        $pedido = $this->pedido([100.00]);
        $this->servico()->vincular($pedido, PromocaoDescontoPedido::factory()->create(['pdp_modo_cupom' => ModoCupomEnum::ACUMULA]));

        app(CupomPedidoService::class)->aplicar($pedido->fresh(), $this->cupom(10));
        $totais = app(TotaisPedidoService::class)->recalcular($pedido->fresh());

        // 5% de 100 = 5; cupom 10% de 95 = 9,50.
        $this->assertSame(5.0, $this->partes($pedido));
        $this->assertSame(85.50, $totais['total']);
    }

    public function test_vale_o_maior_recusa_cupom_menor_que_o_desconto_automatico(): void
    {
        $promocao = PromocaoDescontoPedido::factory()->percentual(10)->create(['pdp_modo_cupom' => ModoCupomEnum::MAIOR]);

        $this->expectException(CupomInvalidoException::class);
        $this->servico()->exigirCupomMaior($promocao, 10.0, 5.0);
    }

    public function test_vale_o_maior_aceita_cupom_maior_e_zera_o_desconto_automatico(): void
    {
        $pedido = $this->pedido([100.00]);
        $promocao = PromocaoDescontoPedido::factory()->create(['pdp_modo_cupom' => ModoCupomEnum::MAIOR]);
        $this->servico()->vincular($pedido, $promocao);

        $this->servico()->exigirCupomMaior($promocao, 5.0, 15.0);
        app(CupomPedidoService::class)->aplicar($pedido->fresh(), $this->cupom(15));

        $this->assertSame(0.0, $this->partes($pedido));
    }

    public function test_desconto_total_do_item_inclui_a_parte_da_promocao(): void
    {
        $pedido = $this->pedido([100.00]);
        $this->servico()->vincular($pedido, PromocaoDescontoPedido::factory()->create());

        $item = ItensPedido::where('item_pedido_pedido_id', $pedido->id)->sole();

        $this->assertSame(5.0, $item->descontoTotal());
        $this->assertSame('95.00', $item->item_pedido_valor);
    }
}

<?php

namespace Tests\Feature\Integracao;

use App\Enums\CanalLancamentoEnum;
use App\Enums\PedidoOrigemEnum;
use App\Models\CanalIntegracao;
use App\Models\Categoria;
use App\Models\Cliente;
use App\Models\ItensPedido;
use App\Models\NfEmissao;
use App\Models\Pedido;
use App\Models\PedidoComboAplicacao;
use App\Models\PedidoExterno;
use App\Models\ProducaoItem;
use App\Models\Produto;
use App\Models\PromocaoAdicional;
use App\Models\PromocaoCombo;
use App\Models\PromocaoRelampago;
use App\Models\RotaProducao;
use App\Models\SetorProducao;
use App\Models\Venda;
use App\Services\Integracao\Catalogo\CatalogoDoCanal;
use App\Services\Integracao\Pedidos\CriadorDePedidoExterno;
use App\Services\Integracao\Pedidos\ItensTraduzidos;
use App\Services\Integracao\Pedidos\ResultadoPedidoExterno;
use App\Services\Integracao\Pedidos\StatusExternoPedido;
use App\Services\Integracao\Pedidos\TradutorItensExternos;
use App\Services\ItemSolicitado;
use App\Services\LancamentoItemPedidoService;
use App\Services\PedidoStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\Support\CenarioPedidoExterno;
use Tests\TestCase;

class CriadorDePedidoExternoTest extends TestCase
{
    use CenarioPedidoExterno, RefreshDatabase;

    private Categoria $pizzas;

    private Produto $calabresa;

    private Produto $frango;

    protected function setUp(): void
    {
        parent::setUp();

        $this->canal = CanalIntegracao::factory()->create(['nome' => 'AppX']);
        $this->pizzas = $this->categoria('Pizza Grande');
        $this->calabresa = $this->produto($this->pizzas, 'Calabresa', ['produto_preco_venda' => 50.00]);
        $this->frango = $this->produto($this->pizzas, 'Frango', ['produto_preco_venda' => 50.00]);
        $this->publicar($this->calabresa, 50.00);
        $this->publicar($this->frango, 50.00);
    }

    /** @param  array<string, mixed>  $dados */
    private function criar(array $dados): ResultadoPedidoExterno
    {
        return app(CriadorDePedidoExterno::class)->criar($this->canal->refresh(), $dados);
    }

    /** @return array<string, mixed> */
    private function duasPizzas(): array
    {
        return $this->pedido([
            $this->item($this->calabresa, 50.00),
            $this->item($this->frango, 50.00),
        ], subtotal: 100.00);
    }

    public function test_cria_pedido_iniciado_com_os_valores_do_app_desconto_rateado_e_frete_zero(): void
    {
        $lanches = $this->categoria('Lanches');
        $smash = $this->produto($lanches, 'Smash');
        $burguer = $this->produto($lanches, 'Burguer');
        $bacon = $this->adicional([$smash], 'Bacon', 1.11);
        $this->publicar($smash, 10.00);
        $this->publicar($burguer, 33.33);

        $dados = [
            ...$this->pedido([
                $this->item($smash, 10.00, [['adicional:'.$bacon->id, 1.11]], quantidade: 3),
                $this->item($burguer, 33.33),
                $this->item($this->calabresa, 50.00, observacao: 'sem cebola'),
            ], subtotal: 116.66, desconto: 10.00, taxaEntrega: 6.00),
            'criado_em' => '2026-12-11T19:40:00-03:00',
            'observacao' => 'interfone 12',
        ];

        $resultado = $this->criar($dados);

        $this->assertTrue($resultado->criado);
        $pedido = $resultado->pedido;
        $this->assertSame('INICIADO', $pedido->pedido_status);
        $this->assertSame(PedidoOrigemEnum::APP_PARCEIRO, $pedido->pedido_origem);
        $this->assertNull($pedido->pedido_opcaoentrega_id);
        $this->assertNotNull($pedido->pedido_datahora_abertura);
        $this->assertSame('Pago online – AppX (pix)', $pedido->pedido_descricao_pagamento);
        $this->assertSame('interfone 12', $pedido->pedido_observacao_pagamento);
        $this->assertSame('116.66', $pedido->pedido_valor_itens);
        $this->assertSame('10.00', $pedido->pedido_valor_desconto);
        $this->assertSame('0.00', $pedido->pedido_valor_frete);
        $this->assertSame('106.66', $pedido->pedido_valor_total);

        $itens = ItensPedido::where('item_pedido_pedido_id', $pedido->id)->orderBy('id')->get();
        $this->assertSame(['33.33', '33.33', '50.00'], $itens->map(fn (ItensPedido $item): string => number_format((float) $item->item_pedido_valor + (float) $item->item_pedido_desconto, 2, '.', ''))->all());
        $this->assertSame(['2.85', '2.85', '4.30'], $itens->pluck('item_pedido_desconto')->all(), 'Rateio proporcional, com a sobra na última linha.');
        $this->assertSame(['0.95', '2.85', '4.30'], $itens->pluck('item_pedido_desconto_unitario')->all());
        $this->assertSame(['30.48', '30.48', '45.70'], $itens->pluck('item_pedido_valor')->all());

        $externo = $resultado->pedidoExterno->refresh();
        $this->assertTrue($externo->pedido->is($pedido));
        $this->assertSame($this->canal->id, $externo->canal_id);
        $this->assertSame('APPX-1', $externo->id_externo);
        $this->assertSame(StatusExternoPedido::AGUARDANDO_ACEITE, $externo->status_externo);
        $this->assertNotNull($externo->status_atualizado_em);
        $this->assertSame('Maria', $externo->cliente_nome);
        $this->assertSame('64999990000', $externo->cliente_telefone);
        $this->assertSame('116.66', $externo->valor_subtotal);
        $this->assertSame('10.00', $externo->valor_desconto);
        $this->assertSame('6.00', $externo->taxa_entrega_app);
        $this->assertSame('112.66', $externo->valor_pago_online);
        $this->assertSame('pix', $externo->metodo_pagamento);
        $this->assertSame([], $externo->alertas);
        $this->assertEquals($dados, $externo->payload_original);
        $this->assertSame('2026-12-11 19:40:00', $externo->criado_no_app_em->format('Y-m-d H:i:s'));
    }

    public function test_cliente_avulso_com_nome_e_telefone_do_app_sem_renomear_o_cadastro_existente(): void
    {
        $cadastrado = Cliente::create(['cliente_nome' => 'João', 'cliente_tipo' => 'Física', 'cliente_celular' => '64999990000']);

        $pedido = $this->criar($this->duasPizzas())->pedido;

        $cliente = $pedido->cliente;
        $this->assertFalse($cliente->is($cadastrado));
        $this->assertTrue($cliente->cliente_avulso);
        $this->assertSame('Maria', $cliente->cliente_nome);
        $this->assertSame('64999990000', $cliente->cliente_celular);
        $this->assertSame('João', $cadastrado->fresh()->cliente_nome);
        $this->assertSame([$cadastrado->id], Cliente::naoAvulsos()->pluck('id')->all());
    }

    public function test_nao_aplica_combo_cupom_relampago_nem_promocao_adicional_com_promocoes_vigentes(): void
    {
        PromocaoCombo::factory()->daCategoria($this->pizzas)->create();
        $this->relampagoPara($this->calabresa);
        $this->promocaoAdicionalPara($this->calabresa);

        $pedido = $this->criar($this->duasPizzas())->pedido;

        $this->assertSame(0, PedidoComboAplicacao::count());
        $this->assertNull($pedido->pedido_cupom_id);
        $this->assertSame('100.00', $pedido->pedido_valor_total);
        $itens = ItensPedido::where('item_pedido_pedido_id', $pedido->id)->get();
        $this->assertCount(2, $itens, 'Nenhuma linha de oferta da promoção adicional.');

        foreach ($itens as $item) {
            $this->assertNull($item->item_pedido_promocao_id);
            $this->assertNull($item->item_pedido_promocao_adicional_regra_id);
            $this->assertSame('0.00', $item->item_pedido_desconto_combo);
            $this->assertSame('0.00', $item->item_pedido_desconto_cupom);
            $this->assertSame('50.00', $item->item_pedido_valor);
        }
    }

    public function test_combo_continua_valendo_no_pedido_que_nao_e_do_app(): void
    {
        PromocaoCombo::factory()->daCategoria($this->pizzas)->create();
        $pedido = Pedido::create(['pedido_status' => 'ABERTO', 'pedido_origem' => PedidoOrigemEnum::ATENDENTE]);
        $lancamento = app(LancamentoItemPedidoService::class);

        foreach ([$this->calabresa, $this->frango] as $produto) {
            $lancamento->gravar($pedido->id, $lancamento->precificar(new ItemSolicitado($produto->id, 1), CanalLancamentoEnum::SALAO));
        }

        $this->assertSame(1, PedidoComboAplicacao::count());
        $this->assertSame('87.99', $pedido->fresh()->pedido_valor_total);
    }

    public function test_segunda_chamada_com_o_mesmo_id_externo_devolve_o_mesmo_pedido(): void
    {
        $primeiro = $this->criar($this->duasPizzas());

        $segundo = $this->criar($this->duasPizzas());

        $this->assertFalse($segundo->criado);
        $this->assertTrue($segundo->pedido->is($primeiro->pedido));
        $this->assertTrue($segundo->pedidoExterno->is($primeiro->pedidoExterno));
        $this->assertSame(1, Pedido::count());
        $this->assertSame(2, ItensPedido::count());
        $this->assertSame(1, Cliente::count());
    }

    public function test_mesmo_id_externo_em_outro_canal_cria_outro_pedido(): void
    {
        $primeiro = $this->criar($this->duasPizzas());
        $this->canal = CanalIntegracao::factory()->create();
        $this->publicar($this->calabresa, 50.00);
        $this->publicar($this->frango, 50.00);

        $segundo = $this->criar($this->duasPizzas());

        $this->assertTrue($segundo->criado);
        $this->assertFalse($segundo->pedido->is($primeiro->pedido));
    }

    public function test_corrida_no_indice_unico_devolve_o_pedido_gravado_pela_outra_requisicao(): void
    {
        $canal = $this->canal;
        $this->app->instance(TradutorItensExternos::class, new class(app(CatalogoDoCanal::class), app(LancamentoItemPedidoService::class), $canal) extends TradutorItensExternos
        {
            public function __construct(CatalogoDoCanal $catalogo, LancamentoItemPedidoService $lancamento, private CanalIntegracao $canalDaCorrida)
            {
                parent::__construct($catalogo, $lancamento);
            }

            /** A outra requisição grava entre a busca prévia e a transação. */
            public function traduzir(CanalIntegracao $canal, array $dados): ItensTraduzidos
            {
                PedidoExterno::factory()->doCanal($this->canalDaCorrida)->create(['id_externo' => $dados['id_externo']]);

                return parent::traduzir($canal, $dados);
            }
        });
        $this->assertSame(0, Pedido::count());

        $resultado = $this->criar($this->duasPizzas());

        $this->assertFalse($resultado->criado);
        $this->assertTrue($resultado->pedidoExterno->is(PedidoExterno::sole()));
        $this->assertSame(1, Pedido::count(), 'O pedido desta requisição foi desfeito.');
        $this->assertSame(0, ItensPedido::count());
        $this->assertSame(0, Cliente::count());
    }

    public function test_falha_no_meio_desfaz_pedido_cliente_e_dados_do_app(): void
    {
        $this->partialMock(LancamentoItemPedidoService::class)
            ->shouldReceive('gravar')
            ->andThrow(new RuntimeException('Falha ao gravar o item.'));

        try {
            $this->criar($this->duasPizzas());
            $this->fail('A falha deveria ter chegado a quem chamou.');
        } catch (RuntimeException $e) {
            $this->assertSame('Falha ao gravar o item.', $e->getMessage());
        }

        $this->assertSame(0, Pedido::count());
        $this->assertSame(0, PedidoExterno::count());
        $this->assertSame(0, Cliente::count());
    }

    public function test_nenhuma_venda_nem_nfce_e_criada(): void
    {
        $this->criar($this->duasPizzas());

        $this->assertSame(0, Venda::count());
        $this->assertSame(0, NfEmissao::count());
    }

    public function test_producao_so_nasce_no_aceite(): void
    {
        RotaProducao::create(['categoria_id' => $this->pizzas->id, 'setor_producao_id' => SetorProducao::factory()->create()->id, 'etapa' => 1]);

        $pedido = $this->criar($this->duasPizzas())->pedido;

        $this->assertSame(0, ProducaoItem::count());

        app(PedidoStatusService::class)->confirmar($pedido);

        $this->assertSame(2, ProducaoItem::count());
        $this->assertSame(
            ["{$this->canal->nome} #{$pedido->id} — Maria"],
            ProducaoItem::pluck('referencia')->unique()->values()->all(),
            'A cozinha vê o nome do canal, e não "Retirada".',
        );
    }

    private function relampagoPara(Produto $produto): void
    {
        PromocaoRelampago::create([
            'promocao_nome' => 'Dia da Pizza',
            'promocao_ativa' => true,
            'promocao_inicio' => now()->subHour(),
            'promocao_fim' => now()->addHour(),
            'promocao_qtd_total' => 40,
            'promocao_permite_sabores' => true,
        ])->promocaoProdutos()->create(['prp_produto_id' => $produto->id, 'prp_preco_promocional' => 39.90]);
    }

    private function promocaoAdicionalPara(Produto $gatilho): void
    {
        PromocaoAdicional::create([
            'promoad_nome' => 'Dia do Cliente',
            'promoad_ativa' => true,
            'promoad_inicio' => now()->subHour(),
            'promoad_fim' => now()->addHour(),
        ])->regras()->create([
            'par_produto_gatilho_id' => $gatilho->id,
            'par_preco_gatilho_override' => 39.90,
        ])->ofertas()->create([
            'pao_produto_oferta_id' => $this->frango->id,
            'pao_valor_adicional' => 5.00,
            'pao_qtd_total' => 10,
        ]);
    }
}

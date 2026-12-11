<?php

namespace Tests\Feature\Integracao;

use App\Enums\ProdutoTipoEnum;
use App\Enums\RegraPrecoSaboresEnum;
use App\Exceptions\PedidoExternoInvalidoException;
use App\Models\AdicionaisProduto;
use App\Models\Adicional;
use App\Models\CanalIntegracao;
use App\Models\CanalProduto;
use App\Models\Categoria;
use App\Models\Pergunta;
use App\Models\PerguntaOpcao;
use App\Models\Produto;
use App\Models\QuantidadeSabor;
use App\Services\Cozinha\RoteadorProducao;
use App\Services\Integracao\Pedidos\ItensTraduzidos;
use App\Services\Integracao\Pedidos\TradutorItensExternos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TradutorItensExternosTest extends TestCase
{
    use RefreshDatabase;

    private CanalIntegracao $canal;

    protected function setUp(): void
    {
        parent::setUp();

        $this->canal = CanalIntegracao::factory()->create();
    }

    private function categoria(string $nome): Categoria
    {
        return Categoria::create(['categoria_nome' => $nome, 'categoria_cardapio' => true]);
    }

    /** @param  list<int>  $quantidades */
    private function categoriaDeSabores(string $nome, array $quantidades, RegraPrecoSaboresEnum $regra = RegraPrecoSaboresEnum::MEDIA): Categoria
    {
        $categoria = Categoria::create([
            'categoria_nome' => $nome,
            'categoria_cardapio' => true,
            'categoria_permite_sabores' => true,
            'categoria_regra_preco_sabores' => $regra,
        ]);

        foreach ($quantidades as $quantidade) {
            QuantidadeSabor::factory()->sabores($quantidade)->create(['quantidade_sabor_categoria_id' => $categoria->id]);
        }

        return $categoria;
    }

    /** @param  array<string, mixed>  $atributos */
    private function produto(Categoria $categoria, string $descricao, array $atributos = []): Produto
    {
        return Produto::create(array_merge([
            'produto_descricao' => $descricao,
            'produto_categoria_id' => $categoria->id,
            'produto_tipo' => ProdutoTipoEnum::PRODUZIDO->value,
            'produto_preco_venda' => 50.00,
            'produto_cardapio' => true,
            'produto_controla_estoque' => false,
        ], $atributos));
    }

    private function publicar(Produto $produto, float $preco, bool $ativo = true): CanalProduto
    {
        return CanalProduto::factory()->doCanal($this->canal)->doProduto($produto)->create(['preco' => $preco, 'ativo' => $ativo]);
    }

    /** @param  list<Produto>  $produtos */
    private function adicional(array $produtos, string $nome, float $valor): Adicional
    {
        $adicional = Adicional::create(['adicional_nome' => $nome, 'adicional_valor' => $valor]);

        foreach ($produtos as $produto) {
            AdicionaisProduto::create(['ap_adicional_id' => $adicional->id, 'ap_produto_id' => $produto->id]);
        }

        return $adicional;
    }

    private function opcao(Pergunta $pergunta, string $nome): PerguntaOpcao
    {
        return $pergunta->opcoesAtivas()->where('pergunta_opcao_nome', $nome)->firstOrFail();
    }

    /**
     * @param  list<array{0: string, 1?: float, 2?: int}>  $opcoes  [opcao_id, preco, quantidade]
     * @return array<string, mixed>
     */
    private function item(Produto $produto, float $precoUnitario, array $opcoes = [], int $quantidade = 1, ?string $observacao = null): array
    {
        return [
            'produto_id' => $produto->id,
            'quantidade' => $quantidade,
            'preco_unitario' => $precoUnitario,
            'observacao' => $observacao,
            'opcoes' => array_map(fn (array $opcao): array => [
                'opcao_id' => $opcao[0],
                'quantidade' => $opcao[2] ?? 1,
                'preco' => $opcao[1] ?? 0,
            ], $opcoes),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $itens
     * @return array<string, mixed>
     */
    private function pedido(array $itens, float $subtotal, float $desconto = 0, float $taxaEntrega = 0, ?float $total = null, ?float $pago = null): array
    {
        $total ??= round($subtotal - $desconto + $taxaEntrega, 2);

        return [
            'id_externo' => 'APPX-1',
            'itens' => $itens,
            'valores' => ['subtotal' => $subtotal, 'desconto' => $desconto, 'taxa_entrega' => $taxaEntrega, 'total' => $total],
            'pagamento' => ['pago_online' => true, 'metodo' => 'pix', 'valor' => $pago ?? $total],
        ];
    }

    /** @param  array<string, mixed>  $dados */
    private function traduzir(array $dados): ItensTraduzidos
    {
        return app(TradutorItensExternos::class)->traduzir($this->canal->refresh(), $dados);
    }

    /**
     * @param  array<string, mixed>  $dados
     * @return array<string, list<string>>
     */
    private function erros(array $dados): array
    {
        try {
            $this->traduzir($dados);
        } catch (PedidoExternoInvalidoException $excecao) {
            return $excecao->erros;
        }

        $this->fail('O pedido deveria ter sido recusado.');
    }

    public function test_item_comum_vira_linha_com_os_precos_do_app(): void
    {
        $lanches = $this->categoria('Lanches');
        $burguer = $this->produto($lanches, 'Smash');
        $bacon = $this->adicional([$burguer], 'Bacon', 5.50);
        $ponto = Pergunta::factory()->doProduto($burguer)->comOpcoes(['Ao ponto' => 0, 'Bem passado' => 3.00])
            ->create(['pergunta_texto' => 'Ponto da carne', 'pergunta_minimo' => 1]);
        $bemPassado = $this->opcao($ponto, 'Bem passado');
        $this->publicar($burguer, 30.00);

        $traduzidos = $this->traduzir($this->pedido([
            $this->item($burguer, 30.00, [
                ['adicional:'.$bacon->id, 5.50],
                ['pergunta_opcao:'.$bemPassado->id, 3.00],
            ], quantidade: 2, observacao: '  sem cebola '),
        ], subtotal: 77.00));

        $this->assertSame([], $traduzidos->alertas);
        $this->assertCount(1, $traduzidos->linhas);
        $linha = $traduzidos->linhas[0];
        $this->assertTrue($linha->produto->is($burguer));
        $this->assertSame([['id' => $bacon->id, 'nome' => 'Bacon', 'valor' => 5.50]], $linha->adicionais);
        $this->assertNull($linha->regraOferta);
        $this->assertSame([
            'item_pedido_produto_id' => $burguer->id,
            'item_pedido_promocao_id' => null,
            'item_pedido_promocao_adicional_regra_id' => null,
            'item_pedido_quantidade' => 2.0,
            'item_pedido_valor_unitario' => 30.00,
            'item_pedido_valor' => 77.00,
            'item_pedido_desconto' => 0.0,
            'item_pedido_desconto_unitario' => 0.0,
            'item_pedido_sabores' => null,
            'item_pedido_cliente_id' => null,
            'item_pedido_respostas' => [[
                'pergunta_id' => $ponto->id,
                'pergunta' => 'Ponto da carne',
                'opcoes' => [['id' => $bemPassado->id, 'nome' => 'Bem passado', 'valor' => 3.00]],
            ]],
            'item_pedido_valor_adicionais' => 17.00,
            'item_pedido_observacao' => 'sem cebola',
            'item_pedido_status' => 'INSERIDO',
        ], $linha->atributos);
    }

    public function test_produto_inexistente_ou_sem_vinculo_ativo_e_recusado_no_caminho_do_item(): void
    {
        $lanches = $this->categoria('Lanches');
        $inativo = $this->produto($lanches, 'Smash');
        $this->publicar($inativo, 30.00, ativo: false);
        $semVinculo = $this->produto($lanches, 'X-Salada');

        $erros = $this->erros($this->pedido([
            ['produto_id' => 999999, 'quantidade' => 1, 'preco_unitario' => 10.00, 'opcoes' => []],
            $this->item($inativo, 30.00),
            $this->item($semVinculo, 20.00),
        ], subtotal: 60.00));

        $this->assertSame([
            'itens.0.produto_id' => ['O produto 999999 não existe ou não está habilitado neste canal.'],
            'itens.1.produto_id' => ["O produto {$inativo->id} não existe ou não está habilitado neste canal."],
            'itens.2.produto_id' => ["O produto {$semVinculo->id} não existe ou não está habilitado neste canal."],
        ], $erros);
    }

    public function test_sabor_de_outra_categoria_e_recusado(): void
    {
        $grande = $this->categoriaDeSabores('Pizza Grande', [1, 2]);
        $calabresa = $this->produto($grande, 'Calabresa');
        $portuguesa = $this->produto($grande, 'Portuguesa');
        $media = $this->produto($this->categoriaDeSabores('Pizza Média', [1, 2]), 'Mussarela');
        $this->publicar($calabresa, 60.00);
        $this->publicar($portuguesa, 66.00);
        $this->publicar($media, 40.00);

        $erros = $this->erros($this->pedido([$this->item($calabresa, 50.00, [['sabor:'.$media->id]])], subtotal: 50.00));

        $this->assertSame(['itens.0.opcoes.0.opcao_id' => ["O sabor sabor:{$media->id} não é da categoria de Calabresa."]], $erros);
    }

    public function test_sabor_sem_vinculo_ativo_no_canal_e_recusado(): void
    {
        $grande = $this->categoriaDeSabores('Pizza Grande', [1, 2]);
        $calabresa = $this->produto($grande, 'Calabresa');
        $portuguesa = $this->produto($grande, 'Portuguesa');
        $atum = $this->produto($grande, 'Atum');
        $this->publicar($calabresa, 60.00);
        $this->publicar($portuguesa, 66.00);
        $this->publicar($atum, 70.00, ativo: false);

        $erros = $this->erros($this->pedido([$this->item($calabresa, 65.00, [['sabor:'.$atum->id]])], subtotal: 65.00));

        $this->assertSame(['itens.0.opcoes.0.opcao_id' => ["O sabor sabor:{$atum->id} não existe ou não está habilitado neste canal."]], $erros);
    }

    public function test_quantidade_de_sabores_sem_opcao_na_categoria_e_recusada(): void
    {
        $grande = $this->categoriaDeSabores('Pizza Grande', [1, 2, 4]);
        $calabresa = $this->produto($grande, 'Calabresa');
        $portuguesa = $this->produto($grande, 'Portuguesa');
        $atum = $this->produto($grande, 'Atum');
        $this->publicar($calabresa, 60.00);
        $this->publicar($portuguesa, 60.00);
        $this->publicar($atum, 60.00);

        $erros = $this->erros($this->pedido([
            $this->item($calabresa, 60.00, [['sabor:'.$portuguesa->id], ['sabor:'.$atum->id]]),
        ], subtotal: 60.00));

        $this->assertSame(['itens.0.opcoes' => ['Pizza Grande não tem pizza com 3 sabores.']], $erros);
    }

    public function test_opcao_de_pergunta_que_nao_vale_para_o_produto_e_recusada(): void
    {
        $lanches = $this->categoria('Lanches');
        $burguer = $this->produto($lanches, 'Smash');
        $outro = $this->produto($lanches, 'Frango');
        $doOutro = Pergunta::factory()->doProduto($outro)->comOpcoes(['Empanado' => 2.00])->create();
        $this->publicar($burguer, 30.00);

        $opcaoId = 'pergunta_opcao:'.$this->opcao($doOutro, 'Empanado')->id;
        $erros = $this->erros($this->pedido([$this->item($burguer, 30.00, [[$opcaoId, 2.00]])], subtotal: 32.00));

        $this->assertSame(['itens.0.opcoes.0.opcao_id' => ["A opção {$opcaoId} não é de nenhuma pergunta deste produto."]], $erros);
    }

    public function test_pergunta_fora_do_minimo_ou_do_maximo_e_recusada(): void
    {
        $lanches = $this->categoria('Lanches');
        $burguer = $this->produto($lanches, 'Smash');
        Pergunta::factory()->doProduto($burguer)->comOpcoes(['Ao ponto' => 0])
            ->create(['pergunta_texto' => 'Ponto da carne', 'pergunta_minimo' => 1, 'pergunta_maximo' => 1]);
        $molhos = Pergunta::factory()->doProduto($burguer)->comOpcoes(['Maionese' => 0, 'Ketchup' => 0, 'Mostarda' => 0])
            ->create(['pergunta_texto' => 'Molhos', 'pergunta_minimo' => 0, 'pergunta_maximo' => 2]);
        $this->publicar($burguer, 30.00);

        $erros = $this->erros($this->pedido([$this->item($burguer, 30.00, [
            ['pergunta_opcao:'.$this->opcao($molhos, 'Maionese')->id],
            ['pergunta_opcao:'.$this->opcao($molhos, 'Ketchup')->id],
            ['pergunta_opcao:'.$this->opcao($molhos, 'Mostarda')->id],
        ])], subtotal: 30.00));

        $this->assertSame(['itens.0.opcoes' => [
            'Responda "Ponto da carne".',
            'Escolha no máximo 2 opções em "Molhos".',
        ]], $erros);
    }

    public function test_adicional_que_nao_e_de_todos_os_sabores_e_recusado(): void
    {
        $grande = $this->categoriaDeSabores('Pizza Grande', [1, 2]);
        $calabresa = $this->produto($grande, 'Calabresa');
        $portuguesa = $this->produto($grande, 'Portuguesa');
        $bacon = $this->adicional([$calabresa], 'Bacon', 8.00);
        $this->publicar($calabresa, 60.00);
        $this->publicar($portuguesa, 60.00);

        $erros = $this->erros($this->pedido([
            $this->item($calabresa, 60.00, [['sabor:'.$portuguesa->id], ['adicional:'.$bacon->id, 8.00]]),
        ], subtotal: 68.00));

        $this->assertSame(['itens.0.opcoes.1.opcao_id' => ['O adicional Bacon não vale para o sabor Portuguesa.']], $erros);
    }

    public function test_opcao_com_quantidade_maior_que_um_e_recusada(): void
    {
        $burguer = $this->produto($this->categoria('Lanches'), 'Smash');
        $bacon = $this->adicional([$burguer], 'Bacon', 5.50);
        $this->publicar($burguer, 30.00);

        $erros = $this->erros($this->pedido([
            $this->item($burguer, 30.00, [['adicional:'.$bacon->id, 5.50, 2]]),
        ], subtotal: 35.50));

        $this->assertSame(['itens.0.opcoes.0.quantidade' => ['Cada opção vai no máximo uma vez por item.']], $erros);
    }

    /** @return array<string, array{array{subtotal: float, total?: float, pago?: float}, string, string}> */
    public static function valoresQueNaoConferem(): array
    {
        return [
            'soma dos itens diferente do subtotal' => [
                ['subtotal' => 70.00],
                'valores.subtotal',
                'A soma dos itens (R$ 65,50) não confere com o subtotal (R$ 70,00).',
            ],
            'subtotal menos desconto mais taxa diferente do total' => [
                ['subtotal' => 65.50, 'total' => 60.00],
                'valores.total',
                'Subtotal − desconto + taxa de entrega (R$ 61,50) não confere com o total (R$ 60,00).',
            ],
            'pagamento diferente do total' => [
                ['subtotal' => 65.50, 'pago' => 60.00],
                'pagamento.valor',
                'O valor pago (R$ 60,00) não confere com o total (R$ 61,50).',
            ],
        ];
    }

    /** @param  array{subtotal: float, total?: float, pago?: float}  $valores */
    #[DataProvider('valoresQueNaoConferem')]
    public function test_valores_do_pedido_que_nao_conferem_sao_recusados(array $valores, string $caminho, string $mensagem): void
    {
        $burguer = $this->produto($this->categoria('Lanches'), 'Smash');
        $bacon = $this->adicional([$burguer], 'Bacon', 5.50);
        $this->publicar($burguer, 30.00);
        $itens = [$this->item($burguer, 30.00, [['adicional:'.$bacon->id, 5.50]]), $this->item($burguer, 30.00)];

        $erros = $this->erros($this->pedido($itens, $valores['subtotal'], desconto: 10.00, taxaEntrega: 6.00, total: $valores['total'] ?? null, pago: $valores['pago'] ?? null));

        $this->assertSame([$caminho => [$mensagem]], $erros);
    }

    public function test_diferenca_de_um_centavo_nos_valores_e_tolerada(): void
    {
        $burguer = $this->produto($this->categoria('Lanches'), 'Smash');
        $this->publicar($burguer, 30.00);

        $traduzidos = $this->traduzir($this->pedido([$this->item($burguer, 30.00)], subtotal: 30.01, total: 30.00, pago: 30.01));

        $this->assertCount(1, $traduzidos->linhas);
    }

    public function test_meio_a_meio_pela_media_rateia_o_unitario_pelo_percentual(): void
    {
        $grande = $this->categoriaDeSabores('Pizza Grande', [1, 2], RegraPrecoSaboresEnum::MEDIA);
        $calabresa = $this->produto($grande, 'Calabresa');
        $portuguesa = $this->produto($grande, 'Portuguesa');
        $this->publicar($calabresa, 64.90);
        $this->publicar($portuguesa, 69.90);

        $traduzidos = $this->traduzir($this->pedido([
            $this->item($calabresa, 67.40, [['sabor:'.$portuguesa->id, 69.90]]),
        ], subtotal: 67.40));

        $this->assertSame([], $traduzidos->alertas);
        $atributos = $traduzidos->linhas[0]->atributos;
        $this->assertSame($calabresa->id, $atributos['item_pedido_produto_id']);
        $this->assertSame(67.40, $atributos['item_pedido_valor_unitario']);
        $this->assertSame(67.40, $atributos['item_pedido_valor']);
        $this->assertSame([
            ['produto_id' => $calabresa->id, 'nome' => 'Calabresa', 'percentual' => 50.0, 'rotulo' => 'MEIA', 'valor_unitario' => 64.90, 'valor_fatia' => 33.70, 'desconto_fatia' => 0.0, 'promocao_adicional_regra_id' => null],
            ['produto_id' => $portuguesa->id, 'nome' => 'Portuguesa', 'percentual' => 50.0, 'rotulo' => 'MEIA', 'valor_unitario' => 69.90, 'valor_fatia' => 33.70, 'desconto_fatia' => 0.0, 'promocao_adicional_regra_id' => null],
        ], $atributos['item_pedido_sabores']);
    }

    public function test_tres_sabores_pelo_maior_preco_com_percentuais_da_categoria(): void
    {
        $grande = $this->categoriaDeSabores('Pizza Grande', [1, 2, 3], RegraPrecoSaboresEnum::MAIOR);
        $calabresa = $this->produto($grande, 'Calabresa');
        $portuguesa = $this->produto($grande, 'Portuguesa');
        $atum = $this->produto($grande, 'Atum');
        $this->publicar($calabresa, 60.00);
        $this->publicar($portuguesa, 66.00);
        $this->publicar($atum, 72.00);

        $traduzidos = $this->traduzir($this->pedido([
            $this->item($calabresa, 72.00, [['sabor:'.$portuguesa->id], ['sabor:'.$atum->id]]),
        ], subtotal: 72.00));

        $this->assertSame([], $traduzidos->alertas);
        $sabores = $traduzidos->linhas[0]->atributos['item_pedido_sabores'];
        $this->assertSame([$calabresa->id, $portuguesa->id, $atum->id], array_column($sabores, 'produto_id'));
        $this->assertSame([33.33, 33.33, 33.34], array_column($sabores, 'percentual'));
        $this->assertSame(['TERÇO', 'TERÇO', 'TERÇO'], array_column($sabores, 'rotulo'));
        $this->assertSame([24.0, 23.99, 24.01], array_column($sabores, 'valor_fatia'));
        $this->assertSame(7200, (int) round(array_sum(array_column($sabores, 'valor_fatia')) * 100));
    }

    public function test_borda_vai_para_as_respostas_e_a_cozinha_reconhece(): void
    {
        $grande = $this->categoriaDeSabores('Pizza Grande', [1, 2]);
        $calabresa = $this->produto($grande, 'Calabresa');
        $borda = Pergunta::factory()->daCategoria($grande)->comOpcoes(['Catupiry' => 11.00])
            ->create(['pergunta_texto' => 'Escolha a borda']);
        $this->publicar($calabresa, 60.00);

        $traduzidos = $this->traduzir($this->pedido([
            $this->item($calabresa, 60.00, [['pergunta_opcao:'.$this->opcao($borda, 'Catupiry')->id, 11.00]]),
        ], subtotal: 71.00));

        $previa = $traduzidos->linhas[0]->previa();
        $this->assertSame(71.00, $previa->item_pedido_valor);
        $this->assertSame('Catupiry', app(RoteadorProducao::class)->montarSnapshot($previa)['borda']);
    }

    public function test_preco_diferente_do_canal_vira_alerta_e_vale_o_do_app(): void
    {
        $this->canal->update(['percentual_acrescimo_opcoes' => 10]);
        $burguer = $this->produto($this->categoria('Lanches'), 'Smash');
        $bacon = $this->adicional([$burguer], 'Bacon', 5.00);
        $this->publicar($burguer, 30.00);

        $traduzidos = $this->traduzir($this->pedido([
            $this->item($burguer, 28.00, [['adicional:'.$bacon->id, 5.00]]),
        ], subtotal: 33.00));

        $this->assertSame([
            ['tipo' => 'divergencia_preco', 'mensagem' => 'Bacon em Smash: preço enviado R$ 5,00, preço do canal R$ 5,50.', 'item' => 0],
            ['tipo' => 'divergencia_preco', 'mensagem' => 'Smash: preço enviado R$ 28,00, preço do canal R$ 30,00.', 'item' => 0],
        ], $traduzidos->alertas);
        $this->assertSame(33.00, $traduzidos->linhas[0]->atributos['item_pedido_valor']);
    }

    public function test_meio_a_meio_pela_media_com_preco_do_maior_sabor_vira_alerta(): void
    {
        $grande = $this->categoriaDeSabores('Pizza Grande', [1, 2], RegraPrecoSaboresEnum::MEDIA);
        $calabresa = $this->produto($grande, 'Calabresa');
        $portuguesa = $this->produto($grande, 'Portuguesa');
        $this->publicar($calabresa, 64.90);
        $this->publicar($portuguesa, 69.90);

        $traduzidos = $this->traduzir($this->pedido([
            $this->item($calabresa, 69.90, [['sabor:'.$portuguesa->id, 69.90]]),
        ], subtotal: 69.90));

        $this->assertSame([
            ['tipo' => 'divergencia_preco', 'mensagem' => 'Calabresa: preço enviado R$ 69,90, preço do canal R$ 67,40.', 'item' => 0],
        ], $traduzidos->alertas);
    }

    public function test_produto_pausado_vira_alerta_sem_recusar(): void
    {
        $grande = $this->categoriaDeSabores('Pizza Grande', [1, 2]);
        $calabresa = $this->produto($grande, 'Calabresa');
        $atum = $this->produto($grande, 'Atum', ['produto_cardapio' => false]);
        $this->publicar($calabresa, 60.00);
        $this->publicar($atum, 60.00);

        $traduzidos = $this->traduzir($this->pedido([
            $this->item($calabresa, 60.00, [['sabor:'.$atum->id]]),
        ], subtotal: 60.00));

        $this->assertCount(1, $traduzidos->linhas);
        $this->assertSame([
            ['tipo' => 'produto_pausado', 'mensagem' => 'Atum está pausado no cardápio.', 'item' => 0],
        ], $traduzidos->alertas);
    }
}

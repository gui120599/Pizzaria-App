<?php

namespace Tests\Feature\Integracao;

use App\Enums\ConectorCanalEnum;
use App\Enums\ProdutoTipoEnum;
use App\Enums\RegraPrecoSaboresEnum;
use App\Models\AdicionaisProduto;
use App\Models\Adicional;
use App\Models\CanalIntegracao;
use App\Models\CanalProduto;
use App\Models\Categoria;
use App\Models\Pergunta;
use App\Models\PerguntaOpcao;
use App\Models\Produto;
use App\Models\PromocaoRelampago;
use App\Models\QuantidadeSabor;
use App\Services\Integracao\Catalogo\CatalogoDoCanal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Tests\TestCase;

class CatalogoDoCanalTest extends TestCase
{
    use RefreshDatabase;

    private CanalIntegracao $canal;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->canal = CanalIntegracao::factory()->create();
    }

    /** @param  array<string, mixed>  $atributos */
    private function categoria(string $nome, array $atributos = []): Categoria
    {
        return Categoria::create(array_merge([
            'categoria_nome' => $nome,
            'categoria_cardapio' => true,
            'categoria_ordem' => 1,
        ], $atributos));
    }

    /**
     * Categoria de pizza com sabores e as quantidades informadas cadastradas.
     *
     * @param  list<int>  $quantidades
     */
    private function categoriaDeSabores(string $nome, array $quantidades, RegraPrecoSaboresEnum $regra = RegraPrecoSaboresEnum::MEDIA): Categoria
    {
        $categoria = $this->categoria($nome, [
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

    private function publicar(Produto $produto, float $preco = 60.00, ?CanalIntegracao $canal = null, bool $ativo = true): CanalProduto
    {
        return CanalProduto::factory()
            ->doCanal($canal ?? $this->canal)
            ->doProduto($produto)
            ->create(['preco' => $preco, 'ativo' => $ativo]);
    }

    private function adicional(Produto $produto, string $nome, float $valor, int $ordem = 0): Adicional
    {
        $adicional = Adicional::create(['adicional_nome' => $nome, 'adicional_valor' => $valor, 'adicional_ordem' => $ordem]);
        AdicionaisProduto::create(['ap_adicional_id' => $adicional->id, 'ap_produto_id' => $produto->id]);

        return $adicional;
    }

    /**
     * @return array{categorias: list<array<string, mixed>>, produtos: list<array<string, mixed>>}
     */
    private function montar(?CanalIntegracao $canal = null): array
    {
        return app(CatalogoDoCanal::class)->montar(($canal ?? $this->canal)->refresh());
    }

    /**
     * @param  array{produtos: list<array<string, mixed>>}  $catalogo
     * @return array<string, mixed>
     */
    private function produtoDoCatalogo(array $catalogo, Produto $produto): array
    {
        return collect($catalogo['produtos'])->firstWhere('id', $produto->id)
            ?? $this->fail("Produto {$produto->id} fora do catálogo.");
    }

    /**
     * @param  array<string, mixed>  $produtoDoCatalogo
     * @return array<string, mixed>|null
     */
    private function grupo(array $produtoDoCatalogo, string $id): ?array
    {
        return collect($produtoDoCatalogo['grupos_opcoes'])->firstWhere('id', $id);
    }

    public function test_publica_so_produtos_com_vinculo_ativo_e_nao_excluidos(): void
    {
        $categoria = $this->categoria('Lanches');
        $publicado = $this->produto($categoria, 'X-Burguer');
        $this->produto($categoria, 'X-Salada');
        $vinculoInativo = $this->produto($categoria, 'X-Bacon');
        $excluido = $this->produto($categoria, 'X-Tudo');
        $deOutroCanal = $this->produto($categoria, 'X-Egg');

        $this->publicar($publicado);
        $this->publicar($vinculoInativo, ativo: false);
        $this->publicar($excluido);
        $excluido->delete();
        $this->publicar($deOutroCanal, canal: CanalIntegracao::factory()->create());

        $this->assertSame([$publicado->id], array_column($this->montar()['produtos'], 'id'));
    }

    public function test_preco_e_o_do_canal_e_ignora_promocoes(): void
    {
        $produto = $this->produto($this->categoria('Pizzas'), 'Calabresa', [
            'produto_preco_venda' => 50.00,
            'produto_preco_promocional' => 30.00,
        ]);
        $relampago = PromocaoRelampago::create([
            'promocao_nome' => 'Dia da Pizza',
            'promocao_ativa' => true,
            'promocao_inicio' => now()->subHour(),
            'promocao_fim' => now()->addHour(),
            'promocao_qtd_total' => 40,
            'promocao_qtd_vendida' => 0,
        ]);
        $relampago->promocaoProdutos()->create(['prp_produto_id' => $produto->id, 'prp_preco_promocional' => 39.90]);
        $this->publicar($produto, 61.90);

        $this->assertSame(61.90, $this->produtoDoCatalogo($this->montar(), $produto)['preco']);
    }

    public function test_produto_pausado_aparece_indisponivel(): void
    {
        $categoria = $this->categoria('Lanches');
        $pausado = $this->produto($categoria, 'X-Burguer', ['produto_cardapio' => false]);
        $semEstoque = $this->produto($categoria, 'Refrigerante', ['produto_controla_estoque' => true, 'produto_saldo_estoque' => 0, 'produto_lista_estoque_zerado' => false]);
        $disponivel = $this->produto($categoria, 'X-Salada');
        $this->publicar($pausado);
        $this->publicar($semEstoque);
        $this->publicar($disponivel);

        $catalogo = $this->montar();

        $this->assertFalse($this->produtoDoCatalogo($catalogo, $pausado)['disponivel']);
        $this->assertFalse($this->produtoDoCatalogo($catalogo, $semEstoque)['disponivel']);
        $this->assertTrue($this->produtoDoCatalogo($catalogo, $disponivel)['disponivel']);
    }

    public function test_pizza_de_sabores_publica_os_outros_sabores_habilitados_com_preco_do_canal(): void
    {
        $grande = $this->categoriaDeSabores('Pizza Grande', [1, 2, 3], RegraPrecoSaboresEnum::MEDIA);
        $calabresa = $this->produto($grande, 'Calabresa', ['produto_ordem' => 1]);
        $portuguesa = $this->produto($grande, 'Portuguesa', ['produto_ordem' => 2]);
        $atum = $this->produto($grande, 'Atum', ['produto_ordem' => 3, 'produto_cardapio' => false]);
        $frango = $this->produto($grande, 'Frango', ['produto_ordem' => 4]);
        $semVinculo = $this->produto($grande, 'Marguerita', ['produto_ordem' => 5]);
        $outraCategoria = $this->produto($this->categoriaDeSabores('Pizza Média', [1, 2]), 'Calabresa');
        $this->publicar($calabresa, 64.90);
        $this->publicar($portuguesa, 69.90);
        $this->publicar($atum, 72.00);
        $this->publicar($frango, 66.00, ativo: false);
        $this->publicar($outraCategoria, 50.00);

        $sabores = $this->grupo($this->produtoDoCatalogo($this->montar(), $calabresa), 'sabores');

        $this->assertSame([
            'id' => 'sabores',
            'nome' => 'Sabores',
            'minimo' => 0,
            'maximo' => 2,
            'tipo_preco' => 'media',
            'quantidades_permitidas' => [1, 2],
            'opcoes' => [
                ['id' => 'sabor:'.$portuguesa->id, 'nome' => 'Portuguesa', 'preco' => 69.90, 'disponivel' => true],
                ['id' => 'sabor:'.$atum->id, 'nome' => 'Atum', 'preco' => 72.00, 'disponivel' => false],
            ],
        ], $sabores);
        $this->assertNotContains('sabor:'.$semVinculo->id, array_column($sabores['opcoes'], 'id'));
    }

    public function test_sabores_com_regra_maior_e_quantidades_com_buraco(): void
    {
        $quadrada = $this->categoriaDeSabores('Pizza Quadrada', [1, 3], RegraPrecoSaboresEnum::MAIOR);
        $calabresa = $this->produto($quadrada, 'Calabresa');
        $this->publicar($calabresa);
        $this->publicar($this->produto($quadrada, 'Portuguesa'));

        $sabores = $this->grupo($this->produtoDoCatalogo($this->montar(), $calabresa), 'sabores');

        $this->assertSame('maior', $sabores['tipo_preco']);
        $this->assertSame(2, $sabores['maximo']);
        $this->assertSame([2], $sabores['quantidades_permitidas']);
    }

    public function test_sem_quantidade_de_sabores_ou_sem_outro_sabor_nao_ha_grupo_de_sabores(): void
    {
        $soInteira = $this->categoriaDeSabores('Pizza Broto', [1]);
        $broto = $this->produto($soInteira, 'Calabresa');
        $this->publicar($broto);
        $this->publicar($this->produto($soInteira, 'Portuguesa'));

        $sozinha = $this->produto($this->categoriaDeSabores('Pizza Gigante', [1, 2]), 'Calabresa');
        $this->publicar($sozinha);

        $catalogo = $this->montar();

        $this->assertNull($this->grupo($this->produtoDoCatalogo($catalogo, $broto), 'sabores'));
        $this->assertNull($this->grupo($this->produtoDoCatalogo($catalogo, $sozinha), 'sabores'));
    }

    public function test_perguntas_seguem_a_regra_do_erp_e_omitem_inativas(): void
    {
        $mae = $this->categoria('Lanches');
        $artesanais = $this->categoria('Artesanais', ['categoria_pai_id' => $mae->id]);
        $burguer = $this->produto($artesanais, 'Smash');
        Pergunta::factory()->doProduto($burguer)->comOpcoes(['Cheddar' => 3.00])->create(['pergunta_texto' => 'Queijo']);
        Pergunta::factory()->daCategoria($artesanais)->comOpcoes(['Mal passado' => 0, 'Ao ponto' => 0])
            ->create(['pergunta_texto' => 'Ponto da carne', 'pergunta_minimo' => 1, 'pergunta_maximo' => 1]);
        Pergunta::factory()->daCategoria($mae)->comOpcoes(['Maionese' => 0, 'Ketchup' => 0, 'Mostarda' => 0])
            ->create(['pergunta_texto' => 'Molhos', 'pergunta_minimo' => 0, 'pergunta_maximo' => 3]);
        Pergunta::factory()->daCategoria($artesanais)->comOpcoes(['Sim' => 0])->create(['pergunta_texto' => 'Inativa', 'pergunta_ativa' => false]);
        $comOpcaoInativa = Pergunta::factory()->doProduto($burguer)->comOpcoes(['Pão australiano' => 2.00])->create(['pergunta_texto' => 'Pão', 'pergunta_ordem' => 1]);
        PerguntaOpcao::factory()->for($comOpcaoInativa)->create(['pergunta_opcao_nome' => 'Pão preto', 'pergunta_opcao_ativa' => false]);
        $soOpcaoInativa = Pergunta::factory()->doProduto($burguer)->create(['pergunta_texto' => 'Sem opção', 'pergunta_ordem' => 2]);
        PerguntaOpcao::factory()->for($soOpcaoInativa)->create(['pergunta_opcao_ativa' => false]);

        $pizzas = $this->categoriaDeSabores('Pizza Grande', [1, 2]);
        $pizza = $this->produto($pizzas, 'Calabresa');
        Pergunta::factory()->daCategoria($pizzas)->comOpcoes(['Catupiry' => 12.00])
            ->create(['pergunta_texto' => 'Escolha a borda', 'pergunta_minimo' => 1, 'pergunta_maximo' => 1]);
        Pergunta::factory()->doProduto($pizza)->comOpcoes(['Orégano' => 0])->create(['pergunta_texto' => 'Do produto']);

        $this->publicar($burguer);
        $this->publicar($pizza);
        $catalogo = $this->montar();

        $gruposDoBurguer = $this->produtoDoCatalogo($catalogo, $burguer)['grupos_opcoes'];
        $this->assertSame(['Molhos', 'Ponto da carne', 'Queijo', 'Pão'], array_column($gruposDoBurguer, 'nome'));
        $this->assertSame([0, 1, 0, 0], array_column($gruposDoBurguer, 'minimo'));
        $this->assertSame([3, 1, 1, 1], array_column($gruposDoBurguer, 'maximo'));
        $this->assertSame(['soma'], array_values(array_unique(array_column($gruposDoBurguer, 'tipo_preco'))));
        $this->assertSame(['Pão australiano'], array_column($gruposDoBurguer[3]['opcoes'], 'nome'));

        $gruposDaPizza = $this->produtoDoCatalogo($catalogo, $pizza)['grupos_opcoes'];
        $this->assertSame(['Escolha a borda'], array_column($gruposDaPizza, 'nome'));
    }

    public function test_adicionais_na_ordem_do_produto_e_acrescimo_do_canal_so_nas_opcoes(): void
    {
        $this->canal->update(['percentual_acrescimo_opcoes' => 10]);
        $pizzas = $this->categoriaDeSabores('Pizza Grande', [1, 2]);
        $calabresa = $this->produto($pizzas, 'Calabresa');
        $portuguesa = $this->produto($pizzas, 'Portuguesa');
        $bacon = $this->adicional($calabresa, 'Bacon', 8.00, ordem: 2);
        $cebola = $this->adicional($calabresa, 'Cebola', 2.50, ordem: 1);
        $removido = $this->adicional($calabresa, 'Ovo', 3.00, ordem: 3);
        AdicionaisProduto::where('ap_adicional_id', $removido->id)->first()->delete();
        $borda = Pergunta::factory()->daCategoria($pizzas)->comOpcoes(['Catupiry' => 12.00])->create(['pergunta_texto' => 'Escolha a borda']);
        $this->publicar($calabresa, 64.90);
        $this->publicar($portuguesa, 69.90);

        $produto = $this->produtoDoCatalogo($this->montar(), $calabresa);

        $this->assertSame([
            'id' => 'adicionais',
            'nome' => 'Adicionais',
            'minimo' => 0,
            'maximo' => 2,
            'tipo_preco' => 'soma',
            'opcoes' => [
                ['id' => 'adicional:'.$cebola->id, 'nome' => 'Cebola', 'preco' => 2.75, 'disponivel' => true],
                ['id' => 'adicional:'.$bacon->id, 'nome' => 'Bacon', 'preco' => 8.80, 'disponivel' => true],
            ],
        ], $this->grupo($produto, 'adicionais'));
        $this->assertSame(13.20, $this->grupo($produto, 'pergunta:'.$borda->id)['opcoes'][0]['preco']);
        $this->assertSame(69.90, $this->grupo($produto, 'sabores')['opcoes'][0]['preco']);
        $this->assertSame(64.90, $produto['preco']);
        $this->assertSame(['sabores', 'pergunta:'.$borda->id, 'adicionais'], array_column($produto['grupos_opcoes'], 'id'));
    }

    public function test_categorias_so_com_produto_publicado_com_ordem_e_disponibilidade(): void
    {
        $bebidas = $this->categoria('Bebidas', ['categoria_ordem' => 3, 'categoria_cardapio' => false]);
        $pizzas = $this->categoria('Pizzas', ['categoria_ordem' => 1]);
        $vazia = $this->categoria('Sobremesas', ['categoria_ordem' => 2]);
        $soInativo = $this->categoria('Porções', ['categoria_ordem' => 4]);
        $this->publicar($this->produto($bebidas, 'Refrigerante'));
        $this->publicar($this->produto($pizzas, 'Calabresa'));
        $this->produto($vazia, 'Pudim');
        $this->publicar($this->produto($soInativo, 'Batata'), ativo: false);

        $catalogo = $this->montar();

        $this->assertSame([
            ['id' => $pizzas->id, 'nome' => 'Pizzas', 'ordem' => 1, 'disponivel' => true],
            ['id' => $bebidas->id, 'nome' => 'Bebidas', 'ordem' => 3, 'disponivel' => false],
        ], $catalogo['categorias']);
        $this->assertSame([$pizzas->id, $bebidas->id], array_column($catalogo['produtos'], 'categoria_id'));
    }

    public function test_ids_tipados_e_campos_do_produto(): void
    {
        Storage::disk('public')->putFileAs('fotos_produtos', UploadedFile::fake()->image('smash.jpg'), 'smash.jpg');
        $lanches = $this->categoria('Lanches', ['categoria_preposicao_padrao' => 'de']);
        $comFoto = $this->produto($lanches, 'Smash', [
            'produto_exibe_categoria' => true,
            'produto_codimentacao' => '  Pão, carne e queijo  ',
            'produto_foto' => 'fotos_produtos/smash.jpg',
        ]);
        $semFoto = $this->produto($lanches, 'Salada', ['produto_codimentacao' => '   ']);
        $molho = Pergunta::factory()->doProduto($comFoto)->comOpcoes(['Barbecue' => 1.00])->create();
        $bacon = $this->adicional($comFoto, 'Bacon', 8.00);
        $this->publicar($comFoto, 30.00);
        $this->publicar($semFoto, 25.00);

        $catalogo = $this->montar();
        $produto = $this->produtoDoCatalogo($catalogo, $comFoto);

        $this->assertSame($comFoto->id, $produto['id']);
        $this->assertSame($lanches->id, $produto['categoria_id']);
        $this->assertSame($lanches->id, $catalogo['categorias'][0]['id']);
        $this->assertSame('Lanches de Smash', $produto['nome']);
        $this->assertSame('Pão, carne e queijo', $produto['descricao']);
        $this->assertSame(Storage::disk('public')->url('fotos_produtos/smash.jpg'), $produto['imagem_url']);
        $this->assertSame('pergunta:'.$molho->id, $produto['grupos_opcoes'][0]['id']);
        $this->assertSame('pergunta_opcao:'.$molho->opcoes()->sole()->id, $produto['grupos_opcoes'][0]['opcoes'][0]['id']);
        $this->assertSame('adicional:'.$bacon->id, $produto['grupos_opcoes'][1]['opcoes'][0]['id']);

        $produtoSemFoto = $this->produtoDoCatalogo($catalogo, $semFoto);
        $this->assertNull($produtoSemFoto['imagem_url']);
        $this->assertNull($produtoSemFoto['descricao']);
        $this->assertSame([], $produtoSemFoto['grupos_opcoes']);
    }

    public function test_quantidade_de_consultas_nao_cresce_com_os_produtos(): void
    {
        $poucos = $this->canalComCardapio(5);
        $muitos = $this->canalComCardapio(20);

        $this->assertSame($this->consultasParaMontar($poucos), $this->consultasParaMontar($muitos));
    }

    public function test_conector_open_delivery_ainda_nao_implementado(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Conector ainda não implementado');

        ConectorCanalEnum::OPEN_DELIVERY->conector();
    }

    /**
     * Canal com N pizzas de sabores (pergunta da categoria) e N lanches com
     * pergunta própria e dois adicionais, em categorias próprias do canal.
     */
    private function canalComCardapio(int $quantidade): CanalIntegracao
    {
        $canal = CanalIntegracao::factory()->create();
        $pizzas = $this->categoriaDeSabores("Pizza {$quantidade}", [1, 2, 3]);
        Pergunta::factory()->daCategoria($pizzas)->comOpcoes(['Catupiry' => 12.00, 'Cheddar' => 10.00])->create();
        $lanches = $this->categoria("Lanches {$quantidade}");

        for ($i = 1; $i <= $quantidade; $i++) {
            $this->publicar($this->produto($pizzas, "Sabor {$i}"), canal: $canal);

            $lanche = $this->produto($lanches, "Lanche {$i}");
            Pergunta::factory()->doProduto($lanche)->comOpcoes(['Maionese' => 0, 'Ketchup' => 0])->create();
            $this->adicional($lanche, "Bacon {$quantidade}-{$i}", 8.00);
            $this->adicional($lanche, "Ovo {$quantidade}-{$i}", 3.00);
            $this->publicar($lanche, canal: $canal);
        }

        return $canal;
    }

    private function consultasParaMontar(CanalIntegracao $canal): int
    {
        $canal->refresh();
        DB::flushQueryLog();
        DB::enableQueryLog();

        $catalogo = app(CatalogoDoCanal::class)->montar($canal);

        $consultas = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertNotEmpty($catalogo['produtos']);

        return $consultas;
    }
}

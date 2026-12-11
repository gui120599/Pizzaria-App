<?php

namespace Tests\Feature\Integracao;

use App\Enums\ProdutoTipoEnum;
use App\Enums\RegraPrecoSaboresEnum;
use App\Models\AdicionaisProduto;
use App\Models\Adicional;
use App\Models\CanalIntegracao;
use App\Models\CanalProduto;
use App\Models\Categoria;
use App\Models\Pergunta;
use App\Models\Produto;
use App\Models\QuantidadeSabor;
use App\Services\Integracao\Catalogo\CatalogoPublicado;
use App\Services\Integracao\TokenCanalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CatalogoParceiroTest extends TestCase
{
    use RefreshDatabase;

    private const URL_CATALOGO = '/api/parceiros/v1/catalogo';

    private const URL_VERSAO = '/api/parceiros/v1/catalogo/versao';

    private Categoria $pizzas;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->pizzas = Categoria::create([
            'categoria_nome' => 'Pizza Grande',
            'categoria_cardapio' => true,
            'categoria_ordem' => 1,
            'categoria_permite_sabores' => true,
            'categoria_regra_preco_sabores' => RegraPrecoSaboresEnum::MEDIA,
        ]);
        QuantidadeSabor::factory()->sabores(1)->create(['quantidade_sabor_categoria_id' => $this->pizzas->id]);
        QuantidadeSabor::factory()->sabores(2)->create(['quantidade_sabor_categoria_id' => $this->pizzas->id]);
        Pergunta::factory()->daCategoria($this->pizzas)->comOpcoes(['Catupiry' => 12.00])
            ->create(['pergunta_texto' => 'Escolha a borda', 'pergunta_minimo' => 1, 'pergunta_maximo' => 1]);
    }

    private function pizza(string $descricao): Produto
    {
        return Produto::create([
            'produto_descricao' => $descricao,
            'produto_categoria_id' => $this->pizzas->id,
            'produto_tipo' => ProdutoTipoEnum::PRODUZIDO->value,
            'produto_preco_venda' => 50.00,
            'produto_cardapio' => true,
            'produto_controla_estoque' => false,
            'produto_codimentacao' => 'Molho, mussarela e '.mb_strtolower($descricao),
        ]);
    }

    private function publicar(CanalIntegracao $canal, Produto $produto, float $preco): CanalProduto
    {
        return CanalProduto::factory()->doCanal($canal)->doProduto($produto)->create(['preco' => $preco]);
    }

    private function tokenDo(CanalIntegracao $canal): string
    {
        return app(TokenCanalService::class)->gerar($canal);
    }

    public function test_catalogo_responde_com_a_estrutura_do_contrato(): void
    {
        $canal = CanalIntegracao::factory()->create();
        $calabresa = $this->pizza('Calabresa');
        $adicional = Adicional::create(['adicional_nome' => 'Bacon', 'adicional_valor' => 8.00]);
        AdicionaisProduto::create(['ap_adicional_id' => $adicional->id, 'ap_produto_id' => $calabresa->id]);
        $this->publicar($canal, $calabresa, 64.90);
        $this->publicar($canal, $this->pizza('Portuguesa'), 69.90);

        $this->withToken($this->tokenDo($canal))->getJson(self::URL_CATALOGO)
            ->assertOk()
            ->assertJsonStructure([
                'versao',
                'gerado_em',
                'categorias' => [['id', 'nome', 'ordem', 'disponivel']],
                'produtos' => [[
                    'id', 'categoria_id', 'nome', 'descricao', 'imagem_url', 'preco', 'disponivel',
                    'grupos_opcoes' => [['id', 'nome', 'minimo', 'maximo', 'tipo_preco', 'opcoes' => [['id', 'nome', 'preco', 'disponivel']]]],
                ]],
            ])
            ->assertJsonPath('produtos.0.id', $calabresa->id)
            ->assertJsonPath('produtos.0.preco', 64.9)
            ->assertJsonPath('produtos.0.grupos_opcoes.0.quantidades_permitidas', [1])
            ->assertJsonCount(3, 'produtos.0.grupos_opcoes');
    }

    public function test_versao_e_a_mesma_do_catalogo(): void
    {
        $canal = CanalIntegracao::factory()->create();
        $this->publicar($canal, $this->pizza('Calabresa'), 64.90);
        $token = $this->tokenDo($canal);

        $catalogo = $this->withToken($token)->getJson(self::URL_CATALOGO)->assertOk();

        $this->withToken($token)->getJson(self::URL_VERSAO)
            ->assertOk()
            ->assertExactJson([
                'versao' => $catalogo->json('versao'),
                'gerado_em' => $catalogo->json('gerado_em'),
            ]);
        $this->assertSame(64, strlen($catalogo->json('versao')));
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $catalogo->json('gerado_em'));
    }

    public function test_mudar_o_preco_do_canal_e_esquecer_o_cache_muda_a_versao(): void
    {
        $canal = CanalIntegracao::factory()->create();
        $vinculo = $this->publicar($canal, $this->pizza('Calabresa'), 64.90);
        $token = $this->tokenDo($canal);
        $antes = $this->withToken($token)->getJson(self::URL_VERSAO)->json('versao');

        $vinculo->update(['preco' => 66.90]);
        $this->assertSame($antes, $this->withToken($token)->getJson(self::URL_VERSAO)->json('versao'));

        app(CatalogoPublicado::class)->esquecer($canal);

        $this->assertNotSame($antes, $this->withToken($token)->getJson(self::URL_VERSAO)->json('versao'));
        $this->withToken($token)->getJson(self::URL_CATALOGO)->assertJsonPath('produtos.0.preco', 66.9);
    }

    public function test_sem_mudanca_a_versao_e_estavel(): void
    {
        $canal = CanalIntegracao::factory()->create();
        $this->publicar($canal, $this->pizza('Calabresa'), 64.90);
        $this->publicar($canal, $this->pizza('Portuguesa'), 69.90);
        $token = $this->tokenDo($canal);

        $primeira = $this->withToken($token)->getJson(self::URL_VERSAO)->json('versao');
        $this->assertSame($primeira, $this->withToken($token)->getJson(self::URL_VERSAO)->json('versao'));

        app(CatalogoPublicado::class)->esquecer($canal);
        $this->travel(5)->minutes();

        $this->assertSame($primeira, $this->withToken($token)->getJson(self::URL_VERSAO)->json('versao'));
    }

    public function test_canal_nao_ve_produtos_de_outro_canal(): void
    {
        $canalA = CanalIntegracao::factory()->create();
        $canalB = CanalIntegracao::factory()->create();
        $calabresa = $this->pizza('Calabresa');
        $portuguesa = $this->pizza('Portuguesa');
        $this->publicar($canalA, $calabresa, 64.90);
        $this->publicar($canalB, $portuguesa, 69.90);

        $produtosDoA = $this->withToken($this->tokenDo($canalA))->getJson(self::URL_CATALOGO)->assertOk()->json('produtos');

        $this->assertSame([$calabresa->id], array_column($produtosDoA, 'id'));
        $this->assertNotContains('sabores', array_column($produtosDoA[0]['grupos_opcoes'], 'id'));
    }
}

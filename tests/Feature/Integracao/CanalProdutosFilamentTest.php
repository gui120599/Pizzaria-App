<?php

namespace Tests\Feature\Integracao;

use App\Enums\ProdutoTipoEnum;
use App\Filament\Resources\CanaisIntegracao\Pages\EditCanalIntegracao;
use App\Filament\Resources\CanaisIntegracao\RelationManagers\ProdutosRelationManager;
use App\Models\CanalIntegracao;
use App\Models\CanalProduto;
use App\Models\Categoria;
use App\Models\Produto;
use App\Models\User;
use App\Services\Integracao\TokenCanalService;
use Filament\Actions\EditAction;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class CanalProdutosFilamentTest extends TestCase
{
    use RefreshDatabase;

    private CanalIntegracao $canal;

    private Categoria $pizzas;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->actingAs(User::factory()->admin()->create(['name_first' => 'Admin']));
        $this->canal = CanalIntegracao::factory()->create();
        $this->pizzas = Categoria::create(['categoria_nome' => 'Pizzas', 'categoria_cardapio' => true, 'categoria_ordem' => 1]);
    }

    private function produto(string $descricao, float $precoVenda, ?Categoria $categoria = null, ProdutoTipoEnum $tipo = ProdutoTipoEnum::PRODUZIDO): Produto
    {
        return Produto::create([
            'produto_descricao' => $descricao,
            'produto_categoria_id' => ($categoria ?? $this->pizzas)->id,
            'produto_tipo' => $tipo->value,
            'produto_preco_venda' => $precoVenda,
            'produto_cardapio' => true,
            'produto_controla_estoque' => false,
        ]);
    }

    private function vinculo(Produto $produto, float $preco, bool $ativo = true): CanalProduto
    {
        return CanalProduto::factory()->doCanal($this->canal)->doProduto($produto)->create(['preco' => $preco, 'ativo' => $ativo]);
    }

    private function relationManager(): mixed
    {
        return Livewire::test(ProdutosRelationManager::class, [
            'ownerRecord' => $this->canal,
            'pageClass' => EditCanalIntegracao::class,
        ]);
    }

    /**
     * @return array<int, float> preço publicado por id de produto
     */
    private function catalogoPublicado(string $token): array
    {
        return collect($this->withToken($token)->getJson('/api/parceiros/v1/catalogo')->assertOk()->json('produtos'))
            ->mapWithKeys(fn (array $produto): array => [$produto['id'] => $produto['preco']])
            ->all();
    }

    public function test_edicao_do_canal_mostra_a_aba_de_produtos(): void
    {
        $this->get(EditCanalIntegracao::getUrl(['record' => $this->canal]))
            ->assertOk()
            ->assertSeeLivewire(ProdutosRelationManager::class);
    }

    public function test_adicionar_produtos_com_acrescimo_grava_o_preco_arredondado(): void
    {
        $calabresa = $this->produto('Calabresa', 45.90);
        $portuguesa = $this->produto('Portuguesa', 52.35);

        $this->relationManager()
            ->callAction(TestAction::make('adicionarProdutos')->table(), [
                'produtos' => [$calabresa->id, $portuguesa->id],
                'percentual' => 10,
            ])
            ->assertHasNoActionErrors()
            ->assertNotified();

        $this->assertDatabaseHas('canal_produtos', ['canal_id' => $this->canal->id, 'produto_id' => $calabresa->id, 'preco' => 50.49, 'ativo' => true]);
        $this->assertDatabaseHas('canal_produtos', ['canal_id' => $this->canal->id, 'produto_id' => $portuguesa->id, 'preco' => 57.59, 'ativo' => true]);
    }

    public function test_adicionar_produtos_oferece_so_vendaveis_sem_vinculo(): void
    {
        $calabresa = $this->produto('Calabresa', 45.90);
        $jaNoCanal = $this->produto('Mussarela', 40.00);
        $insumo = $this->produto('Farinha', 5.00, tipo: ProdutoTipoEnum::INSUMO);
        $this->vinculo($jaNoCanal, 44.00, ativo: false);

        $this->relationManager()
            ->mountAction(TestAction::make('adicionarProdutos')->table())
            ->assertFormFieldExists('produtos', function ($select) use ($calabresa, $jaNoCanal, $insumo): bool {
                $ofertados = array_keys($select->getOptions());
                $this->assertContains($calabresa->id, $ofertados);
                $this->assertNotContains($jaNoCanal->id, $ofertados);
                $this->assertNotContains($insumo->id, $ofertados);

                return true;
            });
    }

    public function test_habilitar_categoria_cria_vinculos_novos_inclusive_da_subcategoria_e_reativa_inativos(): void
    {
        $doces = Categoria::create(['categoria_nome' => 'Pizzas Doces', 'categoria_pai_id' => $this->pizzas->id]);
        $bebidas = Categoria::create(['categoria_nome' => 'Bebidas']);

        $calabresa = $this->produto('Calabresa', 50.00);
        $chocolate = $this->produto('Chocolate', 40.00, $doces);
        $jaAtiva = $this->produto('Mussarela', 45.00);
        $inativa = $this->produto('Atum', 48.00);
        $refrigerante = $this->produto('Refrigerante', 10.00, $bebidas);
        $excluida = $this->produto('Excluída', 30.00);
        $excluida->delete();

        $vinculoAtivo = $this->vinculo($jaAtiva, 47.00);
        $vinculoInativo = $this->vinculo($inativa, 49.00, ativo: false);

        $this->relationManager()
            ->callAction(TestAction::make('habilitarCategoria')->table(), [
                'categoria_id' => $this->pizzas->id,
                'percentual' => 20,
            ])
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas('canal_produtos', ['canal_id' => $this->canal->id, 'produto_id' => $calabresa->id, 'preco' => 60.00, 'ativo' => true]);
        $this->assertDatabaseHas('canal_produtos', ['canal_id' => $this->canal->id, 'produto_id' => $chocolate->id, 'preco' => 48.00, 'ativo' => true]);
        $this->assertDatabaseMissing('canal_produtos', ['produto_id' => $refrigerante->id]);
        $this->assertDatabaseMissing('canal_produtos', ['produto_id' => $excluida->id]);

        $this->assertSame('47.00', $vinculoAtivo->fresh()->preco);
        $this->assertTrue($vinculoInativo->fresh()->ativo);
        $this->assertSame('49.00', $vinculoInativo->fresh()->preco);
        $this->assertSame(4, $this->canal->produtos()->count());
    }

    public function test_copiar_preco_do_cardapio_em_massa(): void
    {
        $calabresa = $this->vinculo($this->produto('Calabresa', 50.00), 70.00);
        $portuguesa = $this->vinculo($this->produto('Portuguesa', 33.33), 40.00);
        $intocado = $this->vinculo($this->produto('Mussarela', 45.00), 99.00);

        $this->relationManager()
            ->selectTableRecords([$calabresa->id, $portuguesa->id])
            ->callAction(TestAction::make('copiarPrecoCardapio')->table()->bulk(), [
                'percentual' => 15,
            ])
            ->assertHasNoActionErrors();

        $this->assertSame('57.50', $calabresa->fresh()->preco);
        $this->assertSame('38.33', $portuguesa->fresh()->preco);
        $this->assertSame('99.00', $intocado->fresh()->preco);
    }

    public function test_desativar_em_massa_tira_o_produto_do_catalogo(): void
    {
        $token = app(TokenCanalService::class)->gerar($this->canal);
        $calabresa = $this->produto('Calabresa', 50.00);
        $portuguesa = $this->produto('Portuguesa', 50.00);
        $vinculoCalabresa = $this->vinculo($calabresa, 55.00);
        $this->vinculo($portuguesa, 56.00);

        $this->assertEqualsCanonicalizing([$calabresa->id, $portuguesa->id], array_keys($this->catalogoPublicado($token)));

        $this->relationManager()
            ->selectTableRecords([$vinculoCalabresa->id])
            ->callAction(TestAction::make('desativar')->table()->bulk())
            ->assertHasNoActionErrors();

        $this->assertFalse($vinculoCalabresa->fresh()->ativo);
        $this->assertSame([$portuguesa->id], array_keys($this->catalogoPublicado($token)));
    }

    public function test_remover_do_canal_apaga_o_vinculo(): void
    {
        $vinculo = $this->vinculo($this->produto('Calabresa', 50.00), 55.00);

        $this->relationManager()
            ->selectTableRecords([$vinculo->id])
            ->callAction(TestAction::make('delete')->table()->bulk())
            ->assertHasNoActionErrors();

        $this->assertModelMissing($vinculo);
    }

    public function test_editar_preco_reflete_no_catalogo(): void
    {
        $token = app(TokenCanalService::class)->gerar($this->canal);
        $calabresa = $this->produto('Calabresa', 50.00);
        $vinculo = $this->vinculo($calabresa, 55.00);

        $this->assertSame(55.0, $this->catalogoPublicado($token)[$calabresa->id]);

        $this->relationManager()
            ->callAction(TestAction::make(EditAction::class)->table($vinculo), [
                'preco' => '62,90',
            ])
            ->assertHasNoActionErrors();

        $this->assertSame('62.90', $vinculo->fresh()->preco);
        $this->assertSame(62.9, $this->catalogoPublicado($token)[$calabresa->id]);
    }

    public function test_alternar_ativo_na_tabela_reflete_no_catalogo(): void
    {
        $token = app(TokenCanalService::class)->gerar($this->canal);
        $calabresa = $this->produto('Calabresa', 50.00);
        $vinculo = $this->vinculo($calabresa, 55.00);

        $this->assertArrayHasKey($calabresa->id, $this->catalogoPublicado($token));

        $this->relationManager()
            ->call('updateTableColumnState', 'ativo', (string) $vinculo->id, false);

        $this->assertFalse($vinculo->fresh()->ativo);
        $this->assertArrayNotHasKey($calabresa->id, $this->catalogoPublicado($token));
    }
}

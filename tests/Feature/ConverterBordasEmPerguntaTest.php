<?php

namespace Tests\Feature;

use App\Models\AdicionaisProduto;
use App\Models\Adicional;
use App\Models\Categoria;
use App\Models\Pergunta;
use App\Models\Produto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConverterBordasEmPerguntaTest extends TestCase
{
    use RefreshDatabase;

    private function categoria(string $nome, bool $permiteSabores): Categoria
    {
        return Categoria::create(['categoria_nome' => $nome, 'categoria_permite_sabores' => $permiteSabores]);
    }

    private function produto(Categoria $categoria, string $descricao): Produto
    {
        return Produto::create([
            'produto_descricao' => $descricao,
            'produto_categoria_id' => $categoria->id,
            'produto_tipo' => 'PRODUZIDO',
            'produto_preco_venda' => 50,
        ]);
    }

    private function vincular(Adicional $adicional, Produto ...$produtos): void
    {
        foreach ($produtos as $produto) {
            AdicionaisProduto::create(['ap_adicional_id' => $adicional->id, 'ap_produto_id' => $produto->id]);
        }
    }

    /**
     * @return array{pizza: Categoria, pastel: Categoria, calabresa: Produto, portuguesa: Produto, pastelCarne: Produto, cheddar: Adicional, catupiry: Adicional, bacon: Adicional}
     */
    private function cenario(): array
    {
        $pizza = $this->categoria('Pizza Grande', true);
        $pastel = $this->categoria('Pastel', false);
        $calabresa = $this->produto($pizza, 'Calabresa');
        $portuguesa = $this->produto($pizza, 'Portuguesa');
        $pastelCarne = $this->produto($pastel, 'Carne');

        $cheddar = Adicional::create(['adicional_nome' => 'BORDA CHEDDAR', 'adicional_valor' => 5, 'adicional_ordem' => 1]);
        $catupiry = Adicional::create(['adicional_nome' => 'Borda Catupiry', 'adicional_valor' => 10, 'adicional_ordem' => 2]);
        $bacon = Adicional::create(['adicional_nome' => 'Bacon', 'adicional_valor' => 8]);

        $this->vincular($cheddar, $calabresa, $portuguesa, $pastelCarne);
        $this->vincular($catupiry, $calabresa);
        $this->vincular($bacon, $calabresa);

        return compact('pizza', 'pastel', 'calabresa', 'portuguesa', 'pastelCarne', 'cheddar', 'catupiry', 'bacon');
    }

    public function test_sem_aplicar_so_mostra_e_nao_grava(): void
    {
        $c = $this->cenario();

        $this->artisan('cardapio:converter-bordas')
            ->expectsOutputToContain('Pizza Grande')
            ->expectsOutputToContain('Nada foi gravado')
            ->assertSuccessful();

        $this->assertSame(0, Pergunta::count());
        $this->assertCount(2, $c['calabresa']->adicionais()->get()->where('adicional_nome', '!=', 'Bacon'));
    }

    public function test_aplicar_cria_a_pergunta_da_categoria_e_desfaz_os_vinculos_so_nela(): void
    {
        $c = $this->cenario();

        $this->artisan('cardapio:converter-bordas --aplicar')->assertSuccessful();

        $pergunta = Pergunta::sole();
        $this->assertSame($c['pizza']->id, $pergunta->pergunta_categoria_id);
        $this->assertSame('Escolha a borda', $pergunta->pergunta_texto);
        $this->assertSame([0, 1], [$pergunta->pergunta_minimo, $pergunta->pergunta_maximo]);
        $this->assertSame(
            [['BORDA CHEDDAR', '5.00'], ['Borda Catupiry', '10.00']],
            $pergunta->opcoes()->orderBy('pergunta_opcao_ordem')->get()
                ->map(fn ($opcao): array => [$opcao->pergunta_opcao_nome, $opcao->pergunta_opcao_valor])->all(),
        );

        $this->assertSame(['Bacon'], $c['calabresa']->adicionais()->pluck('adicional_nome')->all());
        $this->assertSame([], $c['portuguesa']->adicionais()->pluck('adicional_nome')->all());
        $this->assertSame(['BORDA CHEDDAR'], $c['pastelCarne']->adicionais()->pluck('adicional_nome')->all(), 'O pastel não permite sabores: fica como está.');
        $this->assertNotNull(Adicional::find($c['cheddar']->id), 'O adicional continua cadastrado.');
    }

    public function test_rodar_de_novo_pula_a_categoria_ja_convertida(): void
    {
        $this->cenario();

        $this->artisan('cardapio:converter-bordas --aplicar')->assertSuccessful();
        $this->artisan('cardapio:converter-bordas --aplicar')
            ->expectsOutputToContain('já tem pergunta de borda')
            ->assertSuccessful();

        $this->assertSame(1, Pergunta::count());
    }

    public function test_categoria_informada_converte_mesmo_sem_sabores(): void
    {
        $c = $this->cenario();

        $this->artisan('cardapio:converter-bordas', ['--categoria' => [$c['pastel']->id], '--aplicar' => true])->assertSuccessful();

        $this->assertSame($c['pastel']->id, Pergunta::sole()->pergunta_categoria_id);
        $this->assertSame([], $c['pastelCarne']->adicionais()->pluck('adicional_nome')->all());
        $this->assertCount(2, $c['calabresa']->adicionais()->get()->where('adicional_nome', '!=', 'Bacon'), 'A pizza não foi pedida: fica como está.');
    }

    public function test_borda_que_valia_para_parte_dos_produtos_e_avisada(): void
    {
        $this->cenario();

        $this->artisan('cardapio:converter-bordas')
            ->expectsOutputToContain('todos (2)')
            ->assertSuccessful();
    }
}

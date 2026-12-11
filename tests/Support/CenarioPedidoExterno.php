<?php

namespace Tests\Support;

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
use App\Models\QuantidadeSabor;

/**
 * Cadastro e payload de pedido de app de delivery (contrato da Fase 2, §3):
 * categorias, produtos publicados no canal, adicionais e perguntas, e o corpo
 * do POST /pedidos. Quem usa cria o canal em `$this->canal` no setUp.
 */
trait CenarioPedidoExterno
{
    protected CanalIntegracao $canal;

    protected function categoria(string $nome): Categoria
    {
        return Categoria::create(['categoria_nome' => $nome, 'categoria_cardapio' => true]);
    }

    /** @param  list<int>  $quantidades */
    protected function categoriaDeSabores(string $nome, array $quantidades, RegraPrecoSaboresEnum $regra = RegraPrecoSaboresEnum::MEDIA): Categoria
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
    protected function produto(Categoria $categoria, string $descricao, array $atributos = []): Produto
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

    protected function publicar(Produto $produto, float $preco, bool $ativo = true): CanalProduto
    {
        return CanalProduto::factory()->doCanal($this->canal)->doProduto($produto)->create(['preco' => $preco, 'ativo' => $ativo]);
    }

    /** @param  list<Produto>  $produtos */
    protected function adicional(array $produtos, string $nome, float $valor): Adicional
    {
        $adicional = Adicional::create(['adicional_nome' => $nome, 'adicional_valor' => $valor]);

        foreach ($produtos as $produto) {
            AdicionaisProduto::create(['ap_adicional_id' => $adicional->id, 'ap_produto_id' => $produto->id]);
        }

        return $adicional;
    }

    protected function opcao(Pergunta $pergunta, string $nome): PerguntaOpcao
    {
        return $pergunta->opcoesAtivas()->where('pergunta_opcao_nome', $nome)->firstOrFail();
    }

    /**
     * @param  list<array{0: string, 1?: float, 2?: int}>  $opcoes  [opcao_id, preco, quantidade]
     * @return array<string, mixed>
     */
    protected function item(Produto $produto, float $precoUnitario, array $opcoes = [], int $quantidade = 1, ?string $observacao = null): array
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
    protected function pedido(array $itens, float $subtotal, float $desconto = 0, float $taxaEntrega = 0, ?float $total = null, ?float $pago = null): array
    {
        $total ??= round($subtotal - $desconto + $taxaEntrega, 2);

        return [
            'id_externo' => 'APPX-1',
            'cliente' => ['nome' => 'Maria', 'telefone' => '64999990000'],
            'itens' => $itens,
            'valores' => ['subtotal' => $subtotal, 'desconto' => $desconto, 'taxa_entrega' => $taxaEntrega, 'total' => $total],
            'pagamento' => ['pago_online' => true, 'metodo' => 'pix', 'valor' => $pago ?? $total],
        ];
    }
}

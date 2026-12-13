<?php

namespace App\Services\Integracao\Catalogo;

use App\Models\CanalIntegracao;
use App\Models\CanalProduto;
use App\Models\Categoria;
use App\Models\Produto;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * Catálogo de um canal de integração no formato neutro do ERP (as chaves do
 * contrato §3, sem `versao`/`gerado_em`). Publica só os produtos com vínculo
 * ativo no canal, pelo preço do canal: promoções são ignoradas (D8) e a
 * disponibilidade segue o cardápio online (D7).
 *
 * Ordem: categorias por categoria_ordem e nome; produtos por categoria e,
 * dentro dela, como o cardápio online (produto_ordem e descrição). O id
 * desempata, para a versão do catálogo não oscilar entre montagens.
 *
 * @phpstan-import-type Grupo from GruposOpcoesBuilder
 */
class CatalogoDoCanal
{
    /**
     * @return array{
     *     categorias: list<array{id: int, nome: string, ordem: int, disponivel: bool}>,
     *     produtos: list<array{
     *         id: int,
     *         categoria_id: int,
     *         nome: string,
     *         descricao: ?string,
     *         imagem_url: ?string,
     *         preco: float,
     *         disponivel: bool,
     *         grupos_opcoes: list<Grupo>
     *     }>
     * }
     */
    public function montar(CanalIntegracao $canal): array
    {
        $publicados = $this->vinculosPublicados($canal);
        $grupos = new GruposOpcoesBuilder($publicados, (float) $canal->percentual_acrescimo_opcoes);

        return [
            'categorias' => $publicados
                ->map(fn (CanalProduto $vinculo): Categoria => $vinculo->produto->categoria)
                ->unique('id')
                ->map(fn (Categoria $categoria): array => [
                    'id' => (int) $categoria->id,
                    'nome' => (string) $categoria->categoria_nome,
                    'ordem' => (int) $categoria->categoria_ordem,
                    'disponivel' => (bool) $categoria->categoria_cardapio,
                ])
                ->values()
                ->all(),
            'produtos' => $publicados
                ->map(fn (CanalProduto $vinculo): array => $this->produto($vinculo, $grupos))
                ->values()
                ->all(),
        ];
    }

    /**
     * Vínculos ativos do canal com produto e categoria não excluídos, numa
     * consulta só (mais o eager loading de tudo que os grupos usam). Com
     * $categoriaId, só os daquela categoria: é o que basta para montar os
     * grupos de um produto (os sabores são da mesma categoria), como faz a
     * tradução dos pedidos recebidos do app.
     *
     * @return Collection<int, CanalProduto>
     */
    public function vinculosPublicados(CanalIntegracao $canal, ?int $categoriaId = null): Collection
    {
        return CanalProduto::query()
            ->select('canal_produtos.*')
            ->join('produtos', 'produtos.id', '=', 'canal_produtos.produto_id')
            ->join('categorias', 'categorias.id', '=', 'produtos.produto_categoria_id')
            ->where('canal_produtos.canal_id', $canal->id)
            ->where('canal_produtos.ativo', true)
            ->whereNull('produtos.deleted_at')
            ->whereNull('categorias.deleted_at')
            ->when($categoriaId !== null, fn (Builder $query): Builder => $query->where('produtos.produto_categoria_id', $categoriaId))
            ->orderBy('categorias.categoria_ordem')
            ->orderBy('categorias.categoria_nome')
            ->orderBy('categorias.id')
            ->orderBy('produtos.produto_ordem')
            ->orderBy('produtos.produto_descricao')
            ->orderBy('produtos.id')
            ->with([
                'produto.categoria.quantidadesSabores',
                'produto.categoria.pai.quantidadesSabores',
                'produto.adicionais',
                'produto.perguntas' => fn (HasMany $query): HasMany => $query->ativas(),
                'produto.perguntas.opcoesAtivas',
            ])
            ->get();
    }

    /**
     * @return array{id: int, categoria_id: int, nome: string, descricao: ?string, imagem_url: ?string, preco: float, disponivel: bool, grupos_opcoes: list<Grupo>}
     */
    private function produto(CanalProduto $vinculo, GruposOpcoesBuilder $grupos): array
    {
        /** @var Produto $produto */
        $produto = $vinculo->produto;
        $descricao = trim((string) $produto->produto_codimentacao);

        return [
            'id' => (int) $produto->id,
            'categoria_id' => (int) $produto->produto_categoria_id,
            'nome' => $produto->nomeExibicao(),
            'descricao' => $descricao !== '' ? $descricao : null,
            'imagem_url' => $produto->temFoto() ? $produto->getImagemUrl() : null,
            'preco' => round((float) $vinculo->preco, 2),
            'disponivel' => $produto->visivelNoCardapio(),
            'grupos_opcoes' => $grupos->para($produto),
        ];
    }
}

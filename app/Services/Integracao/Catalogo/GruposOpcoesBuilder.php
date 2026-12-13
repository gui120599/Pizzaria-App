<?php

namespace App\Services\Integracao\Catalogo;

use App\Enums\RegraPrecoSaboresEnum;
use App\Models\Adicional;
use App\Models\CanalProduto;
use App\Models\Categoria;
use App\Models\Pergunta;
use App\Models\PerguntaOpcao;
use App\Models\Produto;
use App\Models\QuantidadeSabor;
use App\Support\RateioCentavos;
use Illuminate\Support\Collection;

/**
 * Grupos de opções de um produto do catálogo do canal, na ordem: sabores
 * (D1/D2), perguntas (D3) e adicionais (D4). O acréscimo do canal (D5) vale
 * para adicionais e opções de pergunta, nunca para os sabores. Grupo sem
 * opção é omitido.
 *
 * Uma instância serve a uma montagem de catálogo: recebe os vínculos
 * publicados do canal e memoiza as perguntas por categoria.
 *
 * @phpstan-type Opcao array{id: string, nome: string, preco: float, disponivel: bool}
 * @phpstan-type Grupo array{id: string, nome: string, minimo: int, maximo: int, tipo_preco: string, quantidades_permitidas?: list<int>, opcoes: list<Opcao>}
 */
class GruposOpcoesBuilder
{
    /** @var array<int, Collection<int, Pergunta>> */
    private array $perguntasPorCategoria = [];

    /** @var Collection<int, Collection<int, CanalProduto>> */
    private Collection $publicadosPorCategoria;

    /**
     * @param  Collection<int, CanalProduto>  $publicados  vínculos ativos do canal, já na ordem do cardápio
     */
    public function __construct(Collection $publicados, private float $percentualAcrescimo)
    {
        $this->publicadosPorCategoria = $publicados->groupBy(fn (CanalProduto $vinculo): int => (int) $vinculo->produto->produto_categoria_id);
    }

    /**
     * @return list<Grupo>
     */
    public function para(Produto $produto): array
    {
        return array_values(array_filter([
            $this->sabores($produto),
            ...$this->perguntas($produto),
            $this->adicionais($produto),
        ]));
    }

    /**
     * Sabores (meio a meio): os outros produtos publicados da mesma categoria,
     * com o preço do canal de cada um. Só existe se a categoria permite sabores
     * e tem quantidade ≥ 2 cadastrada.
     *
     * @return Grupo|null
     */
    private function sabores(Produto $produto): ?array
    {
        $categoria = $produto->categoria;

        if (! $categoria?->categoria_permite_sabores) {
            return null;
        }

        $quantidadesExtras = $categoria->quantidadesSaboresResolvidas()
            ->map(fn (QuantidadeSabor $quantidade): int => (int) $quantidade->quantidade_sabor_quantidade)
            ->filter(fn (int $quantidade): bool => $quantidade >= 2)
            ->map(fn (int $quantidade): int => $quantidade - 1)
            ->unique()
            ->sort()
            ->values()
            ->all();

        if ($quantidadesExtras === []) {
            return null;
        }

        $opcoes = ($this->publicadosPorCategoria->get((int) $produto->produto_categoria_id) ?? collect())
            ->reject(fn (CanalProduto $vinculo): bool => $vinculo->produto_id === $produto->id)
            ->map(fn (CanalProduto $vinculo): array => [
                'id' => 'sabor:'.$vinculo->produto_id,
                'nome' => (string) $vinculo->produto->produto_descricao,
                'preco' => round((float) $vinculo->preco, 2),
                'disponivel' => $vinculo->produto->visivelNoCardapio(),
            ])
            ->values()
            ->all();

        if ($opcoes === []) {
            return null;
        }

        return [
            'id' => 'sabores',
            'nome' => 'Sabores',
            'minimo' => 0,
            'maximo' => $categoria->maxSabores() - 1,
            'tipo_preco' => strtolower($categoria->regraPrecoSaboresResolvida()->value),
            'quantidades_permitidas' => $quantidadesExtras,
            'opcoes' => $opcoes,
        ];
    }

    /**
     * Uma pergunta = um grupo. Produto em categoria com sabores responde só as
     * perguntas da categoria (regra da pizza de sabores no ERP); os demais, as
     * da categoria (mãe primeiro) e depois as do próprio produto, como
     * Produto::perguntasAplicaveis(), mas sem consulta por produto.
     *
     * @return list<Grupo>
     */
    private function perguntas(Produto $produto): array
    {
        $daCategoria = $produto->categoria ? $this->perguntasDaCategoria($produto->categoria) : collect();

        $perguntas = $produto->categoria?->categoria_permite_sabores
            ? $daCategoria
            : $daCategoria->concat($produto->perguntas->filter(fn (Pergunta $pergunta): bool => (bool) $pergunta->pergunta_ativa));

        return $perguntas
            ->map(fn (Pergunta $pergunta): array => [
                'id' => 'pergunta:'.$pergunta->id,
                'nome' => (string) $pergunta->pergunta_texto,
                'minimo' => (int) $pergunta->pergunta_minimo,
                'maximo' => (int) $pergunta->pergunta_maximo,
                'tipo_preco' => 'soma',
                'opcoes' => $pergunta->opcoesAtivas
                    ->map(fn (PerguntaOpcao $opcao): array => [
                        'id' => 'pergunta_opcao:'.$opcao->id,
                        'nome' => (string) $opcao->pergunta_opcao_nome,
                        'preco' => $this->comAcrescimo($opcao->pergunta_opcao_valor),
                        'disponivel' => true,
                    ])
                    ->values()
                    ->all(),
            ])
            ->filter(fn (array $grupo): bool => $grupo['opcoes'] !== [])
            ->values()
            ->all();
    }

    /**
     * Grupo sintético com os adicionais vinculados ao produto, cada um no
     * máximo uma vez, na ordem de Produto::adicionais().
     *
     * @return Grupo|null
     */
    private function adicionais(Produto $produto): ?array
    {
        if ($produto->adicionais->isEmpty()) {
            return null;
        }

        return [
            'id' => 'adicionais',
            'nome' => 'Adicionais',
            'minimo' => 0,
            'maximo' => $produto->adicionais->count(),
            'tipo_preco' => 'soma',
            'opcoes' => $produto->adicionais
                ->map(fn (Adicional $adicional): array => [
                    'id' => 'adicional:'.$adicional->id,
                    'nome' => (string) $adicional->adicional_nome,
                    'preco' => $this->comAcrescimo($adicional->adicional_valor),
                    'disponivel' => true,
                ])
                ->values()
                ->all(),
        ];
    }

    /** @return Collection<int, Pergunta> */
    private function perguntasDaCategoria(Categoria $categoria): Collection
    {
        return $this->perguntasPorCategoria[$categoria->id] ??= $categoria->perguntasAplicaveis();
    }

    /** Valor do cadastro com o percentual de acréscimo do canal (D5), em 2 casas. */
    private function comAcrescimo(float|int|string|null $valor): float
    {
        return round((float) $valor * (1 + $this->percentualAcrescimo / 100), 2);
    }

    /**
     * Preço da pizza de sabores pelo `tipo_preco` que o grupo `sabores`
     * anuncia (D2), a partir dos preços do canal do produto e dos sabores
     * escolhidos. MEDIA soma a fatia de 1/N de cada preço em centavos, como o
     * PrecificadorService faz no balcão; MAIOR é o preço mais alto.
     *
     * @param  list<float>  $precos  preço do canal de cada sabor, o produto do item primeiro
     */
    public static function precoDaPizza(RegraPrecoSaboresEnum $regra, array $precos): float
    {
        if ($precos === []) {
            return 0.0;
        }

        if ($regra === RegraPrecoSaboresEnum::MAIOR) {
            return round(max($precos), 2);
        }

        $quantidade = count($precos);
        $centavos = 0;

        foreach (array_values($precos) as $indice => $preco) {
            $centavos += RateioCentavos::fatiaCentavos($preco, $quantidade, $indice);
        }

        return $centavos / 100;
    }
}

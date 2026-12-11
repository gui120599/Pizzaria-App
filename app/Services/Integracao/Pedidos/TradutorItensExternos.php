<?php

namespace App\Services\Integracao\Pedidos;

use App\Exceptions\PedidoExternoInvalidoException;
use App\Models\CanalIntegracao;
use App\Models\CanalProduto;
use App\Models\ItensPedido;
use App\Models\Produto;
use App\Models\QuantidadeSabor;
use App\Services\Integracao\Catalogo\CatalogoDoCanal;
use App\Services\Integracao\Catalogo\GruposOpcoesBuilder;
use App\Services\LancamentoItemPedidoService;
use App\Services\LinhaPrecificada;
use App\Support\RateioCentavos;
use Illuminate\Support\Collection;

/**
 * Traduz os itens de um pedido recebido do app (contrato da Fase 2, §3) em
 * linhas de item do ERP, sem PrecificadorService e sem promoções:
 *
 * - valida contra os grupos que o catálogo do canal publica para o produto
 *   (GruposOpcoesBuilder), de modo que vale o que o app viu (D19): produto e
 *   sabores com vínculo ativo, sabores da mesma categoria e em quantidade
 *   permitida, opções que são das perguntas do produto e dentro do mín/máx,
 *   adicional vinculado a todos os sabores, cada opção no máximo uma vez, e
 *   os totais do pedido;
 * - monta a linha com os preços que o app mandou (D18): unitário, adicionais
 *   e opções de pergunta; na pizza de sabores, percentual e rótulo da
 *   categoria e `valor_fatia` rateado pelo percentual;
 * - compara cada preço com o do canal (tolerância de R$ 0,01) e registra a
 *   diferença como alerta `divergencia_preco`; produto ou sabor pausado vira
 *   alerta `produto_pausado`. Nenhum dos dois recusa o pedido.
 *
 * O formato do payload (tipos e campos obrigatórios) é do Form Request; aqui
 * ficam as regras que dependem do cadastro.
 *
 * @phpstan-import-type Grupo from GruposOpcoesBuilder
 * @phpstan-import-type Opcao from GruposOpcoesBuilder
 * @phpstan-import-type Alerta from ItensTraduzidos
 */
class TradutorItensExternos
{
    /** Diferença máxima aceita entre dois valores, em centavos. */
    private const TOLERANCIA_CENTAVOS = 1;

    public function __construct(
        private CatalogoDoCanal $catalogo,
        private LancamentoItemPedidoService $lancamento,
    ) {}

    /**
     * @param  array{itens?: list<array<string, mixed>>, valores?: array<string, mixed>, pagamento?: array<string, mixed>}  $dados  corpo do POST /pedidos
     *
     * @throws PedidoExternoInvalidoException com todos os erros do pedido, por caminho
     */
    public function traduzir(CanalIntegracao $canal, array $dados): ItensTraduzidos
    {
        $erros = [];
        $alertas = [];
        $linhas = [];
        /** @var array<int, array{publicados: Collection<int, CanalProduto>, grupos: GruposOpcoesBuilder}> $porCategoria */
        $porCategoria = [];

        foreach (array_values($dados['itens'] ?? []) as $indice => $item) {
            $linha = $this->item($canal, (array) $item, $indice, $porCategoria, $erros, $alertas);

            if ($linha !== null) {
                $linhas[] = $linha;
            }
        }

        $this->conferirValores($dados, $erros);

        if ($erros !== []) {
            throw new PedidoExternoInvalidoException($erros);
        }

        return new ItensTraduzidos($linhas, $alertas);
    }

    /**
     * Uma linha do pedido, ou null se o item tem erro (os erros e alertas vão
     * para os acumuladores).
     *
     * @param  array<string, mixed>  $item
     * @param  array<int, array{publicados: Collection<int, CanalProduto>, grupos: GruposOpcoesBuilder}>  $porCategoria
     * @param  array<string, list<string>>  $erros
     * @param  list<Alerta>  $alertas
     */
    private function item(CanalIntegracao $canal, array $item, int $indice, array &$porCategoria, array &$erros, array &$alertas): ?LinhaPrecificada
    {
        $caminho = "itens.{$indice}";
        $errosAntes = count($erros, COUNT_RECURSIVE);
        $produtoId = (int) ($item['produto_id'] ?? 0);
        $vinculo = $this->vinculo($canal, $produtoId, $porCategoria);

        if ($vinculo === null) {
            $erros["{$caminho}.produto_id"][] = "O produto {$produtoId} não existe ou não está habilitado neste canal.";

            return null;
        }

        /** @var Produto $produto */
        $produto = $vinculo->produto;
        $daCategoria = $porCategoria[(int) $produto->produto_categoria_id];
        /** @var Collection<string, Grupo> $grupos */
        $grupos = collect($daCategoria['grupos']->para($produto))->keyBy('id');

        /** @var array<string, array{grupo: Grupo, opcao: Opcao}> $publicadas */
        $publicadas = [];

        foreach ($grupos as $grupo) {
            foreach ($grupo['opcoes'] as $opcao) {
                $publicadas[$opcao['id']] = ['grupo' => $grupo, 'opcao' => $opcao];
            }
        }

        $sabores = [];
        $saboresEnviados = 0;
        /** @var array<string, array<string, float>> $escolhidasPorPergunta grupo => opção => preço enviado */
        $escolhidasPorPergunta = [];
        /** @var array<int, array{opcao: Opcao, preco: float}> $adicionais posição da opção no item => adicional */
        $adicionais = [];
        $vistas = [];

        foreach (array_values((array) ($item['opcoes'] ?? [])) as $posicao => $enviada) {
            $caminhoOpcao = "{$caminho}.opcoes.{$posicao}";
            $opcaoId = (string) ($enviada['opcao_id'] ?? '');
            $preco = round((float) ($enviada['preco'] ?? 0), 2);
            $tipo = str_contains($opcaoId, ':') ? strstr($opcaoId, ':', true) : '';
            $publicada = $publicadas[$opcaoId] ?? null;

            if ((float) ($enviada['quantidade'] ?? 1) > 1) {
                $erros["{$caminhoOpcao}.quantidade"][] = 'Cada opção vai no máximo uma vez por item.';
            }

            if (isset($vistas[$opcaoId])) {
                $erros["{$caminhoOpcao}.opcao_id"][] = "A opção {$opcaoId} está repetida no item.";

                continue;
            }

            $vistas[$opcaoId] = true;

            if ($tipo === 'sabor') {
                $saboresEnviados++;

                if ($publicada === null) {
                    $erros["{$caminhoOpcao}.opcao_id"][] = $this->motivoDoSaborInvalido($opcaoId, $produto, $grupos->has('sabores'));

                    continue;
                }

                $sabores[] = $daCategoria['publicados']->firstWhere('produto_id', (int) substr($opcaoId, 6));

                continue;
            }

            if ($tipo === 'pergunta_opcao') {
                if ($publicada === null) {
                    $erros["{$caminhoOpcao}.opcao_id"][] = "A opção {$opcaoId} não é de nenhuma pergunta deste produto.";

                    continue;
                }

                $escolhidasPorPergunta[$publicada['grupo']['id']][$opcaoId] = $preco;
                $this->alertarDivergencia($alertas, $indice, "{$publicada['opcao']['nome']} em {$produto->nomeExibicao()}", $preco, $publicada['opcao']['preco']);

                continue;
            }

            if ($tipo === 'adicional') {
                if ($publicada === null) {
                    $erros["{$caminhoOpcao}.opcao_id"][] = "O adicional {$opcaoId} não é vinculado a este produto.";

                    continue;
                }

                $adicionais[$posicao] = ['opcao' => $publicada['opcao'], 'preco' => $preco];
                $this->alertarDivergencia($alertas, $indice, "{$publicada['opcao']['nome']} em {$produto->nomeExibicao()}", $preco, $publicada['opcao']['preco']);

                continue;
            }

            $erros["{$caminhoOpcao}.opcao_id"][] = "Opção {$opcaoId} desconhecida: use os ids do catálogo (sabor:, pergunta_opcao: ou adicional:).";
        }

        $this->conferirQuantidadeDeSabores($grupos, $saboresEnviados, $produto, $caminho, $erros);
        $this->conferirPerguntas($grupos, $escolhidasPorPergunta, $caminho, $erros);
        $this->conferirAdicionaisDosSabores($adicionais, $sabores, $caminho, $erros);

        if (count($erros, COUNT_RECURSIVE) > $errosAntes) {
            return null;
        }

        $precoUnitario = round((float) ($item['preco_unitario'] ?? 0), 2);
        $precosDoCanal = [(float) $vinculo->preco, ...array_map(fn (CanalProduto $sabor): float => (float) $sabor->preco, $sabores)];
        $precoEsperado = $sabores === []
            ? round((float) $vinculo->preco, 2)
            : GruposOpcoesBuilder::precoDaPizza($produto->categoria->regraPrecoSaboresResolvida(), $precosDoCanal);

        $this->alertarDivergencia($alertas, $indice, $produto->nomeExibicao(), $precoUnitario, $precoEsperado);
        $this->alertarPausados($alertas, $indice, [$vinculo, ...$sabores]);

        return $this->linha($produto, [$vinculo, ...$sabores], $item, $precoUnitario, $grupos, $escolhidasPorPergunta, $adicionais);
    }

    /**
     * Vínculo ativo do produto no canal, se publicado; carrega (uma vez por
     * categoria) os vínculos da categoria e o montador de grupos do catálogo.
     *
     * @param  array<int, array{publicados: Collection<int, CanalProduto>, grupos: GruposOpcoesBuilder}>  $porCategoria
     */
    private function vinculo(CanalIntegracao $canal, int $produtoId, array &$porCategoria): ?CanalProduto
    {
        $categoriaId = Produto::query()->whereKey($produtoId)->value('produto_categoria_id');

        if ($categoriaId === null) {
            return null;
        }

        if (! isset($porCategoria[$categoriaId])) {
            $publicados = $this->catalogo->vinculosPublicados($canal, (int) $categoriaId);
            $porCategoria[$categoriaId] = [
                'publicados' => $publicados,
                'grupos' => new GruposOpcoesBuilder($publicados, (float) $canal->percentual_acrescimo_opcoes),
            ];
        }

        return $porCategoria[$categoriaId]['publicados']->firstWhere('produto_id', $produtoId);
    }

    private function motivoDoSaborInvalido(string $opcaoId, Produto $produto, bool $aceitaSabores): string
    {
        if (! $aceitaSabores) {
            return "{$produto->nomeExibicao()} não aceita combinar sabores.";
        }

        $sabor = Produto::find((int) substr($opcaoId, 6));

        if ($sabor !== null && $sabor->id === $produto->id) {
            return "O sabor {$opcaoId} é o próprio produto do item.";
        }

        if ($sabor !== null && (int) $sabor->produto_categoria_id !== (int) $produto->produto_categoria_id) {
            return "O sabor {$opcaoId} não é da categoria de {$produto->nomeExibicao()}.";
        }

        return "O sabor {$opcaoId} não existe ou não está habilitado neste canal.";
    }

    /**
     * @param  Collection<string, Grupo>  $grupos
     * @param  array<string, list<string>>  $erros
     */
    private function conferirQuantidadeDeSabores(Collection $grupos, int $saboresEnviados, Produto $produto, string $caminho, array &$erros): void
    {
        $permitidas = $grupos->get('sabores')['quantidades_permitidas'] ?? [];

        if ($saboresEnviados === 0 || $permitidas === [] || in_array($saboresEnviados, $permitidas, true)) {
            return;
        }

        $total = $saboresEnviados + 1;
        $erros["{$caminho}.opcoes"][] = "{$produto->categoria->categoria_nome} não tem pizza com {$total} sabores.";
    }

    /**
     * Mínimo e máximo de cada pergunta publicada para o produto.
     *
     * @param  Collection<string, Grupo>  $grupos
     * @param  array<string, array<string, float>>  $escolhidasPorPergunta
     * @param  array<string, list<string>>  $erros
     */
    private function conferirPerguntas(Collection $grupos, array $escolhidasPorPergunta, string $caminho, array &$erros): void
    {
        foreach ($grupos as $id => $grupo) {
            if (! str_starts_with($id, 'pergunta:')) {
                continue;
            }

            $escolhidas = count($escolhidasPorPergunta[$id] ?? []);

            if ($escolhidas < $grupo['minimo']) {
                $erros["{$caminho}.opcoes"][] = $grupo['minimo'] > 1
                    ? "Escolha pelo menos {$grupo['minimo']} opções em \"{$grupo['nome']}\"."
                    : "Responda \"{$grupo['nome']}\".";
            }

            if ($escolhidas > $grupo['maximo']) {
                $erros["{$caminho}.opcoes"][] = $grupo['maximo'] > 1
                    ? "Escolha no máximo {$grupo['maximo']} opções em \"{$grupo['nome']}\"."
                    : "Escolha só uma opção em \"{$grupo['nome']}\".";
            }
        }
    }

    /**
     * Na pizza de sabores, o adicional precisa estar vinculado a todos os
     * sabores (mesma regra do ERP); o catálogo só publica os do produto.
     *
     * @param  array<int, array{opcao: Opcao, preco: float}>  $adicionais
     * @param  list<CanalProduto>  $sabores
     * @param  array<string, list<string>>  $erros
     */
    private function conferirAdicionaisDosSabores(array $adicionais, array $sabores, string $caminho, array &$erros): void
    {
        foreach ($adicionais as $posicao => $adicional) {
            $adicionalId = (int) substr($adicional['opcao']['id'], 10);

            foreach ($sabores as $sabor) {
                if (! $sabor->produto->adicionais->contains('id', $adicionalId)) {
                    $erros["{$caminho}.opcoes.{$posicao}.opcao_id"][] = "O adicional {$adicional['opcao']['nome']} não vale para o sabor {$sabor->produto->produto_descricao}.";
                }
            }
        }
    }

    /**
     * Linha no formato do LancamentoItemPedidoService::precificar(), com os
     * preços do app e sem promoção.
     *
     * @param  non-empty-list<CanalProduto>  $vinculos  produto do item e sabores, na ordem
     * @param  array<string, mixed>  $item
     * @param  Collection<string, Grupo>  $grupos
     * @param  array<string, array<string, float>>  $escolhidasPorPergunta
     * @param  array<int, array{opcao: Opcao, preco: float}>  $adicionais
     */
    private function linha(Produto $produto, array $vinculos, array $item, float $precoUnitario, Collection $grupos, array $escolhidasPorPergunta, array $adicionais): LinhaPrecificada
    {
        $quantidade = (float) ($item['quantidade'] ?? 1);
        $respostas = $this->respostas($grupos, $escolhidasPorPergunta);
        $adicionaisDaLinha = array_values(array_map(fn (array $adicional): array => [
            'id' => (int) substr($adicional['opcao']['id'], 10),
            'nome' => $adicional['opcao']['nome'],
            'valor' => $adicional['preco'],
        ], $adicionais));

        $valorAdicionais = round(
            $this->lancamento->valorDosAdicionais($adicionaisDaLinha, $quantidade)
                + $this->lancamento->valorDasRespostas($respostas, $quantidade),
            2,
        );
        $calculo = ItensPedido::calcularLinha($quantidade, $precoUnitario, 0.0, $valorAdicionais);
        $observacao = trim((string) ($item['observacao'] ?? ''));

        return new LinhaPrecificada([
            'item_pedido_produto_id' => $produto->id,
            'item_pedido_promocao_id' => null,
            'item_pedido_promocao_adicional_regra_id' => null,
            'item_pedido_quantidade' => $quantidade,
            'item_pedido_valor_unitario' => $calculo['valor_unitario'],
            'item_pedido_valor' => $calculo['valor'],
            'item_pedido_desconto' => 0.0,
            'item_pedido_desconto_unitario' => 0.0,
            'item_pedido_sabores' => count($vinculos) > 1 ? $this->sabores($produto, $vinculos, $precoUnitario) : null,
            'item_pedido_cliente_id' => null,
            'item_pedido_respostas' => $respostas ?: null,
            'item_pedido_valor_adicionais' => $calculo['adicionais'],
            'item_pedido_observacao' => $observacao !== '' ? $observacao : null,
            'item_pedido_status' => 'INSERIDO',
        ], $adicionaisDaLinha, $produto);
    }

    /**
     * Snapshot das respostas como o ERP congela (só as perguntas respondidas,
     * na ordem do catálogo), com o preço enviado pelo app.
     *
     * @param  Collection<string, Grupo>  $grupos
     * @param  array<string, array<string, float>>  $escolhidasPorPergunta
     * @return list<array{pergunta_id: int, pergunta: string, opcoes: list<array{id: int, nome: string, valor: float}>}>
     */
    private function respostas(Collection $grupos, array $escolhidasPorPergunta): array
    {
        $respostas = [];

        foreach ($grupos as $id => $grupo) {
            $escolhidas = $escolhidasPorPergunta[$id] ?? [];

            if ($escolhidas === []) {
                continue;
            }

            $respostas[] = [
                'pergunta_id' => (int) substr($id, 9),
                'pergunta' => $grupo['nome'],
                'opcoes' => collect($grupo['opcoes'])
                    ->filter(fn (array $opcao): bool => array_key_exists($opcao['id'], $escolhidas))
                    ->map(fn (array $opcao): array => [
                        'id' => (int) substr($opcao['id'], 15),
                        'nome' => $opcao['nome'],
                        'valor' => $escolhidas[$opcao['id']],
                    ])
                    ->values()
                    ->all(),
            ];
        }

        return $respostas;
    }

    /**
     * JSON de sabores no formato do PrecificadorService::precificarCombo():
     * percentual e rótulo da opção de quantidade da categoria, preço do canal
     * de cada sabor em `valor_unitario` e o unitário enviado rateado pelo
     * percentual em `valor_fatia` (D18), somando exatamente o unitário.
     *
     * @param  non-empty-list<CanalProduto>  $vinculos
     * @return list<array{produto_id: int, nome: string, percentual: float, rotulo: string, valor_unitario: float, valor_fatia: float, desconto_fatia: float, promocao_adicional_regra_id: null}>
     */
    private function sabores(Produto $produto, array $vinculos, float $precoUnitario): array
    {
        $quantidade = count($vinculos);
        $opcao = $produto->categoria->opcaoQuantidadeSabores($quantidade);
        $percentuais = $opcao?->percentuais() ?? QuantidadeSabor::percentuaisIguais($quantidade);
        $rotulos = $opcao?->rotulos() ?? QuantidadeSabor::rotulosPadrao($percentuais, 'extenso');
        $fatias = RateioCentavos::ratearProporcional(
            (int) round($precoUnitario * 100),
            array_map(fn (float $percentual): int => (int) round($percentual * 100), $percentuais),
        );

        return array_map(fn (CanalProduto $vinculo, int $indice): array => [
            'produto_id' => (int) $vinculo->produto_id,
            'nome' => (string) $vinculo->produto->produto_descricao,
            'percentual' => (float) $percentuais[$indice],
            'rotulo' => $rotulos[$indice],
            'valor_unitario' => round((float) $vinculo->preco, 2),
            'valor_fatia' => (float) ($fatias[$indice] / 100),
            'desconto_fatia' => 0.0,
            'promocao_adicional_regra_id' => null,
        ], $vinculos, array_keys($vinculos));
    }

    /**
     * Totais do pedido (D19): Σ itens = subtotal, subtotal − desconto + taxa
     * de entrega = total e pagamento = total, com tolerância de R$ 0,01. A
     * soma dos itens segue o contrato: quantidade × (unitário + opções que não
     * são sabor).
     *
     * @param  array{itens?: list<array<string, mixed>>, valores?: array<string, mixed>, pagamento?: array<string, mixed>}  $dados
     * @param  array<string, list<string>>  $erros
     */
    private function conferirValores(array $dados, array &$erros): void
    {
        $somaItens = collect($dados['itens'] ?? [])->sum(function (mixed $item): float {
            $item = (array) $item;
            $opcoes = collect((array) ($item['opcoes'] ?? []))
                ->reject(fn (mixed $opcao): bool => str_starts_with((string) (((array) $opcao)['opcao_id'] ?? ''), 'sabor:'))
                ->sum(fn (mixed $opcao): float => (float) (((array) $opcao)['preco'] ?? 0));

            return round((float) ($item['quantidade'] ?? 1) * ((float) ($item['preco_unitario'] ?? 0) + $opcoes), 2);
        });

        $valores = $dados['valores'] ?? [];
        $subtotal = (float) ($valores['subtotal'] ?? 0);
        $total = (float) ($valores['total'] ?? 0);
        $pago = (float) ($dados['pagamento']['valor'] ?? 0);
        $totalCalculado = $subtotal - (float) ($valores['desconto'] ?? 0) + (float) ($valores['taxa_entrega'] ?? 0);

        if (! $this->confere($somaItens, $subtotal)) {
            $erros['valores.subtotal'][] = 'A soma dos itens ('.self::moeda($somaItens).') não confere com o subtotal ('.self::moeda($subtotal).').';
        }

        if (! $this->confere($totalCalculado, $total)) {
            $erros['valores.total'][] = 'Subtotal − desconto + taxa de entrega ('.self::moeda($totalCalculado).') não confere com o total ('.self::moeda($total).').';
        }

        if (! $this->confere($pago, $total)) {
            $erros['pagamento.valor'][] = 'O valor pago ('.self::moeda($pago).') não confere com o total ('.self::moeda($total).').';
        }
    }

    /** @param  list<Alerta>  $alertas */
    private function alertarDivergencia(array &$alertas, int $indice, string $descricao, float $enviado, float $doCanal): void
    {
        if ($this->confere($enviado, $doCanal)) {
            return;
        }

        $alertas[] = [
            'tipo' => 'divergencia_preco',
            'mensagem' => "{$descricao}: preço enviado ".self::moeda($enviado).', preço do canal '.self::moeda($doCanal).'.',
            'item' => $indice,
        ];
    }

    /**
     * @param  list<Alerta>  $alertas
     * @param  list<CanalProduto>  $vinculos
     */
    private function alertarPausados(array &$alertas, int $indice, array $vinculos): void
    {
        foreach ($vinculos as $vinculo) {
            if ($vinculo->produto->visivelNoCardapio()) {
                continue;
            }

            $alertas[] = [
                'tipo' => 'produto_pausado',
                'mensagem' => "{$vinculo->produto->nomeExibicao()} está pausado no cardápio.",
                'item' => $indice,
            ];
        }
    }

    private function confere(float $valor, float $esperado): bool
    {
        return abs((int) round($valor * 100) - (int) round($esperado * 100)) <= self::TOLERANCIA_CENTAVOS;
    }

    private static function moeda(float $valor): string
    {
        return 'R$ '.number_format($valor, 2, ',', '.');
    }
}

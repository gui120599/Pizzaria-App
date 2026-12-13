<?php

namespace App\Livewire;

use App\Enums\CanalLancamentoEnum;
use App\Enums\ProdutoTipoEnum;
use App\Exceptions\ComboSaboresInvalidoException;
use App\Exceptions\EstoqueInsuficienteException;
use App\Exceptions\ItemIndisponivelException;
use App\Exceptions\PerguntaNaoRespondidaException;
use App\Exceptions\PromocaoIndisponivelException;
use App\Livewire\Concerns\ConvidaPromocaoCombo;
use App\Models\Adicional;
use App\Models\Categoria;
use App\Models\ItensPedido;
use App\Models\Pedido;
use App\Models\Produto;
use App\Models\PromocaoAdicional;
use App\Models\PromocaoAdicionalOferta;
use App\Models\PromocaoAdicionalRegra;
use App\Services\ItemSolicitado;
use App\Services\LancamentoItemPedidoService;
use App\Services\LinhaPrecificada;
use App\Services\PrecificadorService;
use App\Services\PromocaoAdicionalService;
use App\Services\PromocoesVigentesAtendimentoService;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

class PedidoProdutoSelector extends Component
{
    use ConvidaPromocaoCombo;

    public ?int $pedidoId = null;

    public array $itensIniciais = [];

    public array $itens = [];

    public string $busca = '';

    public ?int $categoriaId = null;

    /** Atender Pedido: mostra a aba "Promoções" no catálogo (o garçom não usa). */
    public bool $abaPromocoes = false;

    /** Aba "Promoções" aberta no lugar da grade de produtos. */
    public bool $verPromocoes = false;

    // Modal produto simples
    public bool $modalAberta = false;

    public ?int $produtoSelecionadoId = null;

    public ?array $produtoSelecionado = null;

    public float $quantidade = 1;

    public string $observacao = '';

    public array $adicionaisDisponiveis = [];

    public array $adicionaisSelecionados = [];

    // Modal de edição de item existente
    public bool $editModalAberta = false;

    public ?string $editItemId = null;

    public string $editObservacao = '';

    public array $editAdicionaisDisponiveis = [];

    public array $editAdicionaisSelecionados = [];

    public string $saveButtonLabel = 'Salvar Pedido';

    /**
     * Contexto Filament (AtenderPedido): a página é quem mostra o carrinho —
     * numa section própria acima do Cliente, espelhando o AttendOrder do
     * razelfood — então aqui dentro o FAB (Salvar/Itens) e o drawer somem
     * por completo (ver #[On] pedido-incrementar-item/decrementar-item/
     * remover-item/abrir-edicao-item, que repassam os cliques daquela
     * section pra cá). As telas Blade legadas (pedido/create, pedido/edit,
     * sessao_mesa/*, confirmacoes-pedidos) continuam com o drawer, porque
     * dependem do FAB pra submeter o <form id="pedido-form"> delas.
     */
    public bool $carrinhoTopo = false;

    // Clientes da sessão de mesa (apenas quando vindo da view pedido_mesa)
    public array $sessaoMesaClientes = [];

    public ?int $clienteSelecionadoId = null;

    /**
     * Pessoa da mesa para quem o garçom está lançando ("Lançando para…" no
     * Painel do Garçom): cada item novo nasce para ela, e a seleção volta a
     * ela depois de cada item. Null = mesa geral.
     */
    public ?int $clientePadraoId = null;

    /**
     * Painel do Garçom no desktop (≥ lg): produtos em grade e, em vez do
     * botão flutuante/gaveta, o carrinho fica num painel lateral da página
     * (alimentado por itens-pedido-atualizados). Abaixo de lg, igual ao celular.
     */
    public bool $layoutDesktop = false;

    public ?int $editClienteId = null;

    // Modal sabores (meia a meia / terços)
    public bool $saboresModalAberta = false;

    /** Observação da pizza escolhida no modal de sabores (ex.: "sem cebola"). */
    public string $saboresObservacao = '';

    public string $saboresCategoriaNome = '';

    public int $saboresModo = 1;

    /**
     * Opções de quantidade (≥ 2 sabores) da categoria, já limitadas pelo teto
     * da promoção vigente — o "Inteiro" (1) é sempre exibido à parte.
     *
     * @var array<int, array{quantidade: int, descricao: string}>
     */
    public array $saboresOpcoes = [];

    /** Regra de preço (MEDIA|MAIOR) e formato (redonda|quadrada) da categoria aberta: só a prévia e o desenho do navegador usam. */
    public string $saboresRegraPreco = 'MEDIA';

    public string $saboresFormato = 'redonda';

    public array $saboresProdutos = [];

    public array $saboresSelecionados = [];

    // Erro de promoção relâmpago (saldo esgotado/expirou entre a seleção e a
    // confirmação, ou limite por pedido excedido). Exibido como banner.
    public ?string $erroPromocao = null;

    // Opções de oferta de promoção adicional ("leve outro produto por +R$X")
    // disponíveis para o produto selecionado no momento — modal simples
    // (confirmarItem) ou pizza inteira escolhida no modal de sabores
    // (confirmarSabores). Lista vazia quando não há regra vigente para o
    // produto. Nunca some sozinha ao pedido: só entra se
    // $ofertaEscolhidaId apontar pra uma das opções ao confirmar.
    public array $ofertasDisponiveis = [];

    public ?int $ofertaEscolhidaId = null;

    /**
     * Promoção com categoria exigida (ex.: Pizza Grande + refri 2L = brotinho):
     * depois de lançar a pizza, sugere os gatilhos ('sugestao') ou oferece para
     * um gatilho já lançado antes dela ('oferta'). Null = modal fechado.
     *
     * @var array{tipo: string, promocao: string, descricao: ?string, gatilhos?: list<array{id: int, nome: string, foto: ?string, preco: float}>, gatilho_item_id?: int, gatilho_nome?: string, ofertas?: list<array<string, mixed>>}|null
     */
    public ?array $promoModal = null;

    /** Itens-gatilho cuja oferta foi recusada no modal: não pergunta de novo. */
    public array $ofertasRecusadasItens = [];

    /**
     * "Leve também" do último produto lançado (Produto::leveTambem). Fica
     * guardado e só aparece quando os modais de promoção/combo e do produto
     * fecham. Null = nada a sugerir.
     *
     * @var array{origem: string, produtos: list<array{id: int, nome: string, categoria: ?string, foto: ?string, preco: float}>}|null
     */
    public ?array $leveTambemModal = null;

    /** Aviso informativo de promoção (ex.: "adicione 1 Pizza Grande para ganhar"). */
    public ?string $avisoPromocao = null;

    /** Produto do último item lançado nesta requisição (para os ganchos de promoção). */
    protected ?int $ultimoLancadoProdutoId = null;

    /** O último item lançado já levou oferta (não precisa sugerir/avisar). */
    protected bool $ultimoLancadoComOferta = false;

    // Estoque insuficiente: erro bloqueia a criação do item (modo BLOQUEAR),
    // aviso apenas informa e deixa o item ser criado (modo AVISAR).
    public ?string $erroEstoque = null;

    public ?string $avisoEstoque = null;

    /**
     * Perguntas do item aberto no modal (simples ou de sabores), no formato de
     * Pergunta::paraTela(), e as opções marcadas por pergunta. O servidor
     * revalida tudo ao lançar (LancamentoItemPedidoService).
     *
     * @var list<array{id: int, texto: string, minimo: int, maximo: int, opcoes: list<array{id: int, nome: string, valor: float}>}>
     */
    public array $perguntasDisponiveis = [];

    /** @var array<int, list<int>> pergunta_id => opções marcadas */
    public array $respostas = [];

    public ?int $saboresCategoriaId = null;

    /**
     * Pedido de mesa (garçom na mesa ou edição no admin): relâmpago restrita
     * a delivery/retirada não vale. Liga o contexto do precificador neste
     * request (cardápio da tela e lançamento) e desliga ao terminar.
     */
    public function booted(): void
    {
        app(PrecificadorService::class)->definirContextoMesa($this->ehPedidoDeMesa());
    }

    public function dehydrate(): void
    {
        app(PrecificadorService::class)->definirContextoMesa(false);
    }

    protected function ehPedidoDeMesa(): bool
    {
        return $this->pedidoId !== null
            && Pedido::whereKey($this->pedidoId)->whereNotNull('pedido_sessao_mesa_id')->exists();
    }

    /**
     * Pedido de app de delivery parceiro não muda por este seletor (D21):
     * itens e preço vêm do app. Recusa no servidor com aviso, além dos botões
     * desabilitados do Atender Pedido (somente leitura).
     */
    protected function recusaPedidoDeApp(): bool
    {
        $pedido = $this->pedidoId !== null ? Pedido::find($this->pedidoId) : null;

        if (! $pedido?->ehDeAppParceiro()) {
            return false;
        }

        $this->erroPromocao = $pedido->avisoEdicaoAppParceiro();

        return true;
    }

    public function mount(?int $pedidoId = null, array $itensIniciais = [], ?int $clientePadraoId = null, bool $layoutDesktop = false): void
    {
        $this->pedidoId = $pedidoId;
        $this->clientePadraoId = $clientePadraoId;
        $this->clienteSelecionadoId = $clientePadraoId;
        $this->layoutDesktop = $layoutDesktop;

        if ($pedidoId) {
            $this->carregarItensDB();
        } else {
            $this->itens = $itensIniciais;
        }

        // Estado inicial da Promoção Combo: abrir a tela não comemora nem convida.
        $this->sincronizarPromocaoCombo(convidar: false);

        // No desktop o carrinho é um painel da página (Painel do Garçom):
        // ela precisa dos itens já gravados no rascunho desde o início.
        if ($layoutDesktop) {
            $this->notificarPai();
        }
    }

    public function carregarItensDB(): void
    {
        $this->itens = ItensPedido::where('item_pedido_pedido_id', $this->pedidoId)
            ->where('item_pedido_status', 'INSERIDO')
            ->with(['produto.categoria', 'adicionaisItemPedido.adicional'])
            ->get()
            ->map(fn (ItensPedido $item) => $this->itemParaLista($item))
            ->toArray();
    }

    /**
     * Linha da lista do carrinho a partir de um item gravado ou da prévia (sem
     * id, quando ainda não há pedido gravado).
     *
     * @param  ?list<array{id: int, nome: string, valor: float}>  $adicionais  Na prévia, que não tem adicionais gravados
     * @return array<string, mixed>
     */
    protected function itemParaLista(ItensPedido $item, ?array $adicionais = null): array
    {
        $quantidade = (float) $item->item_pedido_quantidade;

        return [
            'id' => $item->id ?? uniqid('tmp_'),
            'produto_id' => $item->item_pedido_produto_id,
            'produto_nome' => $item->ehMultiSabor()
                ? $item->descricaoSabores()
                : ($item->produto?->produto_descricao ?? '—'),
            'categoria_nome' => $item->produto?->categoria?->categoria_nome ?? '',
            'multi_sabor' => $item->ehMultiSabor(),
            'sabores' => $item->item_pedido_sabores,
            'sabores_linhas' => $item->linhasSabores(),
            'respostas' => $item->item_pedido_respostas,
            'respostas_linhas' => $item->linhasRespostas(),
            'produto_foto' => $item->produto?->getMiniaturaUrl(56),
            'cliente_id' => $item->item_pedido_cliente_id,
            'cliente_nome' => $this->nomeDoCliente($item->item_pedido_cliente_id),
            'quantidade' => $quantidade,
            'valor_unitario' => (float) $item->item_pedido_valor_unitario,
            'desconto_unit' => $item->item_pedido_desconto_unitario !== null
                ? (float) $item->item_pedido_desconto_unitario
                : ($quantidade > 0 ? round((float) $item->item_pedido_desconto / $quantidade, 4) : 0),
            'valor' => (float) $item->item_pedido_valor,
            'desconto' => $item->descontoTotal(),
            // Parte da Promoção Combo (já dentro de 'valor' e de 'desconto').
            'desconto_combo' => (float) $item->item_pedido_desconto_combo,
            'adicionais_valor' => (float) $item->item_pedido_valor_adicionais,
            'observacao' => $item->item_pedido_observacao ?? '',
            'promocao_id' => $item->item_pedido_promocao_id,
            'promocao_adicional_regra_id' => $item->item_pedido_promocao_adicional_regra_id,
            'item_origem_id' => $item->item_pedido_origem_id,
            'cortesia' => (bool) $item->item_pedido_cortesia,
            'adicionais' => $adicionais ?? $item->adicionaisItemPedido->map(fn ($aip) => [
                'id' => $aip->aip_adicional_id,
                'nome' => $aip->adicional?->adicional_nome ?? '—',
                'valor' => (float) $aip->aip_valor_unitario,
            ])->toArray(),
        ];
    }

    protected function nomeDoCliente(?int $clienteId): ?string
    {
        return $clienteId
            ? (collect($this->sessaoMesaClientes)->firstWhere('id', $clienteId)['nome'] ?? null)
            : null;
    }

    #[Computed]
    public function categorias()
    {
        $tiposVenda = [ProdutoTipoEnum::PRODUZIDO->value, ProdutoTipoEnum::REVENDA->value];

        return Categoria::with(['produtos' => fn ($q) => $q->whereIn('produto_tipo', $tiposVenda)->where('produto_cardapio_garcom', true)->whereNotNull('produto_foto')])
            ->where('categoria_cardapio_garcom', true)
            ->whereHas('produtos', fn ($q) => $q->whereIn('produto_tipo', $tiposVenda)->where('produto_cardapio_garcom', true))
            ->orderBy('categoria_ordem')
            ->orderBy('categoria_nome')
            ->get();
    }

    /**
     * Promoções vigentes agora, em cartões para a aba "Promoções".
     *
     * @return list<array<string, mixed>>
     */
    #[Computed]
    public function promocoesVigentes(): array
    {
        if (! $this->abaPromocoes) {
            return [];
        }

        return app(PromocoesVigentesAtendimentoService::class)->listar($this->ehPedidoDeMesa());
    }

    public function abrirPromocoes(): void
    {
        $this->verPromocoes = $this->abaPromocoes;
        $this->busca = '';
        $this->categoriaId = null;
    }

    public function updatedCategoriaId(): void
    {
        $this->verPromocoes = false;
    }

    public function updatedBusca(): void
    {
        $this->verPromocoes = false;
    }

    #[Computed]
    public function produtos()
    {
        $tiposVenda = [ProdutoTipoEnum::PRODUZIDO->value, ProdutoTipoEnum::REVENDA->value];

        return Produto::with('categoria')
            ->whereIn('produto_tipo', $tiposVenda)
            ->where('produto_cardapio_garcom', true)
            ->when($this->busca, fn ($q) => $q->where('produto_descricao', 'like', "%{$this->busca}%"))
            ->when($this->categoriaId, fn ($q) => $q->where('produto_categoria_id', $this->categoriaId))
            ->orderBy('produto_ordem')
            ->orderBy('produto_descricao')
            ->limit(60)
            ->get();
    }

    public function selecionarProduto(int $produtoId): void
    {
        $produto = Produto::with(['adicionais', 'categoria'])->find($produtoId);
        if (! $produto) {
            return;
        }

        $this->erroPromocao = null;
        $this->ofertasDisponiveis = [];
        $this->ofertaEscolhidaId = null;

        // Categoria com seleção de sabores
        if ($produto->categoria?->categoria_permite_sabores) {
            $this->abrirSaboresModal($produtoId, $produto);

            return;
        }

        // Mesma resolução de preço do cardápio, incluindo promoção relâmpago e
        // promoção adicional (preço de gatilho) vigentes com saldo — o balcão
        // debita os contadores ao confirmar (ver confirmarItem()), igual ao
        // checkout público. Na prévia do Atender Pedido (sem pedido gravado) o
        // save consome a relâmpago e revalida o preço do gatilho.
        $preco = app(PrecificadorService::class)->resolver($produto);

        $this->produtoSelecionadoId = $produtoId;
        $this->produtoSelecionado = [
            'id' => $produto->id,
            'nome' => $produto->produto_descricao,
            'categoria_nome' => $produto->categoria?->categoria_nome ?? '',
            'foto' => $produto->getMiniaturaUrl(56),
            'preco_venda' => (float) $produto->produto_preco_venda,
            'preco_base' => $preco->valorUnitario,
            'desconto_unit' => $preco->descontoUnitario,
            'promocao_id' => $preco->promocaoId,
            'promocao_adicional_regra_id' => $preco->promocaoAdicionalRegraId,
            'controla_estoque' => (bool) $produto->produto_controla_estoque,
            'saldo_estoque' => (float) $produto->produto_saldo_estoque,
            'unidade_estoque' => $produto->produto_unidade_estoque,
        ];

        $this->ofertasDisponiveis = $this->montarOfertasDisponiveis($produtoId);

        $this->quantidade = 1;
        $this->observacao = '';
        $this->adicionaisSelecionados = [];
        $this->adicionaisDisponiveis = $produto->adicionais
            ->map(fn (Adicional $adicional) => [
                'id' => $adicional->id,
                'nome' => $adicional->adicional_nome,
                'valor' => (float) $adicional->adicional_valor,
            ])
            ->values()
            ->toArray();
        $this->perguntasDisponiveis = $produto->perguntasAplicaveis()->map->paraTela()->values()->all();
        $this->respostas = [];

        $this->modalAberta = true;
    }

    /**
     * Monta a lista de opções de oferta de promoção adicional para um
     * produto-gatilho, se houver regra vigente com saldo — o cliente/atendente
     * escolhe 1 dentre elas. Lista vazia quando não há regra vigente. Nunca
     * adiciona nada ao pedido sozinha — só popula o que o modal precisa para
     * perguntar.
     *
     * @param  list<int>  $saboresIds  pizza de sabores completa (vazio = produto/pizza inteira)
     * @return array<int, array{regra_id: int, oferta_id: int, produto_id: int, nome: string, categoria_nome: string, foto: ?string, valor_adicional: float}>
     */
    protected function montarOfertasDisponiveis(int $produtoGatilhoId, array $saboresIds = []): array
    {
        $regra = count($saboresIds) > 1
            ? app(PrecificadorService::class)->regraOfertaDoCombo($saboresIds)
            : app(PrecificadorService::class)->regraAdicionalDoProduto($produtoGatilhoId);

        // Requisitos da campanha (opção de entrega, categoria exigida no pedido):
        // sem eles a oferta nem aparece.
        if (! $regra || ! $this->podeOfertar($regra->promocao)) {
            return [];
        }

        if (! $this->pedidoId && $regra->par_qtd_maxima_por_pedido !== null
            && $this->previaAceites((int) $regra->par_promocao_id, $regra->id) >= $regra->par_qtd_maxima_por_pedido) {
            return [];
        }

        return $regra->ofertasDisponiveis()
            ->map(fn (PromocaoAdicionalOferta $oferta) => [
                'regra_id' => $regra->id,
                'oferta_id' => $oferta->id,
                'produto_id' => $oferta->pao_produto_oferta_id,
                'nome' => $oferta->produtoOferta?->produto_descricao ?? '—',
                'categoria_nome' => $oferta->produtoOferta?->categoria?->categoria_nome ?? '',
                'foto' => $oferta->produtoOferta?->getMiniaturaUrl(56),
                'valor_adicional' => (float) $oferta->pao_valor_adicional,
            ])
            ->values()
            ->all();
    }

    /**
     * Marca/desmarca qual das opções de oferta disponíveis foi escolhida
     * (clicar de novo na mesma desmarca — nenhuma oferta selecionada).
     */
    public function selecionarOferta(int $ofertaId): void
    {
        $this->ofertaEscolhidaId = $this->ofertaEscolhidaId === $ofertaId ? null : $ofertaId;
    }

    /**
     * Produto da oferta escolhida entre as opções exibidas. O servidor
     * revalida no lançamento se ela ainda vale (LancamentoItemPedidoService).
     */
    protected function ofertaProdutoEscolhido(): ?int
    {
        if (! $this->ofertaEscolhidaId) {
            return null;
        }

        $oferta = collect($this->ofertasDisponiveis)->firstWhere('oferta_id', $this->ofertaEscolhidaId);

        return $oferta ? (int) $oferta['produto_id'] : null;
    }

    /**
     * Lança a linha já precificada. Com pedido gravado, valida estoque e
     * limites de promoção e grava; a oferta vai numa transação à parte — se
     * ela falhar, o item continua no pedido e só a oferta some, com aviso.
     * Sem pedido gravado, só monta a prévia na lista.
     *
     * @return bool false quando o item não entrou (o modal fica aberto com o erro)
     */
    protected function lancar(LinhaPrecificada $linha): bool
    {
        if (! $this->pedidoId) {
            // Prévia: já vem com o preço da relâmpago e do gatilho da promoção
            // adicional (o Atender Pedido consome e revalida no save). A oferta escolhida vira
            // uma linha de prévia ligada ao item; o save grava e revalida tudo.
            $item = $this->itemParaLista($linha->previa(), $linha->adicionais);
            $this->itens[] = $item;
            $oferta = $this->ofertaEscolhidaNaPrevia();

            if ($oferta) {
                $this->adicionarOfertaNaPrevia($item, $oferta);
            }

            $this->ultimoLancadoProdutoId = (int) $item['produto_id'];
            $this->ultimoLancadoComOferta = $oferta !== null;

            return true;
        }

        if ($this->recusaPedidoDeApp()) {
            return false;
        }

        $lancamento = app(LancamentoItemPedidoService::class);

        try {
            $avisos = $lancamento->validarEstoque([$linha]);
            $lancamento->validarLimitesPromocao([$linha], $this->pedidoId);
        } catch (EstoqueInsuficienteException $e) {
            $this->erroEstoque = $e->getMessage();

            return false;
        } catch (PromocaoIndisponivelException $e) {
            $this->erroPromocao = $e->getMessage();

            return false;
        }

        if ($avisos !== []) {
            $this->avisoEstoque = implode(' | ', $avisos);
        }

        if ($this->ofertaEscolhidaId && ! $linha->oferta) {
            $this->erroPromocao = 'A oferta escolhida não está mais disponível.';
        }

        // Oferta acima do limite por pedido fica de fora (com aviso), mas o
        // item principal ainda entra.
        if ($linha->oferta) {
            try {
                $lancamento->validarLimitesOferta([$linha], $this->pedidoId);
            } catch (PromocaoIndisponivelException $e) {
                $this->erroPromocao = $e->getMessage();
                $linha = $linha->semOferta();
            }
        }

        try {
            $novos = [$lancamento->gravar($this->pedidoId, $linha)];
        } catch (PromocaoIndisponivelException $e) {
            $this->erroPromocao = $e->getMessage();

            return false;
        }

        try {
            if ($oferta = $lancamento->gravarOferta($this->pedidoId, $novos[0], $linha)) {
                $novos[] = $oferta;
            }
        } catch (PromocaoIndisponivelException $e) {
            $this->erroPromocao = $e->getMessage();
        }

        foreach ($novos as $novo) {
            $this->itens[] = $this->itemParaLista($novo->load(['produto.categoria', 'adicionaisItemPedido.adicional']));
        }

        $this->ultimoLancadoProdutoId = (int) $novos[0]->item_pedido_produto_id;
        $this->ultimoLancadoComOferta = count($novos) > 1;

        return true;
    }

    // ── Promoção com categoria exigida (sugestão / oferta pendente) ──────────
    //
    // Funciona nos dois modos do seletor: pedido gravado (balcão em edição,
    // garçom) conta pelo banco; pedido novo do Atender Pedido (prévia, sem
    // pedidoId) conta pelos itens da lista, e a oferta vira uma linha de
    // prévia ligada ao gatilho (origem_tmp) que o Atender Pedido grava no save.

    /**
     * true quando a campanha aceitaria mais 1 oferta agora. Na prévia, a opção
     * de entrega ainda não foi escolhida (o save do Atender Pedido revalida).
     */
    protected function podeOfertar(PromocaoAdicional $promocao): bool
    {
        if ($this->pedidoId) {
            return app(PromocaoAdicionalService::class)->aceitaMaisUmaOferta($promocao, $this->pedidoId);
        }

        if (! $promocao->entregaPermitida(null)) {
            return false;
        }

        if (! $promocao->promoad_categoria_exigida_id) {
            return true;
        }

        return $this->previaAceites($promocao->id) + 1 <= floor($this->previaUnidadesDaCategoria((int) $promocao->promoad_categoria_exigida_id) + 0.001);
    }

    protected function previaUnidadesDaCategoria(int $categoriaId): float
    {
        $itens = collect($this->itens)->filter(fn (array $i) => empty($i['oferta_id']));
        $categorias = Produto::whereIn('id', $itens->pluck('produto_id')->filter()->unique())->pluck('produto_categoria_id', 'id');

        return (float) $itens
            ->filter(fn (array $i) => (int) ($categorias[$i['produto_id']] ?? 0) === $categoriaId)
            ->sum('quantidade');
    }

    protected function previaAceites(int $promocaoId, ?int $regraId = null): int
    {
        return collect($this->itens)
            ->filter(fn (array $i) => ! empty($i['oferta_id']) && (int) ($i['promocao_adicional_id'] ?? 0) === $promocaoId)
            ->when($regraId, fn ($c) => $c->filter(fn (array $i) => (int) ($i['promocao_adicional_regra_id'] ?? 0) === $regraId))
            ->count();
    }

    /**
     * Itens-gatilho (dos produtos informados) ainda sem oferta, no banco ou na prévia.
     *
     * @param  list<int>  $gatilhoIds
     * @return Collection<int, array{id: string, produto_id: int, nome: string}>
     */
    protected function gatilhosSemOferta(array $gatilhoIds): Collection
    {
        if (! $this->pedidoId) {
            $comOferta = collect($this->itens)->pluck('origem_tmp')->filter()->map(fn ($id) => (string) $id)->all();

            return collect($this->itens)
                ->filter(fn (array $i) => empty($i['oferta_id'])
                    && in_array((int) $i['produto_id'], $gatilhoIds, true)
                    && ! in_array((string) $i['id'], $comOferta, true))
                ->map(fn (array $i) => ['id' => (string) $i['id'], 'produto_id' => (int) $i['produto_id'], 'nome' => $i['produto_nome']])
                ->values();
        }

        $comOferta = ItensPedido::where('item_pedido_pedido_id', $this->pedidoId)
            ->where('item_pedido_status', 'INSERIDO')
            ->whereNotNull('item_pedido_promocao_adicional_oferta_id')
            ->pluck('item_pedido_origem_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return ItensPedido::where('item_pedido_pedido_id', $this->pedidoId)
            ->where('item_pedido_status', 'INSERIDO')
            ->whereIn('item_pedido_produto_id', $gatilhoIds)
            ->whereNull('item_pedido_promocao_adicional_oferta_id')
            ->with('produto')
            ->get()
            ->reject(fn (ItensPedido $g) => in_array($g->id, $comOferta, true))
            ->map(fn (ItensPedido $g) => ['id' => (string) $g->id, 'produto_id' => (int) $g->item_pedido_produto_id, 'nome' => $g->produto?->produto_descricao ?? ''])
            ->values();
    }

    /**
     * Depois de lançar um item: se ele é da categoria exigida de uma campanha
     * vigente e ainda cabe uma oferta, oferece para um gatilho já lançado sem
     * oferta (e não recusado) ou, sem gatilho pendente, sugere os gatilhos.
     * Se ele é um gatilho lançado sem a categoria exigida, avisa o que falta.
     */
    protected function verificarPromocoesExigencia(): void
    {
        $produtoId = $this->ultimoLancadoProdutoId;
        $this->ultimoLancadoProdutoId = null;

        if (! $produtoId || $this->ultimoLancadoComOferta) {
            return;
        }

        $categoriaId = (int) Produto::whereKey($produtoId)->value('produto_categoria_id');
        $campanhas = app(PrecificadorService::class)->regrasAdicionaisVigentes()
            ->filter(fn (PromocaoAdicionalRegra $regra) => $regra->promocao->promoad_categoria_exigida_id)
            ->groupBy('par_promocao_id');

        foreach ($campanhas as $regras) {
            /** @var PromocaoAdicional $promocao */
            $promocao = $regras->first()->promocao;
            $gatilhoIds = $regras->pluck('par_produto_gatilho_id')->map(fn ($id) => (int) $id)->all();

            if ((int) $promocao->promoad_categoria_exigida_id === $categoriaId) {
                if (! $this->podeOfertar($promocao)) {
                    continue;
                }

                $semOferta = $this->gatilhosSemOferta($gatilhoIds);
                $pendente = $semOferta->first(fn (array $g) => ! in_array($g['id'], $this->ofertasRecusadasItens, true));

                if ($pendente) {
                    $ofertas = $this->montarOfertasDisponiveis($pendente['produto_id']);

                    if ($ofertas !== []) {
                        $this->promoModal = [
                            'tipo' => 'oferta',
                            'promocao' => $promocao->promoad_nome,
                            'descricao' => $promocao->promoad_descricao,
                            'gatilho_item_id' => $pendente['id'],
                            'gatilho_nome' => $pendente['nome'],
                            'ofertas' => $ofertas,
                        ];

                        return;
                    }
                }

                // Gatilho recusado continua no pedido: não insiste com sugestão.
                if ($semOferta->isEmpty()) {
                    $this->promoModal = [
                        'tipo' => 'sugestao',
                        'promocao' => $promocao->promoad_nome,
                        'descricao' => $promocao->promoad_descricao,
                        'gatilhos' => Produto::whereIn('id', $gatilhoIds)
                            ->orderBy('produto_descricao')
                            ->get()
                            ->map(fn (Produto $p) => [
                                'id' => $p->id,
                                'nome' => $p->produto_descricao,
                                'foto' => $p->getMiniaturaUrl(56),
                                'preco' => app(PrecificadorService::class)->resolver($p)->precoFinal(),
                            ])
                            ->values()
                            ->all(),
                    ];

                    return;
                }

                continue;
            }

            // Gatilho lançado sem a categoria exigida: avisa o que falta.
            if (in_array($produtoId, $gatilhoIds, true)) {
                $pedido = $this->pedidoId ? Pedido::find($this->pedidoId) : null;

                if ($promocao->entregaPermitida($pedido?->pedido_opcaoentrega_id, $pedido?->pedido_sessao_mesa_id !== null)
                    && ! $this->podeOfertar($promocao)) {
                    $categoria = $promocao->categoriaExigida?->categoria_nome ?? 'item da promoção';
                    $this->avisoPromocao = "Adicione 1 {$categoria} para ganhar a promoção \"{$promocao->promoad_nome}\".";
                }
            }
        }
    }

    /** Escolheu um gatilho na sugestão: segue o fluxo normal do produto (que já mostra a oferta). */
    public function escolherGatilhoSugerido(int $produtoId): void
    {
        $gatilhos = collect($this->promoModal['gatilhos'] ?? [])->pluck('id')->map(fn ($id) => (int) $id);
        $this->promoModal = null;

        if ($gatilhos->contains($produtoId)) {
            $this->selecionarProduto($produtoId);
        }
    }

    /** Aceitou a oferta para um gatilho que já estava no pedido (ou na prévia). */
    public function aceitarOfertaPendente(int $ofertaId): void
    {
        $modal = $this->promoModal;
        $this->promoModal = null;

        if (($modal['tipo'] ?? null) !== 'oferta') {
            return;
        }

        $gatilhoId = (string) ($modal['gatilho_item_id'] ?? '');

        if (! $this->pedidoId) {
            $gatilho = collect($this->itens)->first(fn (array $i) => (string) $i['id'] === $gatilhoId && empty($i['oferta_id']));
            $regra = $gatilho ? app(PrecificadorService::class)->regraAdicionalDoProduto((int) $gatilho['produto_id']) : null;
            $oferta = $regra?->ofertasDisponiveis()->first(fn (PromocaoAdicionalOferta $o) => $o->id === $ofertaId);

            if (! $gatilho || ! $oferta || ! $this->podeOfertar($regra->promocao)) {
                $this->erroPromocao = 'A oferta não está mais disponível para este pedido.';

                return;
            }

            $this->adicionarOfertaNaPrevia($gatilho, $oferta->setRelation('regra', $regra));
            $this->notificarPai();

            return;
        }

        if ($this->recusaPedidoDeApp()) {
            return;
        }

        $gatilho = ItensPedido::where('item_pedido_pedido_id', $this->pedidoId)
            ->where('item_pedido_status', 'INSERIDO')
            ->with('produto')
            ->find((int) $gatilhoId);
        $regra = $gatilho ? app(PrecificadorService::class)->regraAdicionalDoProduto($gatilho->item_pedido_produto_id) : null;
        $oferta = $regra?->ofertasDisponiveis()->first(fn (PromocaoAdicionalOferta $o) => $o->id === $ofertaId);

        if (! $gatilho || ! $oferta || ! $this->podeOfertar($regra->promocao)) {
            $this->erroPromocao = 'A oferta não está mais disponível para este pedido.';

            return;
        }

        try {
            $linha = new LinhaPrecificada([], [], $gatilho->produto, $regra, $oferta->setRelation('regra', $regra));
            $novo = app(LancamentoItemPedidoService::class)->gravarOferta($this->pedidoId, $gatilho, $linha);
        } catch (PromocaoIndisponivelException $e) {
            $this->erroPromocao = $e->getMessage();

            return;
        }

        if ($novo) {
            $this->itens[] = $this->itemParaLista($novo->load(['produto.categoria', 'adicionaisItemPedido.adicional']));
            $this->notificarPai();
        }
    }

    /**
     * Toda vez que um produto é lançado: monta as sugestões dele (vendáveis
     * no seletor), inclusive as que já estão no pedido — o modal mostra
     * quantas.
     */
    protected function sugerirLeveTambem(?int $produtoId): void
    {
        $produto = $produtoId ? Produto::find($produtoId) : null;

        if (! $produto) {
            return;
        }

        $precificador = app(PrecificadorService::class);

        $sugeridos = $produto->leveTambem()
            ->with('categoria')
            ->whereIn('produto_tipo', [ProdutoTipoEnum::PRODUZIDO->value, ProdutoTipoEnum::REVENDA->value])
            ->where('produto_cardapio_garcom', true)
            ->get();

        if ($sugeridos->isEmpty()) {
            return;
        }

        $this->leveTambemModal = [
            'origem' => $produto->produto_descricao,
            'produtos' => $sugeridos->map(fn (Produto $p): array => [
                'id' => $p->id,
                'nome' => $p->produto_descricao,
                'categoria' => $p->categoria?->categoria_nome,
                'foto' => $p->getMiniaturaUrl(56),
                'preco' => $precificador->resolver($p)->precoFinal(),
            ])->all(),
        ];
    }

    /**
     * Escolheu uma sugestão do "Leve também": segue o fluxo normal do produto.
     * As outras sugestões voltam quando o modal do produto fechar (ex.: levar
     * dois refrigerantes diferentes); "Agora não" encerra.
     */
    public function escolherLeveTambem(int $produtoId): void
    {
        $produtos = collect($this->leveTambemModal['produtos'] ?? []);

        if (! $produtos->contains('id', $produtoId)) {
            return;
        }

        $restantes = $produtos->reject(fn (array $p): bool => $p['id'] === $produtoId)->values()->all();
        $this->leveTambemModal = $restantes === [] ? null : ['origem' => $this->leveTambemModal['origem'], 'produtos' => $restantes];

        $this->selecionarProduto($produtoId);
    }

    public function fecharLeveTambem(): void
    {
        $this->leveTambemModal = null;
    }

    /** Fechou o modal da promoção sem escolher: oferta pendente recusada não volta. */
    public function fecharPromoModal(): void
    {
        if (($this->promoModal['tipo'] ?? null) === 'oferta') {
            $this->ofertasRecusadasItens[] = (string) $this->promoModal['gatilho_item_id'];
        }

        $this->promoModal = null;
    }

    /** Oferta escolhida no modal do produto, para a prévia (sem pedido gravado ainda). */
    protected function ofertaEscolhidaNaPrevia(): ?PromocaoAdicionalOferta
    {
        $opcao = $this->ofertaEscolhidaId ? collect($this->ofertasDisponiveis)->firstWhere('oferta_id', $this->ofertaEscolhidaId) : null;

        if (! $opcao) {
            return null;
        }

        $oferta = PromocaoAdicionalOferta::with(['regra.promocao', 'produtoOferta.categoria'])->find($opcao['oferta_id']);

        return $oferta && ! $oferta->esgotada() && $oferta->regra?->promocao?->vigente() && ! $oferta->regra->promocao->esgotada() ? $oferta : null;
    }

    /**
     * Linha de prévia da oferta, ligada ao gatilho por origem_tmp. Grátis vira
     * cortesia (preço de tabela no unitário, valor 0), igual a gravarOferta().
     *
     * @param  array<string, mixed>  $gatilho
     */
    protected function adicionarOfertaNaPrevia(array $gatilho, PromocaoAdicionalOferta $oferta): void
    {
        $produto = $oferta->produtoOferta()->with('categoria')->first();

        if (! $produto) {
            return;
        }

        $gratis = round((float) $oferta->pao_valor_adicional, 2) <= 0.0;
        $unitario = $gratis ? (float) ItensPedido::precoUnitario($produto)['valor_unitario'] : (float) $oferta->pao_valor_adicional;

        $previa = (new ItensPedido([
            'item_pedido_produto_id' => $produto->id,
            'item_pedido_cliente_id' => $gatilho['cliente_id'] ?? null,
            'item_pedido_quantidade' => 1,
            'item_pedido_valor_unitario' => $unitario,
            'item_pedido_valor' => $gratis ? 0 : $unitario,
            'item_pedido_desconto' => $gratis ? $unitario : 0,
            'item_pedido_desconto_unitario' => 0,
            'item_pedido_valor_adicionais' => 0,
            'item_pedido_promocao_adicional_regra_id' => $oferta->pao_regra_id,
            'item_pedido_cortesia' => $gratis,
        ]))->setRelation('produto', $produto);

        $this->itens[] = $this->itemParaLista($previa, []) + [
            'oferta_id' => $oferta->id,
            'origem_tmp' => (string) $gatilho['id'],
            'promocao_adicional_id' => (int) $oferta->regra->par_promocao_id,
        ];
    }

    // ── Quantidade modal simples ─────────────────────────────────────────────

    public function incrementarQuantidadeModal(): void
    {
        $this->quantidade++;
    }

    public function decrementarQuantidadeModal(): void
    {
        // Só decrementa em passo inteiro quando há mais de 1 unidade.
        // Frações (⅓/½) são definidas pelos botões dedicados.
        if ($this->quantidade > 1) {
            $this->quantidade = $this->quantidade - 1;
        }
    }

    public function setQuantidadeModal(float $valor): void
    {
        // Permite frações (⅓ = 0,3333, ½ = 0,5) sem forçar mínimo de 0,5.
        $this->quantidade = $valor > 0 ? round($valor, 4) : 1;
    }

    // ── Modal de sabores ─────────────────────────────────────────────────────

    protected function abrirSaboresModal(int $produtoId, Produto $produtoBase): void
    {
        $categoria = $produtoBase->categoria;
        $tiposVenda = [ProdutoTipoEnum::PRODUZIDO->value, ProdutoTipoEnum::REVENDA->value];

        $produtos = Produto::with(['categoria', 'adicionais'])
            ->where('produto_categoria_id', $categoria->id)
            ->whereIn('produto_tipo', $tiposVenda)
            ->where('produto_cardapio_garcom', true)
            ->orderBy('produto_descricao')
            ->get()
            ->map(fn ($p) => [
                'id' => $p->id,
                'nome' => $p->produto_descricao,
                'codimentacao' => $p->produto_codimentacao ?? null,
                'foto' => $p->getMiniaturaUrl(56),
                'fotoPizza' => $p->getMiniaturaUrl(64),
                // Adicionais vinculados ao sabor: a pizza só leva os comuns a todos os sabores (regra do servidor).
                'adicionais' => $p->adicionais
                    ->map(fn (Adicional $adicional) => [
                        'id' => $adicional->id,
                        'nome' => $adicional->adicional_nome,
                        'valor' => (float) $adicional->adicional_valor,
                    ])
                    ->values()
                    ->all(),
                // Preço da fração respeita a mesma regra do cardápio: promoção
                // relâmpago/adicional "só inteira" volta ao preço normal na
                // fração (ver Produto::precoFracaoCardapio()). A pizza inteira
                // (um sabor) usa precoInteira, com o preço do gatilho.
                'preco' => $p->precoFracaoCardapio(),
                'precoInteira' => app(PrecificadorService::class)->resolver($p)->precoFinal(),
                'precoOriginal' => (float) $p->produto_preco_venda,
                'temRelampago' => app(PrecificadorService::class)->promocoesVigentesDoProduto($p->id)->isNotEmpty(),
                'controlaEstoque' => (bool) $p->produto_controla_estoque,
                'saldoEstoque' => (float) $p->produto_saldo_estoque,
                'unidadeEstoque' => $p->produto_unidade_estoque,
            ])
            ->toArray();

        $presel = collect($produtos)->firstWhere('id', $produtoId);

        $this->saboresCategoriaNome = $categoria->categoria_nome;
        $this->saboresCategoriaId = $categoria->id;
        $this->respostas = [];
        $maxSabores = $produtoBase->maxSaboresCardapio();
        $this->saboresOpcoes = $categoria->quantidadesSaboresResolvidas()
            ->filter(fn ($o) => $o->quantidade_sabor_quantidade >= 2 && $o->quantidade_sabor_quantidade <= $maxSabores)
            ->map(fn ($o) => ['quantidade' => $o->quantidade_sabor_quantidade, 'descricao' => $o->quantidade_sabor_descricao])
            ->values()
            ->all();
        $this->saboresRegraPreco = $categoria->regraPrecoSaboresResolvida()->value;
        $this->saboresFormato = strtolower($categoria->formatoPizza()->value);
        $this->adicionaisSelecionados = [];
        $this->saboresModo = 1;
        $this->saboresProdutos = $produtos;
        $this->saboresSelecionados = $presel ? [$presel] : [];
        $this->saboresModalAberta = true;
        $this->atualizarOfertaSaborUnico();
        $this->atualizarPerguntasSabores();

        if ($presel) {
            $this->js("setTimeout(() => document.getElementById('sabor-item-{$produtoId}')?.scrollIntoView({ behavior: 'smooth', block: 'center' }), 320)");
        }
    }

    public function setModoSabores(int $modo): void
    {
        if ($modo !== 1 && ! collect($this->saboresOpcoes)->contains('quantidade', $modo)) {
            return;
        }

        $this->saboresModo = $modo;
        $this->saboresSelecionados = [];
        $this->atualizarOfertaSaborUnico();
        $this->atualizarPerguntasSabores();
    }

    public function toggleSabor(int $produtoId): void
    {
        $produto = collect($this->saboresProdutos)->firstWhere('id', $produtoId);
        if (! $produto) {
            return;
        }

        $jaSelected = collect($this->saboresSelecionados)->contains('id', $produtoId);

        if ($jaSelected) {
            $this->saboresSelecionados = array_values(
                array_filter($this->saboresSelecionados, fn ($s) => $s['id'] !== $produtoId)
            );
        } elseif ($this->saboresModo === 1) {
            $this->saboresSelecionados = [$produto];
        } elseif (count($this->saboresSelecionados) < $this->saboresModo) {
            $this->saboresSelecionados[] = $produto;
        }

        $this->atualizarOfertaSaborUnico();
        $this->atualizarPerguntasSabores();
    }

    /**
     * Pizza inteira (um sabor) responde as perguntas do produto (e da
     * categoria); pizza de sabores, só as da categoria — mesma regra do
     * servidor. Respostas de perguntas que saíram da tela são descartadas.
     */
    protected function atualizarPerguntasSabores(): void
    {
        $perguntas = $this->saboresModo === 1 && count($this->saboresSelecionados) === 1
            ? Produto::with('categoria')->find($this->saboresSelecionados[0]['id'])?->perguntasAplicaveis()
            : Categoria::find($this->saboresCategoriaId)?->perguntasAplicaveis();

        $this->perguntasDisponiveis = ($perguntas ?? collect())->map->paraTela()->values()->all();
        $this->respostas = array_intersect_key($this->respostas, array_flip(array_column($this->perguntasDisponiveis, 'id')));
    }

    /**
     * Marca/desmarca uma opção: escolha única troca a opção; múltipla escolhe
     * até o máximo da pergunta.
     */
    public function alternarResposta(int $perguntaId, int $opcaoId): void
    {
        $pergunta = collect($this->perguntasDisponiveis)->firstWhere('id', $perguntaId);

        if (! $pergunta || ! collect($pergunta['opcoes'])->contains('id', $opcaoId)) {
            return;
        }

        $marcadas = array_map('intval', $this->respostas[$perguntaId] ?? []);

        $this->respostas[$perguntaId] = match (true) {
            in_array($opcaoId, $marcadas, true) => array_values(array_diff($marcadas, [$opcaoId])),
            $pergunta['maximo'] <= 1 => [$opcaoId],
            count($marcadas) < $pergunta['maximo'] => [...$marcadas, $opcaoId],
            default => $marcadas,
        };
    }

    /** Acréscimo das opções marcadas, por unidade — prévia do total no modal. */
    public function valorUnitarioRespostas(): float
    {
        return (float) collect($this->perguntasDisponiveis)
            ->flatMap(fn (array $pergunta) => collect($pergunta['opcoes'])
                ->filter(fn (array $opcao) => in_array($opcao['id'], array_map('intval', $this->respostas[$pergunta['id']] ?? []), true)))
            ->sum('valor');
    }

    /**
     * Ofertas da pizza: inteira (um sabor) usa a regra do sabor; meia a meia/
     * terços, só com a pizza completa e se a campanha valer para meia a meia
     * (PrecificadorService::regraOfertaDoCombo()). Recalculada a cada mudança
     * de modo ou seleção de sabor.
     */
    protected function atualizarOfertaSaborUnico(): void
    {
        $this->ofertasDisponiveis = [];
        $this->ofertaEscolhidaId = null;

        $ids = array_map(fn (array $sabor) => (int) $sabor['id'], $this->saboresSelecionados);

        if ($ids === [] || count($ids) !== $this->saboresModo) {
            return;
        }

        $this->ofertasDisponiveis = $this->montarOfertasDisponiveis($ids[0], count($ids) > 1 ? $ids : []);
    }

    /**
     * Meia a meia/terços: o Alpine escolhe os sabores sem ida ao servidor e
     * só avisa quando a pizza fica completa (ou deixa de estar), para o modal
     * mostrar as ofertas da campanha.
     *
     * @param  array<int, int|string>  $ids
     */
    public function sincronizarSabores(array $ids): void
    {
        if (count($ids) === $this->saboresModo) {
            $this->aplicarSaboresDoNavegador($ids);

            return;
        }

        $porId = collect($this->saboresProdutos)->keyBy('id');
        $this->saboresSelecionados = collect($ids)
            ->map(fn ($id) => is_numeric($id) ? $porId->get((int) $id) : null)
            ->filter()
            ->values()
            ->all();
        $this->atualizarOfertaSaborUnico();
    }

    /**
     * Confirma a pizza. `$idsDoNavegador` é a seleção montada no Alpine (sem ida
     * ao servidor por toque): o servidor só aproveita os ids, depois de validar
     * contra os sabores da categoria aberta; o preço é sempre o dele. Sem ids,
     * vale a seleção já gravada por toggleSabor().
     *
     * Os adicionais marcados também vêm do navegador; o servidor só aceita os
     * vinculados a todos os sabores (LancamentoItemPedidoService).
     *
     * @param  array<int, int|string>|null  $idsDoNavegador
     * @param  array<int, int|string>|null  $adicionaisDoNavegador
     */
    public function confirmarSabores(?array $idsDoNavegador = null, ?array $adicionaisDoNavegador = null): void
    {
        if ($adicionaisDoNavegador !== null) {
            $this->adicionaisSelecionados = array_values(array_map('intval', array_filter($adicionaisDoNavegador, 'is_numeric')));
        }

        if ($idsDoNavegador !== null && ! $this->aplicarSaboresDoNavegador($idsDoNavegador)) {
            $this->erroPromocao = 'Não foi possível confirmar os sabores escolhidos. Escolha novamente.';

            return;
        }

        $ids = array_map(fn (array $sabor) => (int) $sabor['id'], $this->saboresSelecionados);

        if (count($ids) !== $this->saboresModo) {
            return;
        }

        $this->erroPromocao = null;
        $this->erroEstoque = null;
        $this->avisoEstoque = null;

        // Pizza inteira (um sabor) é o próprio item, com relâmpago e oferta;
        // dois ou mais sabores viram UMA linha com os sabores congelados,
        // igual ao checkout público (ver LancamentoItemPedidoService). Sem
        // pedido gravado, a oferta fica na prévia — como no item avulso (confirmarItem).
        try {
            $linha = app(LancamentoItemPedidoService::class)->precificar(new ItemSolicitado(
                produtoId: $ids[0],
                saboresIds: count($ids) > 1 ? $ids : [],
                adicionaisIds: array_map('intval', $this->adicionaisSelecionados),
                observacao: $this->saboresObservacao,
                ofertaProdutoId: $this->ofertaProdutoEscolhido(),
                clienteId: $this->clienteSelecionadoId ?: null,
                respostas: $this->respostas,
            ), CanalLancamentoEnum::SALAO, comPromocoes: (bool) $this->pedidoId, comRelampago: true, comPromoAdicional: true);
        } catch (ItemIndisponivelException|ComboSaboresInvalidoException|PerguntaNaoRespondidaException $e) {
            $this->erroPromocao = $e->getMessage();

            return;
        }

        if (! $this->lancar($linha)) {
            return;
        }

        $this->fecharSaboresModal();
        $this->notificarPai();
        $lancado = $this->ultimoLancadoProdutoId;
        $this->verificarPromocoesExigencia();
        $this->sugerirLeveTambem($lancado);
    }

    /**
     * Valida a seleção vinda do navegador: ids inteiros, sem repetição, todos
     * da categoria aberta (saboresProdutos) e na quantidade do modo escolhido.
     *
     * @param  array<int|string, mixed>  $ids
     */
    protected function aplicarSaboresDoNavegador(array $ids): bool
    {
        if (! array_is_list($ids) || count($ids) !== $this->saboresModo) {
            return false;
        }

        foreach ($ids as $id) {
            if (! is_int($id) && ! (is_string($id) && ctype_digit($id))) {
                return false;
            }
        }

        $ids = array_map('intval', $ids);
        $porId = collect($this->saboresProdutos)->keyBy('id');

        if (count(array_unique($ids)) !== count($ids) || collect($ids)->contains(fn (int $id) => ! $porId->has($id))) {
            return false;
        }

        $antes = array_map(fn (array $sabor) => (int) $sabor['id'], $this->saboresSelecionados);

        if ($antes !== $ids) {
            $this->saboresSelecionados = array_map(fn (int $id) => $porId[$id], $ids);
            $this->atualizarOfertaSaborUnico();
            $this->atualizarPerguntasSabores();
        }

        return true;
    }

    public function fecharSaboresModal(): void
    {
        $this->saboresModalAberta = false;
        $this->saboresObservacao = '';
        $this->saboresSelecionados = [];
        $this->saboresProdutos = [];
        $this->clienteSelecionadoId = $this->clientePadraoId;
        $this->ofertasDisponiveis = [];
        $this->ofertaEscolhidaId = null;
        $this->perguntasDisponiveis = [];
        $this->respostas = [];
        $this->saboresCategoriaId = null;
        $this->adicionaisSelecionados = [];
    }

    // ── Adicionais ───────────────────────────────────────────────────────────

    public function toggleAdicional(int $adicionalId): void
    {
        if (in_array($adicionalId, $this->adicionaisSelecionados)) {
            $this->adicionaisSelecionados = array_values(
                array_filter($this->adicionaisSelecionados, fn ($id) => $id !== $adicionalId)
            );
        } else {
            $this->adicionaisSelecionados[] = $adicionalId;
        }
    }

    public function confirmarItem(): void
    {
        if (! $this->produtoSelecionado) {
            return;
        }

        $this->erroPromocao = null;
        $this->erroEstoque = null;
        $this->avisoEstoque = null;

        // Sem pedido gravado valem a relâmpago e o preço do gatilho, mas a
        // oferta vira linha de prévia: o Atender Pedido consome e revalida no save.
        try {
            $linha = app(LancamentoItemPedidoService::class)->precificar(new ItemSolicitado(
                produtoId: (int) $this->produtoSelecionadoId,
                quantidade: $this->quantidade,
                adicionaisIds: array_map('intval', $this->adicionaisSelecionados),
                observacao: $this->observacao,
                ofertaProdutoId: $this->ofertaProdutoEscolhido(),
                clienteId: $this->clienteSelecionadoId ?: null,
                respostas: $this->respostas,
            ), CanalLancamentoEnum::SALAO, comPromocoes: (bool) $this->pedidoId, comRelampago: true, comPromoAdicional: true);
        } catch (ItemIndisponivelException|PerguntaNaoRespondidaException $e) {
            $this->erroPromocao = $e->getMessage();

            return;
        }

        if (! $this->lancar($linha)) {
            return;
        }

        $this->fecharModal();
        $this->notificarPai();
        $lancado = $this->ultimoLancadoProdutoId;
        $this->verificarPromocoesExigencia();
        $this->sugerirLeveTambem($lancado);
    }

    /** Dispensa o toast de erro/aviso de estoque exibido dentro dos modais. */
    public function fecharToastEstoque(): void
    {
        $this->erroEstoque = null;
        $this->avisoEstoque = null;
    }

    public function fecharModal(): void
    {
        $this->modalAberta = false;
        $this->produtoSelecionado = null;
        $this->produtoSelecionadoId = null;
        $this->adicionaisDisponiveis = [];
        $this->adicionaisSelecionados = [];
        $this->clienteSelecionadoId = $this->clientePadraoId;
        $this->ofertasDisponiveis = [];
        $this->ofertaEscolhidaId = null;
        $this->perguntasDisponiveis = [];
        $this->respostas = [];
    }

    // ── Quantidade itens na lista ────────────────────────────────────────────

    public function incrementarQtd(string $itemId): void
    {
        $this->ajustarQtd($itemId, +1);
    }

    public function decrementarQtd(string $itemId): void
    {
        $this->ajustarQtd($itemId, -1);
    }

    protected function ajustarQtd(string $itemId, float $delta): void
    {
        if ($this->recusaPedidoDeApp()) {
            return;
        }

        foreach ($this->itens as &$item) {
            if ((string) $item['id'] !== (string) $itemId) {
                continue;
            }

            // Item promocional tem preço E quantidade congelados: o ledger da
            // promoção (promocao_consumos / promocao_adicional_consumos) grava
            // um único evento imutável por item_pedido_id, então não dá para
            // debitar/estornar parcialmente por aqui. Para mudar a quantidade,
            // remova o item e adicione de novo (ver removerItem()). A linha da
            // oferta (item_origem_id setado) também é sempre quantidade 1.
            if (! empty($item['promocao_id']) || ! empty($item['promocao_adicional_regra_id']) || ! empty($item['item_origem_id'])) {
                return;
            }

            // Pizza de sabores é uma linha com quantidade inteira (nº de pizzas),
            // então cai no denominador 1. As frações abaixo só sobrevivem para
            // linhas legadas gravadas antes da linha única de sabores.
            // Incrementa/decrementa na grade da fração: inteiro (1), meia (½) ou
            // terço (⅓). Trabalha em "unidades da fração" para evitar resíduo
            // (ex.: ⅓ → 0,3333 → 0,6667 → 1,0), sem corromper a precisão.
            $qtdAtual = (float) $item['quantidade'];
            $fracPart = $qtdAtual - floor($qtdAtual);
            if ($fracPart < 0.01) {
                $denom = 1;          // item inteiro
            } elseif (abs($fracPart - 0.5) < 0.02) {
                $denom = 2;          // meia
            } else {
                $denom = 3;          // terço
            }

            $unidades = max(1, (int) round($qtdAtual * $denom) + (int) $delta);
            $novaQtd = $denom === 1 ? (float) $unidades : round($unidades / $denom, 4);

            $lancamento = app(LancamentoItemPedidoService::class);

            if ($this->pedidoId && is_numeric($itemId)) {
                if ($gravado = ItensPedido::find($itemId)) {
                    $lancamento->atualizarQuantidade($gravado, $novaQtd);
                    $item = $this->itemParaLista($gravado->load(['produto.categoria', 'adicionaisItemPedido.adicional']));
                }

                break;
            }

            // Prévia: os adicionais acompanham a quantidade, como no item gravado.
            $item['quantidade'] = $novaQtd;
            $item['desconto'] = round(($item['desconto_unit'] ?? 0) * $novaQtd, 2);
            $item['adicionais_valor'] = $lancamento->valorDosAdicionais($item['adicionais'] ?? [], $novaQtd);
            $item['valor'] = round(($item['valor_unitario'] * $novaQtd) - $item['desconto'] + $item['adicionais_valor'], 2);
            // Valor voltou ao da tabela: a parte do combo é refeita em notificarPai().
            $item['desconto_combo'] = 0;
            break;
        }
        unset($item);

        $this->notificarPai();
    }

    /**
     * A section de Carrinho fixa no topo da página AtenderPedido (fora deste
     * componente, ver $carrinhoTopo) reaproveita os nomes de método
     * incrementarQtd/decrementarQtd/removerItem/abrirEditModal via o mesmo
     * partial de linha — mas ela roda no componente Page, então esses
     * cliques chegam aqui como eventos repassados em vez de chamada direta.
     */
    #[On('pedido-incrementar-item')]
    public function onIncrementarItemExterno(string $itemId): void
    {
        $this->incrementarQtd($itemId);
    }

    #[On('pedido-decrementar-item')]
    public function onDecrementarItemExterno(string $itemId): void
    {
        $this->decrementarQtd($itemId);
    }

    #[On('pedido-remover-item')]
    public function onRemoverItemExterno(string $itemId): void
    {
        $this->removerItem($itemId);
    }

    /** Itens mudaram fora do componente (ex.: cortesia na página): relê do banco e avisa o pai. */
    #[On('pedido-recarregar-itens')]
    public function onRecarregarItensExterno(): void
    {
        $this->carregarItensDB();
        $this->notificarPai();
    }

    /**
     * Atender Pedido (pedido novo) tirou a relâmpago de itens da prévia
     * porque a forma de pagamento não vale para ela: a lista passa a mostrar o
     * preço normal. Pedido gravado relê do banco (pedido-recarregar-itens).
     */
    #[On('pedido-previa-substituir')]
    public function onSubstituirPrevia(array $itens): void
    {
        if ($this->pedidoId) {
            return;
        }

        $this->itens = array_values($itens);
        $this->sincronizarPromocaoCombo(convidar: false);
        $this->dispatch('itens-pedido-atualizados', itens: $this->itens);
    }

    #[On('pedido-abrir-edicao-item')]
    public function onAbrirEdicaoItemExterno(string $itemId): void
    {
        $this->abrirEditModal($itemId);
    }

    public function removerItem(string $itemId): void
    {
        if ($this->recusaPedidoDeApp()) {
            return;
        }

        // ids das linhas de oferta removidas em cascata (item-gatilho removido
        // leva a(s) linha(s) de oferta vinculada(s) junto — não faz sentido
        // manter a brotinho promocional sem a pizza que a habilitou).
        $idsOfertaRemovidos = [];

        if ($this->pedidoId && is_numeric($itemId)) {
            if ($item = ItensPedido::find($itemId)) {
                $idsOfertaRemovidos = app(LancamentoItemPedidoService::class)->remover($item);
            }
        }

        $idsRemovidos = array_merge([$itemId], array_map('strval', $idsOfertaRemovidos));

        // Prévia: a oferta some junto com o gatilho que a habilitou.
        foreach ($this->itens as $i) {
            if ((string) ($i['origem_tmp'] ?? '') === (string) $itemId) {
                $idsRemovidos[] = (string) $i['id'];
            }
        }

        $this->itens = array_values(
            array_filter($this->itens, fn ($i) => ! in_array((string) $i['id'], $idsRemovidos, true))
        );

        $this->notificarPai();
    }

    // ── Edição de item existente ─────────────────────────────────────────────

    public function abrirEditModal(string $itemId): void
    {
        $item = collect($this->itens)->firstWhere('id', $itemId);
        if (! $item) {
            return;
        }

        $this->editItemId = $itemId;
        $this->editObservacao = $item['observacao'] ?? '';
        $this->editAdicionaisSelecionados = array_column($item['adicionais'] ?? [], 'id');
        $this->editClienteId = $item['cliente_id'] ?? null;

        // Pizza de sabores: só os adicionais vinculados a TODOS os sabores
        // (mesma regra do RazelFood) — borda de chocolate não vale para a
        // metade calabresa.
        $produtoIds = ! empty($item['multi_sabor'])
            ? array_column($item['sabores'] ?? [], 'produto_id')
            : [$item['produto_id']];

        // Comuns na ordem do primeiro sabor (intersectByKeys mantém a ordem dele).
        $this->editAdicionaisDisponiveis = Produto::with('adicionais')
            ->whereIn('id', $produtoIds)
            ->get()
            ->sortBy(fn (Produto $produto) => array_search($produto->id, $produtoIds))
            ->map(fn (Produto $produto) => $produto->adicionais
                ->mapWithKeys(fn (Adicional $adicional) => [$adicional->id => [
                    'id' => $adicional->id,
                    'nome' => $adicional->adicional_nome,
                    'valor' => (float) $adicional->adicional_valor,
                ]]))
            ->reduce(fn ($comuns, $doProduto) => $comuns === null ? $doProduto : $comuns->intersectByKeys($doProduto))
            ?->values()
            ->toArray() ?? [];

        $this->editModalAberta = true;
    }

    public function toggleEditAdicional(int $adicionalId): void
    {
        if (in_array($adicionalId, $this->editAdicionaisSelecionados)) {
            $this->editAdicionaisSelecionados = array_values(
                array_filter($this->editAdicionaisSelecionados, fn ($id) => $id !== $adicionalId)
            );
        } else {
            $this->editAdicionaisSelecionados[] = $adicionalId;
        }
    }

    public function salvarEdicaoItem(): void
    {
        $itemId = $this->editItemId;
        if (! $itemId) {
            return;
        }

        if ($this->recusaPedidoDeApp()) {
            $this->fecharEditModal();

            return;
        }

        $lancamento = app(LancamentoItemPedidoService::class);
        $adicionaisIds = array_map('intval', $this->editAdicionaisSelecionados);

        foreach ($this->itens as &$item) {
            if ((string) $item['id'] !== (string) $itemId) {
                continue;
            }

            if ($this->pedidoId && is_numeric($itemId)) {
                if ($gravado = ItensPedido::find($itemId)) {
                    // Preço congelado da linha (inclusive a fração de sabor):
                    // só os adicionais mudam.
                    $lancamento->trocarAdicionais($gravado, $adicionaisIds);
                    $gravado->update([
                        'item_pedido_observacao' => $this->editObservacao ?: null,
                        'item_pedido_cliente_id' => $this->editClienteId ?: null,
                    ]);
                    $item = $this->itemParaLista($gravado->load(['produto.categoria', 'adicionaisItemPedido.adicional']));
                }

                break;
            }

            // Prévia: mantém o valor base e troca só os adicionais.
            $adicionais = array_values(array_filter(
                $this->editAdicionaisDisponiveis,
                fn (array $adicional) => in_array((int) $adicional['id'], $adicionaisIds, true),
            ));
            $valorAdicionais = $lancamento->valorDosAdicionais($adicionais, (float) $item['quantidade']);
            // Sem a parte do combo: ela é refeita em notificarPai().
            $baseSemAdicionais = round((float) $item['valor'] + (float) ($item['desconto_combo'] ?? 0) - (float) ($item['adicionais_valor'] ?? 0), 2);
            $item['desconto'] = round((float) ($item['desconto'] ?? 0) - (float) ($item['desconto_combo'] ?? 0), 2);
            $item['desconto_combo'] = 0;

            $item['observacao'] = $this->editObservacao;
            $item['adicionais'] = $adicionais;
            $item['adicionais_valor'] = $valorAdicionais;
            $item['valor'] = round($baseSemAdicionais + $valorAdicionais, 2);
            $item['cliente_id'] = $this->editClienteId ?: null;
            $item['cliente_nome'] = $this->nomeDoCliente($this->editClienteId);
            break;
        }
        unset($item);

        $this->fecharEditModal();
        $this->notificarPai();
    }

    public function fecharEditModal(): void
    {
        $this->editModalAberta = false;
        $this->editItemId = null;
        $this->editObservacao = '';
        $this->editAdicionaisDisponiveis = [];
        $this->editAdicionaisSelecionados = [];
        $this->editClienteId = null;
    }

    protected function notificarPai(): void
    {
        $this->sincronizarPromocaoCombo();
        $this->dispatch('itens-pedido-atualizados', itens: $this->itens);
    }

    public function render()
    {
        return view('livewire.pedido-produto-selector');
    }
}

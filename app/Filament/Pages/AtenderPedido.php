<?php

namespace App\Filament\Pages;

use App\Enums\AcaoAutorizadaEnum;
use App\Enums\CanalPromocaoDescontoEnum;
use App\Enums\PedidoOrigemEnum;
use App\Enums\StatusPedidoEnum;
use App\Enums\StonePedidoModo;
use App\Enums\StonePedidoStatus;
use App\Enums\TipoAtendimentoEnum;
use App\Exceptions\CupomInvalidoException;
use App\Exceptions\FiadoNaoPermitidoException;
use App\Exceptions\PromocaoIndisponivelException;
use App\Exceptions\StoneConnectException;
use App\Exceptions\StoneResultadoDesconhecidoException;
use App\Filament\Concerns\AutorizaComPinDeGerente;
use App\Filament\Concerns\ConcedeCortesiaNoItem;
use App\Filament\Support\PedidoStatusActions;
use App\Livewire\PedidoProdutoSelector;
use App\Models\AdicionaisItemPedido;
use App\Models\Cliente;
use App\Models\Cupom;
use App\Models\ItensPedido;
use App\Models\Maquininha;
use App\Models\OpcoesEntregas;
use App\Models\OpcoesPagamento;
use App\Models\PagamentosPedido;
use App\Models\Pedido;
use App\Models\Produto;
use App\Models\PromocaoAdicional;
use App\Models\PromocaoAdicionalOferta;
use App\Models\PromocaoAdicionalRegra;
use App\Models\PromocaoDescontoPedido;
use App\Models\PromocaoRelampago;
use App\Models\StonePedido;
use App\Services\ClienteResolverService;
use App\Services\CortesiaService;
use App\Services\CupomPedidoService;
use App\Services\CupomService;
use App\Services\EstoqueService;
use App\Services\FiadoPedidoService;
use App\Services\LancamentoItemPedidoService;
use App\Services\LinhaPrecificada;
use App\Services\PagamentosCombinadosService;
use App\Services\PrecificadorService;
use App\Services\PromocaoAdicionalService;
use App\Services\PromocaoCombo\PromocaoComboService;
use App\Services\PromocaoDescontoPedidoService;
use App\Services\PromocaoRelampagoService;
use App\Services\Stone\StoneRecebimentoService;
use App\Services\TotaisPedidoService;
use App\Support\Pedido\MensagemPedidoWhatsapp;
use App\Support\Telefone;
use App\Support\TotaisPedido;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use UnitEnum;

/**
 * Tela unificada de criar/editar Pedido, substituindo o Wizard/Sections do
 * PedidoResource — mesmo padrão já usado em OperarVenda: Page Livewire pura
 * orquestrando componentes "burros" (PedidoProdutoSelector, ClientePicker,
 * EntregaPagamentoPicker) via eventos nomeados, sem Schema/Form Builder.
 *
 * O split de pagamento (EntregaPagamentoPicker) é dado COMBINADO/informativo
 * — grava em pagamentos_pedidos, nunca cria Venda nem mexe em
 * SessaoCaixa/MovimentacoesSessaoCaixa. O recebimento de verdade continua
 * acontecendo só via OperarVenda.
 */
class AtenderPedido extends Page
{
    use AutorizaComPinDeGerente;
    use ConcedeCortesiaNoItem;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingBag;

    protected static ?string $navigationLabel = 'Atender Pedido';

    protected static UnitEnum|string|null $navigationGroup = 'Comercial';

    protected static ?int $navigationSort = 21;

    protected static ?string $title = 'Pedido';

    protected static ?string $slug = 'pedidos/atender/{pedido?}';

    protected string $view = 'filament.pages.atender-pedido';

    protected Width|string|null $maxContentWidth = Width::Full;

    public ?int $pedidoId = null;

    /** Ofertas da prévia que não puderam ser gravadas no último save (aviso). */
    protected array $avisosOfertas = [];

    /** @var array<int, array<string, mixed>> */
    public array $itensCarrinho = [];

    /** @var array<string, mixed> */
    public array $clienteData = [];

    /**
     * Endereço de entrega gravado no pedido quando a tela abriu (ou no último
     * salvamento). Na edição o snapshot só é regravado se o atendente mudar o
     * texto — não sobrescreve correção feita por outra tela enquanto esta
     * estava aberta.
     */
    #[Locked]
    public ?string $enderecoEntregaCarregado = null;

    /** @var array<string, mixed> */
    public array $entregaPagamentoData = ['opcaoEntregaId' => null, 'pagamentos' => []];

    public string $observacao = '';

    // ── Cupom de desconto (D3: pedido por telefone/WhatsApp também vale) ──
    // Pedido novo: o cupom fica na tela e é aplicado ao salvar. Pedido em edição:
    // aplicar/remover grava na hora, até o pedido ser pago.
    public string $cupomCodigo = '';

    public ?int $cupomId = null;

    public ?string $statusSelecionado = null;

    #[Locked]
    public bool $somenteLeitura = false;

    /**
     * Pedido de app de delivery parceiro (D21): abre somente leitura e mostra
     * este aviso no lugar do aviso de status.
     */
    #[Locked]
    public ?string $avisoAppParceiro = null;

    // ── Cobrança na maquininha Stone (recebimento direto no pedido) ────────
    public bool $modalStoneAberta = false;

    public ?int $stoneMaquininhaId = null;

    /** Pedido gravado por "Salvar e cobrar": depois do envio a tela volta em branco, como no save(). */
    public bool $stonePedidoRecemCriado = false;

    /** form|aguardando|pago|erro|cancelado|indeterminado */
    public string $stoneStatusModal = 'aguardando';

    public ?string $stoneErroModal = null;

    public ?int $stonePedidoId = null;

    /** Quem chamou persistir() (save ou salvarECobrar): é refeito depois da confirmação da relâmpago. */
    public string $salvarOrigem = 'save';

    /**
     * Pedido novo: o atendente confirmou que o Desconto no Pedido da prévia
     * não vale para a forma de pagamento escolhida. A partir daí a prévia
     * considera as formas escolhidas (sem desconto, ou o de outra promoção
     * que aceite essa forma).
     */
    public bool $descontoPedidoPelaForma = false;

    /** Fotografia do formulário no último salvamento — base de "alterações não salvas" (ver formularioSujo()). */
    public string $estadoSalvo = '';

    /**
     * Pedido que acabou de ser salvo: mensagem final para o WhatsApp do
     * cliente, aberta num modal na tela em branco depois do redirect.
     *
     * @var array{pedido_id: int, mensagem: string}|null
     */
    public ?array $mensagemFinal = null;

    /**
     * Status a partir dos quais o conteúdo do pedido não faz mais sentido
     * editar. Mais restritivo que StatusPedidoEnum::ehEditavelQuantoAoConteudo()
     * de propósito: aqui a tela inteira vira leitura, porque mexer no conteúdo
     * de um pedido já entregue exigiria também desfazer venda e estoque.
     */
    public const STATUS_SOMENTE_LEITURA = ['ENTREGUE', 'FINALIZADO', 'CANCELADO'];

    /** @return array<int, Action> */
    protected function getHeaderActions(): array
    {
        return [
            $this->cortesiaPedidoAction(),
            PedidoStatusActions::copiarLinkAcompanhamento()
                ->visible(fn (): bool => $this->pedidoId !== null)
                ->alpineClickHandler(fn (): string => PedidoStatusActions::jsCopiarLink(Pedido::linkAcompanhamentoDoPedido((int) $this->pedidoId))),
        ];
    }

    protected function itemDeCortesia(int $itemId): ItensPedido
    {
        return ItensPedido::whereKey($itemId)->where('item_pedido_pedido_id', $this->pedidoId)->firstOrFail();
    }

    protected function aposMudarCortesia(): void
    {
        $this->itensCarrinho = $this->carregarItensDoBanco($this->pedidoId);
        unset($this->resumoTotais);
        $this->dispatch('pedido-recarregar-itens')->to(PedidoProdutoSelector::class);
    }

    /** Todos os itens do pedido como cortesia: sai do estoque, não é cobrado nem vai para a nota. */
    private function cortesiaPedidoAction(): Action
    {
        return Action::make('cortesiaPedido')
            ->label('Pedido como cortesia')
            ->icon(Heroicon::OutlinedGift)
            ->color('warning')
            ->visible(fn (): bool => $this->pedidoId !== null && ! $this->somenteLeitura)
            ->modalHeading('Pedido inteiro como cortesia')
            ->modalDescription('Todos os itens saem do estoque, mas não são cobrados e não entram na nota fiscal. Frete e taxa seguem à parte.')
            ->modalWidth('md')
            ->schema(fn (): array => [
                TextInput::make('motivo')->label('Motivo')->required()->maxLength(255),
                ...$this->camposAutorizacao(AcaoAutorizadaEnum::CONCEDER_CORTESIA),
            ])
            ->action(function (array $data): void {
                $pedido = Pedido::findOrFail($this->pedidoId);

                $this->executarAutorizado(fn () => app(CortesiaService::class)->concederPedido(
                    $pedido, Auth::user(), $data['autorizador_id'] ?? null, $data['pin'] ?? null, $data['motivo'],
                ), 'Pedido marcado como cortesia.');

                $this->aposMudarCortesia();
            });
    }

    public static function canAccess(): bool
    {
        return (bool) (Auth::user()?->can('create:pedido') || Auth::user()?->can('update:pedido'));
    }

    public function mount(?Pedido $pedido = null): void
    {
        // Última maquininha usada por este operador — reduz o risco de
        // mandar a cobrança pro aparelho errado (ver Maquininha::scopeStoneDisponivel).
        $this->stoneMaquininhaId = session('stone_ultima_maquininha_id.'.Auth::id());
        $this->mensagemFinal = session('atender_pedido_mensagem_final');

        if (! $pedido?->exists) {
            return;
        }

        abort_unless(Auth::user()?->can('update', $pedido), 403);

        $pedido->loadMissing(['cliente', 'opcaoEntrega', 'pagamentosCombinados.usuarioPagou']);

        $this->pedidoId = $pedido->id;
        $this->statusSelecionado = $pedido->pedido_status;
        $this->observacao = (string) ($pedido->pedido_observacao_pagamento ?? '');
        $this->cupomId = $pedido->pedido_cupom_id;
        $this->cupomCodigo = (string) ($pedido->cupom?->cupom_codigo ?? '');
        $this->avisoAppParceiro = $pedido->ehDeAppParceiro() ? $pedido->avisoEdicaoAppParceiro() : null;
        $this->somenteLeitura = in_array($pedido->pedido_status, self::STATUS_SOMENTE_LEITURA, true) || $this->avisoAppParceiro !== null;

        $this->itensCarrinho = $this->carregarItensDoBanco($pedido->id);

        // Endereço vem do snapshot do pedido, nunca do cadastro do cliente: o
        // cadastro pode ter mudado depois (outro pedido, edição do cliente) e
        // salvar esta tela regravaria a entrega com o endereço errado. Os campos
        // estruturados ficam vazios — o ClientePicker mostra o texto livre
        // (enderecoEntrega) no lugar deles.
        $cliente = $pedido->pedido_cliente_id ? $pedido->cliente : null;
        $this->enderecoEntregaCarregado = $pedido->pedido_endereco_entrega;
        $this->clienteData = [
            'clienteId' => $cliente?->id,
            'celular' => $cliente?->cliente_celular ?? '',
            'nome' => $cliente?->cliente_nome ?? '',
            'enderecoEntrega' => (string) ($pedido->pedido_endereco_entrega ?? ''),
            'enderecoRua' => '',
            'enderecoNumero' => '',
            'enderecoBairro' => '',
            'enderecoCidade' => '',
            'enderecoUf' => '',
            'enderecoCep' => '',
            'semCliente' => $pedido->pedido_cliente_id === null,
            'requerEndereco' => (bool) $pedido->opcaoEntrega?->opcaoentrega_requer_endereco,
        ];

        $this->entregaPagamentoData = [
            'opcaoEntregaId' => $pedido->pedido_opcaoentrega_id,
            'pagamentos' => $pedido->pagamentosCombinados->map(fn (PagamentosPedido $p): array => [
                'opcaoPagamentoId' => $p->pg_pedido_opcaopagamento_id,
                'valor' => number_format((float) $p->pg_pedido_valor, 2, ',', '.'),
                'trocoPara' => $p->pg_pedido_valor_troco_para !== null ? number_format((float) $p->pg_pedido_valor_troco_para, 2, ',', '.') : null,
                'pago' => $p->pg_pedido_pago,
                'pagoInfo' => $p->pg_pedido_pago ? $this->descreverConfirmacao($p) : null,
            ])->all(),
            'fiado' => (bool) $pedido->pedido_fiado,
        ];

        $this->estadoSalvo = $this->impressaoDoFormulario();
    }

    /**
     * Mesmo shape que PedidoProdutoSelector::carregarItensDB() — a section de
     * Carrinho no topo desta página (acima do Cliente, espelhando o
     * AttendOrder do razelfood) reaproveita o partial de linha de item, que
     * espera produto_nome/produto_foto/categoria_nome/id já resolvidos.
     */
    private function carregarItensDoBanco(int $pedidoId): array
    {
        return ItensPedido::where('item_pedido_pedido_id', $pedidoId)
            ->where('item_pedido_status', 'INSERIDO')
            ->with(['produto.categoria', 'adicionaisItemPedido.adicional'])
            ->get()
            ->map(fn (ItensPedido $item): array => [
                'id' => $item->id,
                'produto_id' => $item->item_pedido_produto_id,
                'produto_nome' => $item->nomeProduto(),
                'categoria_nome' => $item->produto?->categoria?->categoria_nome ?? '',
                'produto_foto' => $item->produto?->getImagemUrl(),
                'sabores_linhas' => $item->linhasSabores(),
                'respostas' => $item->item_pedido_respostas,
                'respostas_linhas' => $item->linhasRespostas(),
                'cliente_nome' => null,
                'quantidade' => (float) $item->item_pedido_quantidade,
                'valor_unitario' => (float) $item->item_pedido_valor_unitario,
                'desconto_unit' => $item->item_pedido_quantidade > 0
                    ? round((float) $item->item_pedido_desconto / (float) $item->item_pedido_quantidade, 4)
                    : 0,
                'desconto' => $item->descontoTotal(),
                'valor' => (float) $item->item_pedido_valor,
                'adicionais_valor' => (float) $item->item_pedido_valor_adicionais,
                'observacao' => $item->item_pedido_observacao ?? '',
                'promocao_id' => $item->item_pedido_promocao_id,
                'cortesia' => (bool) $item->item_pedido_cortesia,
                'adicionais' => $item->adicionaisItemPedido->map(fn (AdicionaisItemPedido $aip): array => [
                    'id' => $aip->aip_adicional_id,
                    'nome' => $aip->adicional?->adicional_nome ?? '—',
                    'valor' => (float) $aip->aip_valor_unitario,
                ])->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * Repasses do carrinho no topo da página pro PedidoProdutoSelector, que
     * continua sendo o dono de verdade do estado/regra de negócio dos itens
     * (sabores, adicionais, promoção, estoque). Mesma ideia do AttendOrder do
     * razelfood, mas lá o Page é quem guarda o carrinho — aqui só repassamos
     * pro componente-filho via evento nomeado, mantendo o desenho já
     * existente de "componentes burros conversam só por evento".
     */
    public function incrementarQtd(string $itemId): void
    {
        $this->dispatch('pedido-incrementar-item', itemId: $itemId)->to(PedidoProdutoSelector::class);
    }

    public function decrementarQtd(string $itemId): void
    {
        $this->dispatch('pedido-decrementar-item', itemId: $itemId)->to(PedidoProdutoSelector::class);
    }

    public function removerItem(string $itemId): void
    {
        $this->dispatch('pedido-remover-item', itemId: $itemId)->to(PedidoProdutoSelector::class);
    }

    public function abrirEditModal(string $itemId): void
    {
        $this->dispatch('pedido-abrir-edicao-item', itemId: $itemId)->to(PedidoProdutoSelector::class);
    }

    #[On('itens-pedido-atualizados')]
    public function onItensAtualizados(array $itens): void
    {
        $this->itensCarrinho = $itens;
        unset($this->resumoTotais);
    }

    #[On('pedido-cliente-atualizado')]
    public function onClienteAtualizado(array $dados): void
    {
        $this->clienteData = $dados;
    }

    #[On('pedido-entrega-pagamento-atualizado')]
    public function onEntregaPagamentoAtualizado(array $dados): void
    {
        $this->entregaPagamentoData = $dados;
        unset($this->resumoTotais);
    }

    /**
     * Como o pedido é atendido: mesa (sessão de mesa), delivery (a opção de
     * entrega escolhida exige endereço) ou retirada. Segue a opção escolhida
     * na tela, antes mesmo de salvar.
     */
    #[Computed]
    public function tipoAtendimento(): TipoAtendimentoEnum
    {
        if ($this->pedidoId && Pedido::whereKey($this->pedidoId)->whereNotNull('pedido_sessao_mesa_id')->exists()) {
            return TipoAtendimentoEnum::MESA;
        }

        $opcaoId = $this->entregaPagamentoData['opcaoEntregaId'] ?? null;

        return $opcaoId && OpcoesEntregas::find($opcaoId)?->opcaoentrega_requer_endereco
            ? TipoAtendimentoEnum::DELIVERY
            : TipoAtendimentoEnum::RETIRADA;
    }

    /**
     * Fonte única do resumo financeiro exibido na tela — itens (bruto),
     * desconto, frete e total, via TotaisPedido::paraItens(). Nunca confia no
     * valor cru salvo no carrinho: recalcula a partir das linhas atuais.
     *
     * @return array{itens: float, desconto: float, frete: float, total: float}
     */
    #[Computed]
    public function resumoTotais(): array
    {
        $opcao = $this->entregaPagamentoData['opcaoEntregaId'] ?? null
            ? OpcoesEntregas::find($this->entregaPagamentoData['opcaoEntregaId'])
            : null;

        $linhas = collect($this->itensCarrinho)->map(fn (array $item): ItensPedido => new ItensPedido([
            'item_pedido_valor' => $item['valor'] ?? 0,
            'item_pedido_desconto' => $item['desconto'] ?? 0,
        ]));

        // Pedido novo com Desconto no Pedido (ex.: 5%): prévia como uma linha
        // sintética, como a do cupom. Em edição ele já está rateado nas linhas.
        $previaDesconto = $this->previaDescontoPedido()['total'];

        if ($previaDesconto > 0) {
            $linhas->push(new ItensPedido([
                'item_pedido_valor' => -$previaDesconto,
                'item_pedido_desconto' => 0,
                'item_pedido_desconto_promo_pedido' => $previaDesconto,
            ]));
        }

        // Pedido novo com cupom: prévia do desconto como uma linha sintética (o
        // líquido cai e o desconto sobe pelo mesmo valor). Em edição o cupom já
        // está rateado nas linhas gravadas.
        $previaCupom = $this->previaDescontoCupom();

        if ($previaCupom > 0) {
            $linhas->push(new ItensPedido([
                'item_pedido_valor' => -$previaCupom,
                'item_pedido_desconto' => 0,
                'item_pedido_desconto_cupom' => $previaCupom,
            ]));
        }

        return TotaisPedido::paraItens($linhas, $opcao);
    }

    private function previaDescontoCupom(): float
    {
        if ($this->pedidoId !== null || $this->cupomId === null) {
            return 0.0;
        }

        $cupom = Cupom::find($this->cupomId);

        return $cupom
            ? app(CupomService::class)->calcularDesconto($cupom, $this->baseDoCupomNaPrevia())
            : 0.0;
    }

    /** Base do cupom no pedido novo: com "acumula", o que sobra depois do Desconto no Pedido. */
    private function baseDoCupomNaPrevia(): float
    {
        $soma = round((float) collect($this->itensCarrinho)->sum('valor'), 2);
        $previa = $this->previaDescontoPedido(semCupom: true);

        return app(PromocaoDescontoPedidoService::class)->baseParaCupom($previa['promocao'], $soma, $previa['total']);
    }

    /**
     * Desconto no Pedido previsto para o pedido novo. A forma de pagamento
     * não entra aqui (o total mostrado já tem o desconto); o salvar confere a
     * forma e pede confirmação para seguir sem ele.
     *
     * @return array{promocao: ?PromocaoDescontoPedido, total: float}
     */
    public function previaDescontoPedido(bool $semCupom = false): array
    {
        if ($this->pedidoId !== null || $this->itensCarrinho === []) {
            return ['promocao' => null, 'total' => 0.0];
        }

        $previa = app(PromocaoDescontoPedidoService::class)->previa(
            CanalPromocaoDescontoEnum::ATENDENTE,
            filled($this->entregaPagamentoData['opcaoEntregaId'] ?? null) ? (int) $this->entregaPagamentoData['opcaoEntregaId'] : null,
            $this->descontoPedidoPelaForma ? $this->formasDePagamentoEscolhidas() : null,
            $this->linhasDescontoDaPrevia(),
            ! $semCupom && $this->cupomId !== null,
        );

        return ['promocao' => $previa['promocao'], 'total' => $previa['total']];
    }

    /**
     * Linhas da prévia (pedido novo) no formato do PromocaoDescontoPedidoService.
     *
     * @return array<int|string, array{base: float, produtos: list<int>, em_promocao: bool}>
     */
    private function linhasDescontoDaPrevia(): array
    {
        $linhas = [];

        foreach ($this->itensCarrinho as $chave => $item) {
            $linha = PromocaoDescontoPedidoService::linhaDoItem(new ItensPedido([
                'item_pedido_produto_id' => $item['produto_id'] ?? null,
                'item_pedido_quantidade' => $item['quantidade'] ?? 1,
                'item_pedido_valor' => $item['valor'] ?? 0,
                'item_pedido_desconto' => round((float) ($item['desconto'] ?? 0) - (float) ($item['desconto_combo'] ?? 0), 2),
                'item_pedido_desconto_combo' => $item['desconto_combo'] ?? 0,
                'item_pedido_promocao_id' => $item['promocao_id'] ?? null,
                'item_pedido_promocao_adicional_regra_id' => $item['promocao_adicional_regra_id'] ?? null,
                'item_pedido_sabores' => $item['sabores'] ?? null,
                'item_pedido_cortesia' => (bool) ($item['cortesia'] ?? false),
            ]));

            if ($linha === null) {
                continue;
            }

            // Brinde da Promoção Adicional escolhido na prévia.
            if (! empty($item['oferta_id'])) {
                $linha['em_promocao'] = true;
            }

            $linhas[$chave] = $linha;
        }

        return $linhas;
    }

    /**
     * O Desconto no Pedido não vale para a forma de pagamento (ou fiado) ou
     * para a opção de entrega escolhidas: no pedido novo, o da prévia; na
     * edição, o vinculado ao pedido (só enquanto ainda tem valor nas linhas).
     *
     * @return array{nome: string, motivo: string, valor: float}|null
     */
    private function descontoPedidoForaDasRegras(): ?array
    {
        $fiado = (bool) ($this->entregaPagamentoData['fiado'] ?? false);
        $formas = $this->formasDePagamentoEscolhidas();
        $entrega = filled($this->entregaPagamentoData['opcaoEntregaId'] ?? null) ? (int) $this->entregaPagamentoData['opcaoEntregaId'] : null;

        if ($this->pedidoId === null) {
            $previa = $this->previaDescontoPedido();
            $promocao = $previa['promocao'];
            $valor = $previa['total'];
        } else {
            $pedido = Pedido::find($this->pedidoId);
            $promocao = $pedido?->pedido_promocao_desconto_id
                ? PromocaoDescontoPedido::withTrashed()->with('opcoesPagamento')->find($pedido->pedido_promocao_desconto_id)
                : null;
            $valor = (float) ($pedido?->pedido_valor_desconto_promocao ?? 0);
        }

        if (! $promocao || $valor <= 0) {
            return null;
        }

        if (! $promocao->pagamentoAceito($formas)) {
            return [
                'nome' => $promocao->pdp_nome,
                'motivo' => $fiado ? 'não vale para pedido fiado / a prazo' : 'só vale para pagamento em '.$promocao->textoPagamentos(),
                'valor' => $valor,
            ];
        }

        if (! $promocao->valeNaEntrega($entrega)) {
            return ['nome' => $promocao->pdp_nome, 'motivo' => 'não vale para esta opção de entrega', 'valor' => $valor];
        }

        return null;
    }

    /**
     * Linha do Desconto no Pedido no resumo financeiro (dentro de "Desconto"):
     * a prévia no pedido novo, o gravado na edição.
     *
     * @return array{nome: string, valor: float, aviso: ?string}|null
     */
    #[Computed]
    public function descontoPedidoNoResumo(): ?array
    {
        if ($this->pedidoId === null) {
            $previa = $this->previaDescontoPedido();
            $promocao = $previa['promocao'];
            $valor = $previa['total'];
        } else {
            $pedido = Pedido::with('promocaoDesconto.opcoesPagamento')->find($this->pedidoId);
            $promocao = $pedido?->promocaoDesconto;
            $valor = (float) ($pedido?->pedido_valor_desconto_promocao ?? 0);
        }

        if (! $promocao || $valor <= 0) {
            return null;
        }

        return [
            'nome' => $promocao->pdp_nome,
            'valor' => $valor,
            'aviso' => $promocao->restringePagamento() ? 'Vale só para pagamento em '.$promocao->textoPagamentos().'.' : null,
        ];
    }

    /**
     * Formas de pagamento escolhidas na tela; fiado = nenhuma.
     *
     * @return list<int>
     */
    private function formasDePagamentoEscolhidas(): array
    {
        if ($this->entregaPagamentoData['fiado'] ?? false) {
            return [];
        }

        return collect($this->entregaPagamentoData['pagamentos'] ?? [])
            ->pluck('opcaoPagamentoId')->filter()->map(fn ($id): int => (int) $id)->values()->all();
    }

    /** Confirmação: o pedido segue sem o Desconto no Pedido e o salvar é refeito. */
    public function confirmarSemDescontoPedidoAction(): Action
    {
        return Action::make('confirmarSemDescontoPedido')
            ->modalHeading('Desconto no pedido')
            ->modalIcon(Heroicon::OutlinedExclamationTriangle)
            ->modalIconColor('warning')
            ->modalDescription(fn (array $arguments): string => sprintf(
                'O desconto "%s" (R$ %s) %s. O total será recalculado sem ele. Deseja prosseguir?',
                $arguments['nome'] ?? '',
                number_format((float) ($arguments['valor'] ?? 0), 2, ',', '.'),
                $arguments['motivo'] ?? '',
            ))
            ->modalWidth('md')
            ->modalSubmitActionLabel('Prosseguir sem o desconto')
            ->modalCancelActionLabel('Voltar e trocar')
            ->color('warning')
            ->action(function (array $arguments): void {
                $this->tirarDescontoPedido();

                ($arguments['depois'] ?? 'save') === 'salvarECobrar' ? $this->salvarECobrar() : $this->save();
            });
    }

    /** Tira o Desconto no Pedido: da prévia (pedido novo) ou do pedido gravado (edição). */
    private function tirarDescontoPedido(): void
    {
        if ($this->pedidoId === null) {
            $this->descontoPedidoPelaForma = true;
            unset($this->resumoTotais, $this->totalPreview, $this->descontoPedidoNoResumo);
            $this->ajustarPagamentosAoTotal();

            return;
        }

        DB::transaction(function (): void {
            $pedido = Pedido::whereKey($this->pedidoId)->lockForUpdate()->firstOrFail();
            app(PromocaoDescontoPedidoService::class)->vincular($pedido, null);
            app(TotaisPedidoService::class)->recalcular($pedido, inclusiveRascunho: true);
        });

        $this->aposMudarCortesia();
        $this->ajustarPagamentosAoTotal();
    }

    /** Cupom editável: pedido novo, ou em edição ainda sem venda e fora do modo leitura. */
    #[Computed]
    public function podeAlterarCupom(): bool
    {
        if ($this->somenteLeitura) {
            return false;
        }

        if ($this->pedidoId === null) {
            return true;
        }

        return ! ItensPedido::where('item_pedido_pedido_id', $this->pedidoId)->whereNotNull('item_pedido_venda_id')->exists()
            && Pedido::whereKey($this->pedidoId)->whereNull('pedido_venda_id')->exists();
    }

    public function aplicarCupom(): void
    {
        if (! $this->podeAlterarCupom || blank($this->cupomCodigo)) {
            return;
        }

        $cliente = filled($this->clienteData['clienteId'] ?? null) ? Cliente::find($this->clienteData['clienteId']) : null;

        try {
            if ($this->pedidoId === null) {
                $resultado = app(CupomService::class)->validar($this->cupomCodigo, $this->baseDoCupomNaPrevia(), $cliente);

                // "Vale o maior": cupom menor que o Desconto no Pedido é recusado.
                $previa = $this->previaDescontoPedido(semCupom: true);
                app(PromocaoDescontoPedidoService::class)->exigirCupomMaior($previa['promocao'], $previa['total'], $resultado['valor_desconto']);

                $this->cupomId = $resultado['cupom']->id;
                $this->cupomCodigo = $resultado['cupom']->cupom_codigo;
            } else {
                $this->cupomId = $this->aplicarCupomNoPedidoGravado($cliente);
            }
        } catch (CupomInvalidoException $e) {
            $this->notificarErro($e->getMessage(), titulo: 'Cupom não aplicado');

            return;
        }

        unset($this->resumoTotais, $this->descontoPedidoNoResumo);
        Notification::make()->title('Cupom aplicado')->success()->send();
    }

    public function removerCupom(): void
    {
        if (! $this->podeAlterarCupom) {
            return;
        }

        if ($this->pedidoId !== null && $this->cupomId !== null) {
            try {
                DB::transaction(function (): void {
                    $pedido = Pedido::findOrFail($this->pedidoId);
                    app(CupomPedidoService::class)->remover($pedido);
                    app(TotaisPedidoService::class)->recalcular($pedido, inclusiveRascunho: true);
                });
            } catch (CupomInvalidoException $e) {
                $this->notificarErro($e->getMessage(), titulo: 'Cupom não removido');

                return;
            }

            $this->aposMudarCortesia();
        }

        $this->cupomId = null;
        $this->cupomCodigo = '';
        unset($this->resumoTotais);
    }

    /**
     * Valida e grava o cupom num pedido existente, refazendo o rateio e os totais.
     *
     * @throws CupomInvalidoException
     */
    private function aplicarCupomNoPedidoGravado(?Cliente $cliente): int
    {
        $cupomId = DB::transaction(function () use ($cliente): int {
            $pedido = Pedido::findOrFail($this->pedidoId);

            $cupom = Cupom::where('cupom_codigo', Cupom::normalizarCodigo($this->cupomCodigo))->first()
                ?? throw new CupomInvalidoException('Cupom não encontrado.');

            // A base é o valor dos itens antes do cupom e do Desconto no Pedido;
            // com "acumula", o cupom incide sobre o que sobra do automático.
            $soma = round((float) ItensPedido::where('item_pedido_pedido_id', $pedido->id)->where('item_pedido_status', 'INSERIDO')
                ->selectRaw('COALESCE(SUM(item_pedido_valor + item_pedido_desconto_cupom + item_pedido_desconto_promo_pedido), 0) as base')->value('base'), 2);
            $servicoDesconto = app(PromocaoDescontoPedidoService::class);
            $promocaoDesconto = $pedido->promocaoDesconto()->with('opcoesPagamento')->first();
            $automatico = $servicoDesconto->descontoSemCupom($pedido);
            $base = $servicoDesconto->baseParaCupom($promocaoDesconto, $soma, $automatico);

            $servicoDesconto->exigirCupomMaior($promocaoDesconto, $automatico, app(CupomService::class)->calcularDesconto($cupom, $base));

            // Trocar por outro cupom: o pedido atual não pode contar contra o limite do novo.
            app(CupomService::class)->consumir($cupom, $base, $cliente, ignorarPedidoId: $pedido->id);
            app(CupomPedidoService::class)->aplicar($pedido, $cupom);
            app(TotaisPedidoService::class)->recalcular($pedido, inclusiveRascunho: true);

            return $cupom->id;
        });

        $this->cupomCodigo = Cupom::find($cupomId)->cupom_codigo;
        $this->aposMudarCortesia();

        return $cupomId;
    }

    /**
     * Em edição: a soma das formas de pagamento da tela não bate com o total
     * atual do pedido (ex.: itens incluídos depois de combinado o pagamento).
     */
    #[Computed]
    public function pagamentoDivergente(): bool
    {
        if (! $this->pedidoId || $this->somenteLeitura || ($this->entregaPagamentoData['fiado'] ?? false)) {
            return false;
        }

        $soma = collect($this->entregaPagamentoData['pagamentos'] ?? [])
            ->sum(fn (array $p): float => $this->parseValor($p['valor'] ?? '0'));

        return abs($soma - $this->totalPreview) > 0.01;
    }

    #[Computed]
    public function totalPreview(): float
    {
        return $this->resumoTotais()['total'];
    }

    /**
     * Valida e grava o pedido (cria ou atualiza), sem notificar nem redirecionar.
     * Devolve o pedido persistido ou null quando algo impediu (a notificação de
     * erro já foi enviada). Em pedido novo grava $pedidoId no componente: uma
     * segunda chamada (duplo clique) trata o pedido como edição e não duplica.
     */
    private function persistir(): ?Pedido
    {
        if ($this->somenteLeitura) {
            return null;
        }

        if (empty($this->itensCarrinho)) {
            $this->notificarErro('Adicione ao menos um item ao pedido.');

            return null;
        }

        $semCliente = (bool) ($this->clienteData['semCliente'] ?? false);
        $temClienteJaVinculado = filled($this->clienteData['clienteId'] ?? null);

        // Telefone só é obrigatório pra ACHAR/CRIAR um cliente novo — um cliente já
        // vinculado (selecionado na busca, ou já era o cliente do pedido em edição)
        // pode não ter celular cadastrado; exigimos só o nome nesse caso.
        if (! $semCliente && blank($this->clienteData['nome'] ?? null)) {
            $this->notificarErro('Informe o nome do cliente, ou marque "Pedido sem cliente".');

            return null;
        }

        if (! $semCliente && ! $temClienteJaVinculado && blank($this->clienteData['celular'] ?? null)) {
            $this->notificarErro('Informe o telefone do cliente (ou busque um já cadastrado), ou marque "Pedido sem cliente".');

            return null;
        }

        if (! $semCliente && ! $temClienteJaVinculado && Telefone::canonico($this->clienteData['celular'] ?? null) === null) {
            $this->notificarErro('Telefone do cliente incompleto ou inválido: informe DDD + número, ex.: (62) 99999-9999.');

            return null;
        }

        // Fiado / a prazo: sem forma de pagamento agora; o limite de crédito do
        // cliente é conferido dentro da transação, depois de resolvido o cliente.
        $fiado = (bool) ($this->entregaPagamentoData['fiado'] ?? false);
        $pagamentos = $fiado ? [] : ($this->entregaPagamentoData['pagamentos'] ?? []);

        if ($fiado && $semCliente) {
            $this->notificarErro('Pedido fiado / a prazo exige um cliente cadastrado — desmarque "Pedido sem cliente".');

            return null;
        }

        if ($fiado && $this->pedidoId && PagamentosPedido::where('pg_pedido_pedido_id', $this->pedidoId)->where('pg_pedido_pago', true)->exists()) {
            $this->notificarErro('Este pedido já tem pagamento efetuado. Desmarque o "Pagamento já efetuado" antes de mudar para fiado.');

            return null;
        }

        if (! $fiado && (empty($pagamentos) || collect($pagamentos)->contains(fn (array $p): bool => blank($p['opcaoPagamentoId'] ?? null) || blank($p['valor'] ?? null)))) {
            $this->notificarErro('Escolha ao menos uma forma de pagamento e informe o valor de cada uma.');

            return null;
        }

        $total = $this->totalPreview;
        $somaPagamentos = collect($pagamentos)->sum(fn (array $p): float => $this->parseValor($p['valor']));
        if (! $fiado && abs($somaPagamentos - $total) > 0.01) {
            $this->notificarErro(sprintf(
                'A soma das formas de pagamento (R$ %s) precisa bater com o total do pedido (R$ %s).',
                number_format($somaPagamentos, 2, ',', '.'),
                number_format($total, 2, ',', '.'),
            ));

            return null;
        }

        $opcaoEntrega = ($this->entregaPagamentoData['opcaoEntregaId'] ?? null)
            ? OpcoesEntregas::find($this->entregaPagamentoData['opcaoEntregaId'])
            : null;

        if ($opcaoEntrega?->opcaoentrega_requer_endereco) {
            if ($this->enderecoEmTextoLivre() && blank($this->clienteData['enderecoEntrega'])) {
                $this->notificarErro('Esta opção de entrega exige o endereço de entrega preenchido.');

                return null;
            }

            if (! $this->enderecoEmTextoLivre()
                && (blank($this->clienteData['enderecoRua'] ?? null) || blank($this->clienteData['enderecoBairro'] ?? null))) {
                $this->notificarErro('Esta opção de entrega exige rua e bairro preenchidos.');

                return null;
            }
        }

        // Oferta de promoção que só vale para algumas opções de entrega (ex.:
        // delivery/retirada): a opção só é gravada aqui, depois dos itens.
        $foraDaEntrega = $this->pedidoId
            ? app(PromocaoAdicionalService::class)->campanhasForaDaEntrega(
                $this->pedidoId,
                $opcaoEntrega?->id,
                Pedido::whereKey($this->pedidoId)->whereNotNull('pedido_sessao_mesa_id')->exists(),
            )
            : PromocaoAdicional::whereIn('id', $this->campanhasAdicionaisDaPrevia())
                ->get()
                ->filter(fn (PromocaoAdicional $promocao) => $promocao->restringeEntrega()
                    && ($opcaoEntrega === null || ! $promocao->entregaPermitida($opcaoEntrega->id)))
                ->pluck('promoad_nome')
                ->values()
                ->all();

        // Relâmpago restrita a delivery/retirada: itens gravados (edição) ou da
        // prévia (pedido novo, que já vem com o preço da relâmpago).
        $foraDaEntrega = [...$foraDaEntrega, ...app(PromocaoRelampagoService::class)->promocoesForaDaEntrega(
            $this->pedidoId
                ? ItensPedido::where('item_pedido_pedido_id', $this->pedidoId)->where('item_pedido_status', 'INSERIDO')->pluck('item_pedido_promocao_id')
                : collect($this->itensCarrinho)->pluck('promocao_id'),
            $opcaoEntrega?->id,
            $this->pedidoId !== null && Pedido::whereKey($this->pedidoId)->whereNotNull('pedido_sessao_mesa_id')->exists(),
        )];

        if ($foraDaEntrega !== []) {
            $this->notificarErro('A promoção "'.implode('", "', $foraDaEntrega).'" não vale para esta opção de entrega. Remova o item da promoção ou mude a opção de entrega.', titulo: 'Promoção');

            return null;
        }

        if (! $this->pedidoId && ($limite = $this->limiteDaRelampagoExcedido()) !== null) {
            $this->notificarErro($limite, titulo: 'Promoção');

            return null;
        }

        if (! $this->pedidoId && ($encerrada = $this->precoDeGatilhoEncerrado()) !== null) {
            $this->notificarErro($encerrada, titulo: 'Promoção');

            return null;
        }

        // Relâmpago que só vale para algumas formas de pagamento (ex.: Pix ou
        // Dinheiro): o atendente confirma que os itens voltam ao preço normal.
        if (($foraDoPagamento = $this->relampagoForaDoPagamento()) !== null) {
            $this->mountAction('confirmarPrecoNormalRelampago', $foraDoPagamento + ['depois' => $this->salvarOrigem]);

            return null;
        }

        // Desconto no Pedido que não vale para a forma de pagamento ou a
        // entrega escolhidas: o atendente confirma seguir sem ele.
        if (($descontoFora = $this->descontoPedidoForaDasRegras()) !== null) {
            $this->mountAction('confirmarSemDescontoPedido', $descontoFora + ['depois' => $this->salvarOrigem]);

            return null;
        }

        $bloqueios = $this->verificarEstoque();
        if ($bloqueios !== []) {
            $this->notificarErro(implode(' | ', $bloqueios), titulo: 'Estoque insuficiente');

            return null;
        }

        try {
            DB::transaction(function () use ($semCliente, $opcaoEntrega, $pagamentos, $fiado, $total): void {
                $clienteId = $semCliente ? null : $this->resolverCliente();

                if ($fiado) {
                    app(FiadoPedidoService::class)->exigirCredito(Cliente::find($clienteId), $total);
                }

                $pedido = $this->pedidoId ? Pedido::findOrFail($this->pedidoId) : new Pedido;

                $souNovo = ! $pedido->exists;

                $dadosPedido = [
                    'pedido_cliente_id' => $clienteId,
                    'pedido_opcaoentrega_id' => $opcaoEntrega?->id,
                    'pedido_observacao_pagamento' => $this->observacao !== '' ? $this->observacao : null,
                    'pedido_fiado' => $fiado,
                ];

                if (! $this->enderecoEmTextoLivre()) {
                    $dadosPedido['pedido_endereco_entrega'] = $this->montarEnderecoSnapshot();
                } elseif ($this->enderecoEntregaAlterado()) {
                    $dadosPedido['pedido_endereco_entrega'] = filled($this->clienteData['enderecoEntrega'])
                        ? trim((string) $this->clienteData['enderecoEntrega'])
                        : null;
                }

                if ($souNovo) {
                    // ABERTO, não INICIADO: um pedido montado aqui pelo atendente já está
                    // confirmado por definição. INICIADO é o estado "aguardando confirmação
                    // da loja" do cardápio público (ver ConfirmacoesPedidos) — pedidos nesse
                    // status ficam invisíveis pro resto do sistema (OperarVenda, dashboards,
                    // PDFController) e sujeitos ao cancelamento em massa de
                    // pedidos:zerar-iniciados.
                    $dadosPedido['pedido_status'] = 'ABERTO';
                    $dadosPedido['pedido_usuario_garcom_id'] = Auth::id();
                    $dadosPedido['pedido_origem'] = PedidoOrigemEnum::ATENDENTE;
                } else {
                    $dadosPedido['pedido_status'] = $this->statusSelecionado ?? $pedido->pedido_status;
                }

                $pedido->fill($dadosPedido);
                $pedido->save();

                $this->sincronizarItens($pedido, $souNovo);

                if ($souNovo) {
                    // Antes do cupom: ele incide sobre o líquido do combo.
                    app(PromocaoComboService::class)->reaplicar($pedido);

                    // Desconto no Pedido pelas formas de pagamento escolhidas
                    // (a forma que não vale já foi confirmada pelo atendente).
                    app(PromocaoDescontoPedidoService::class)->vincularPorRegras($pedido, $this->formasDePagamentoEscolhidas());
                }

                if ($souNovo && $this->cupomId !== null) {
                    $cupom = Cupom::findOrFail($this->cupomId);
                    $base = $this->baseDoCupomNaPrevia();

                    app(CupomService::class)->consumir($cupom, $base, $clienteId ? Cliente::find($clienteId) : null);
                    app(CupomPedidoService::class)->aplicar($pedido, $cupom);
                }

                if ($souNovo) {
                    $linhas = ItensPedido::where('item_pedido_pedido_id', $pedido->id)
                        ->where('item_pedido_status', 'INSERIDO')
                        ->get();

                    $totais = TotaisPedido::paraItens($linhas, $opcaoEntrega);

                    $pedido->update([
                        'pedido_valor_itens' => $totais['itens'],
                        'pedido_valor_desconto' => $totais['desconto'],
                        'pedido_valor_frete' => $totais['frete'],
                        'pedido_valor_total' => $totais['total'],
                    ]);
                } else {
                    app(TotaisPedidoService::class)->recalcular($pedido);
                }

                $this->sincronizarPagamentos($pedido, $pagamentos);

                if ($fiado) {
                    $pedido->update(['pedido_descricao_pagamento' => FiadoPedidoService::DESCRICAO]);
                }

                $this->pedidoId = $pedido->id;
            });
        } catch (CupomInvalidoException $e) {
            $this->notificarErro($e->getMessage(), titulo: 'Cupom não aplicado');

            return null;
        } catch (FiadoNaoPermitidoException $e) {
            $this->notificarErro($e->getMessage(), titulo: 'Fiado / a prazo');

            return null;
        } catch (PromocaoIndisponivelException $e) {
            // Saldo da relâmpago acabou entre a prévia e o save: nada foi gravado.
            $this->notificarErro($e->getMessage().' Remova o item e lance de novo para cobrar o preço normal.', titulo: 'Promoção');

            return null;
        }

        $pedido = Pedido::findOrFail($this->pedidoId);

        if ($this->avisosOfertas !== []) {
            Notification::make()
                ->title('Oferta da promoção não aplicada')
                ->body(implode(' ', array_unique($this->avisosOfertas)))
                ->warning()
                ->persistent()
                ->send();
            $this->avisosOfertas = [];
        }

        // Pedido novo gravado sem sair da tela (Salvar e cobrar): o carrinho passa a
        // refletir as linhas do banco e o formulário vira o estado salvo.
        $this->itensCarrinho = $this->carregarItensDoBanco($pedido->id);
        $this->descontoPedidoPelaForma = false;
        $this->statusSelecionado = $pedido->pedido_status;
        $this->enderecoEntregaCarregado = $pedido->pedido_endereco_entrega;
        $this->estadoSalvo = $this->impressaoDoFormulario();
        unset($this->resumoTotais, $this->totalPreview);

        return $pedido;
    }

    public function save(): void
    {
        $this->salvarOrigem = 'save';

        if (! $this->persistir()) {
            return;
        }

        // A mensagem final vai junto para a tela em branco (modal com o link de acompanhamento).
        session()->flash('atender_pedido_mensagem_final', [
            'pedido_id' => $this->pedidoId,
            'mensagem' => $this->mensagemDoPedidoSalvo(),
        ]);

        // Salvou, a tela volta em branco para o próximo atendimento — o
        // balcão lança um pedido atrás do outro. O link da notificação reabre
        // o que acabou de ser salvo (ex.: para cobrar na maquininha).
        Notification::make()
            ->title("Pedido #{$this->pedidoId} salvo")
            ->success()
            ->actions([
                Action::make('abrirPedido')
                    ->label('Abrir pedido')
                    ->url(static::getUrl(['pedido' => $this->pedidoId])),
            ])
            ->send();

        $this->redirect(static::getUrl());
    }

    public function fecharMensagemFinal(): void
    {
        $this->mensagemFinal = null;
    }

    /**
     * Para o cliente conferir antes de confirmar (pedido gravado leva número
     * e link de acompanhamento). Acompanha a tela: itens, entrega, pagamento.
     */
    #[Computed]
    public function mensagemConfirmacao(): string
    {
        return MensagemPedidoWhatsapp::confirmacao($this->dadosDaMensagem() + [
            'totais' => $this->resumoTotais,
            'pedido_id' => $this->pedidoId,
            'link' => $this->pedidoId ? Pedido::linkAcompanhamentoDoPedido($this->pedidoId) : null,
        ]);
    }

    /** Mensagem de pedido confirmado, com os totais gravados e o link de acompanhamento. */
    private function mensagemDoPedidoSalvo(): string
    {
        $pedido = Pedido::findOrFail($this->pedidoId);

        return MensagemPedidoWhatsapp::confirmado($this->dadosDaMensagem() + [
            'totais' => [
                'itens' => (float) $pedido->pedido_valor_itens,
                'desconto' => (float) $pedido->pedido_valor_desconto,
                'frete' => (float) $pedido->pedido_valor_frete,
                'total' => (float) $pedido->pedido_valor_total,
            ],
            'pedido_id' => $pedido->id,
            'link' => $pedido->linkAcompanhamento(),
        ]);
    }

    /**
     * Itens, entrega, endereço, pagamento e observação como estão na tela.
     *
     * @return array{itens: list<array<string, mixed>>, cliente: ?string, entrega: ?string, endereco: ?string, pagamento: ?string, observacao: ?string}
     */
    private function dadosDaMensagem(): array
    {
        $opcaoId = $this->entregaPagamentoData['opcaoEntregaId'] ?? null;
        $endereco = null;

        if ($this->tipoAtendimento === TipoAtendimentoEnum::DELIVERY) {
            $endereco = $this->enderecoEmTextoLivre()
                ? (filled($this->clienteData['enderecoEntrega']) ? trim((string) $this->clienteData['enderecoEntrega']) : null)
                : $this->montarEnderecoSnapshot();
        }

        return [
            'itens' => array_values($this->itensCarrinho),
            'cliente' => ($this->clienteData['semCliente'] ?? false) ? null : ($this->clienteData['nome'] ?? null),
            'entrega' => $opcaoId ? OpcoesEntregas::find($opcaoId)?->opcaoentrega_nome : null,
            'endereco' => $endereco,
            'pagamento' => $this->pagamentoParaMensagem(),
            'observacao' => $this->observacao !== '' ? $this->observacao : null,
        ];
    }

    /** "Dinheiro (troco para R$ 100,00)", "Pix R$ 50,00 + Crédito R$ 37,99" ou fiado. */
    private function pagamentoParaMensagem(): ?string
    {
        if ($this->entregaPagamentoData['fiado'] ?? false) {
            return FiadoPedidoService::DESCRICAO;
        }

        $pagamentos = collect($this->entregaPagamentoData['pagamentos'] ?? [])->filter(fn (array $p): bool => filled($p['opcaoPagamentoId'] ?? null));

        if ($pagamentos->isEmpty()) {
            return null;
        }

        $nomes = OpcoesPagamento::whereKey($pagamentos->pluck('opcaoPagamentoId')->all())->pluck('opcaopag_nome', 'id');
        $reais = fn (float $valor): string => 'R$ '.number_format($valor, 2, ',', '.');

        $descricoes = $pagamentos->map(function (array $p) use ($nomes, $reais, $pagamentos): string {
            $texto = (string) ($nomes[$p['opcaoPagamentoId']] ?? 'Pagamento');

            if ($pagamentos->count() > 1) {
                $texto .= ' '.$reais(PagamentosCombinadosService::valorDigitado($p['valor'] ?? null));
            }

            $troco = PagamentosCombinadosService::valorDigitado($p['trocoPara'] ?? null);

            if ($troco > 0) {
                $texto .= ' (troco para '.$reais($troco).')';
            }

            return ! empty($p['pago']) ? $texto.' (já pago)' : $texto;
        });

        return $descricoes->implode(' + ');
    }

    private function verificarEstoque(): array
    {
        $bloqueios = [];
        $estoque = app(EstoqueService::class);

        foreach (collect($this->itensCarrinho)->groupBy('produto_id') as $produtoId => $doGrupo) {
            $produto = Produto::find($produtoId);
            if (! $produto) {
                continue;
            }

            $qtdTotal = (float) collect($doGrupo)->sum('quantidade');
            $resultado = $estoque->checarDisponibilidade($produto, $qtdTotal);
            array_push($bloqueios, ...$resultado['bloqueios']);
        }

        return $bloqueios;
    }

    private function resolverCliente(): ?int
    {
        $nome = trim((string) ($this->clienteData['nome'] ?? ''));
        $clienteIdSelecionado = $this->clienteData['clienteId'] ?? null;

        // Cliente já identificado (por id, seja via busca manual ou já vinculado ao
        // pedido em edição): só atualiza o nome, nunca mexe no endereço do cadastro
        // — o endereço desta tela vira só o snapshot pedido_endereco_entrega.
        if ($clienteIdSelecionado) {
            $cliente = Cliente::find($clienteIdSelecionado);
            if ($cliente) {
                if ($nome !== '') {
                    $cliente->update(['cliente_nome' => $nome]);
                }

                return $cliente->id;
            }
        }

        if ($nome === '') {
            return null;
        }

        $cliente = app(ClienteResolverService::class)->resolverOuCriar([
            'nome' => $nome,
            'celular' => $this->clienteData['celular'] ?? null,
            'endereco' => $this->enderecoEmTextoLivre()
                ? $this->clienteData['enderecoEntrega']
                : ($this->clienteData['enderecoRua'] ?? null),
            'numero_endereco' => $this->clienteData['enderecoNumero'] ?? null,
            'bairro' => $this->clienteData['enderecoBairro'] ?? null,
            'cidade' => $this->clienteData['enderecoCidade'] ?? null,
            'uf_estado' => $this->clienteData['enderecoUf'] ?? null,
            'cep' => $this->clienteData['enderecoCep'] ?? null,
        ]);

        return $cliente->id;
    }

    private function montarEnderecoSnapshot(): ?string
    {
        $partes = array_filter([
            $this->clienteData['enderecoRua'] ?? null,
            $this->clienteData['enderecoNumero'] ?? null,
            $this->clienteData['enderecoBairro'] ?? null,
            $this->clienteData['enderecoCidade'] ?? null,
        ], fn ($v) => filled($v));

        return $partes !== [] ? implode(', ', $partes) : null;
    }

    /**
     * Pedido aberto para edição: o endereço é o texto livre do snapshot
     * (enderecoEntrega), não os campos estruturados do pedido novo.
     */
    private function enderecoEmTextoLivre(): bool
    {
        return array_key_exists('enderecoEntrega', $this->clienteData)
            && $this->clienteData['enderecoEntrega'] !== null;
    }

    private function enderecoEntregaAlterado(): bool
    {
        return trim((string) $this->clienteData['enderecoEntrega']) !== trim((string) $this->enderecoEntregaCarregado);
    }

    /**
     * Limite por pedido das relâmpagos da prévia (pedido novo), somando as
     * quantidades de cada promoção. Null = dentro do limite.
     */
    private function limiteDaRelampagoExcedido(): ?string
    {
        $porPromocao = collect($this->itensCarrinho)
            ->filter(fn (array $item) => ! empty($item['promocao_id']))
            ->groupBy('promocao_id');

        foreach ($porPromocao as $promocaoId => $itens) {
            if (! $promocao = PromocaoRelampago::find($promocaoId)) {
                continue;
            }

            try {
                app(PromocaoRelampagoService::class)->validarLimitePorPedido($promocao, (float) $itens->sum('quantidade'));
            } catch (PromocaoIndisponivelException $e) {
                return $e->getMessage();
            }
        }

        return null;
    }

    /**
     * Itens da relâmpago cuja promoção não aceita as formas de pagamento
     * escolhidas (ou fiado). Null quando não há o que confirmar.
     *
     * @return array{itens: list<string>, promocoes: list<string>, formas: string}|null
     */
    private function relampagoForaDoPagamento(): ?array
    {
        $itens = $this->itensDaRelampago();

        if ($itens->isEmpty()) {
            return null;
        }

        $fora = app(PromocaoRelampagoService::class)->promocoesForaDoPagamento(
            $itens->pluck('promocao_id'),
            collect($this->entregaPagamentoData['pagamentos'] ?? [])->pluck('opcaoPagamentoId'),
            (bool) ($this->entregaPagamentoData['fiado'] ?? false),
        );

        if ($fora->isEmpty()) {
            return null;
        }

        return [
            'itens' => $itens->whereIn('promocao_id', $fora->modelKeys())->pluck('nome')->unique()->values()->all(),
            'promocoes' => $fora->pluck('promocao_nome')->values()->all(),
            'formas' => $fora->map(fn (PromocaoRelampago $promocao) => $promocao->textoPagamentos())->unique()->implode('; '),
        ];
    }

    /**
     * Itens com preço da relâmpago: os gravados (edição) ou os da prévia (pedido novo).
     *
     * @return Collection<int, array{nome: string, promocao_id: int}>
     */
    private function itensDaRelampago(): Collection
    {
        if ($this->pedidoId) {
            return ItensPedido::with('produto')
                ->where('item_pedido_pedido_id', $this->pedidoId)
                ->where('item_pedido_status', 'INSERIDO')
                ->whereNotNull('item_pedido_promocao_id')
                ->get()
                ->map(fn (ItensPedido $item): array => [
                    'nome' => $item->ehMultiSabor() ? $item->descricaoSabores() : ($item->produto?->produto_descricao ?? 'item'),
                    'promocao_id' => (int) $item->item_pedido_promocao_id,
                ]);
        }

        return collect($this->itensCarrinho)
            ->filter(fn (array $item): bool => empty($item['oferta_id']) && ! empty($item['promocao_id']))
            ->map(fn (array $item): array => ['nome' => (string) ($item['produto_nome'] ?? 'item'), 'promocao_id' => (int) $item['promocao_id']])
            ->values();
    }

    /** Confirmação: os itens da relâmpago fora da forma de pagamento voltam ao preço normal e o salvar é refeito. */
    public function confirmarPrecoNormalRelampagoAction(): Action
    {
        return Action::make('confirmarPrecoNormalRelampago')
            ->modalHeading('Promoção relâmpago')
            ->modalIcon(Heroicon::OutlinedExclamationTriangle)
            ->modalIconColor('warning')
            ->modalDescription(fn (array $arguments): string => sprintf(
                '%s %s ao preço normal, porque a promoção "%s" só vale para pagamento em %s. Deseja prosseguir?',
                implode(', ', $arguments['itens'] ?? []),
                count($arguments['itens'] ?? []) > 1 ? 'voltarão' : 'voltará',
                implode('", "', $arguments['promocoes'] ?? []),
                $arguments['formas'] ?? '',
            ))
            ->modalWidth('md')
            ->modalSubmitActionLabel('Prosseguir com preço normal')
            ->modalCancelActionLabel('Voltar e trocar o pagamento')
            ->color('warning')
            ->action(function (array $arguments): void {
                $this->voltarRelampagoAoPrecoNormal();

                ($arguments['depois'] ?? 'save') === 'salvarECobrar' ? $this->salvarECobrar() : $this->save();
            });
    }

    /** Tira a relâmpago (e devolve o saldo, na edição) dos itens cuja promoção não aceita o pagamento escolhido. */
    private function voltarRelampagoAoPrecoNormal(): void
    {
        $servico = app(PromocaoRelampagoService::class);
        $fora = $servico->promocoesForaDoPagamento(
            $this->itensDaRelampago()->pluck('promocao_id'),
            collect($this->entregaPagamentoData['pagamentos'] ?? [])->pluck('opcaoPagamentoId'),
            (bool) ($this->entregaPagamentoData['fiado'] ?? false),
        )->modelKeys();

        if ($fora === []) {
            return;
        }

        if ($this->pedidoId) {
            ItensPedido::where('item_pedido_pedido_id', $this->pedidoId)
                ->where('item_pedido_status', 'INSERIDO')
                ->whereIn('item_pedido_promocao_id', $fora)
                ->get()
                ->each(fn (ItensPedido $item) => $servico->voltarAoPrecoNormal($item));

            app(TotaisPedidoService::class)->recalcular($this->pedidoId);
            $this->aposMudarCortesia();
            $this->ajustarPagamentosAoTotal();

            return;
        }

        $this->itensCarrinho = collect($this->itensCarrinho)->map(function (array $item) use ($servico, $fora): array {
            if (! empty($item['oferta_id']) || ! in_array((int) ($item['promocao_id'] ?? 0), $fora, true)) {
                return $item;
            }

            $novo = $servico->precoSemRelampago(
                (int) $item['produto_id'],
                (float) $item['quantidade'],
                collect($item['sabores'] ?? [])->pluck('produto_id')->filter()->map(fn ($id): int => (int) $id)->values()->all(),
                (float) ($item['adicionais_valor'] ?? 0),
            );

            return array_merge($item, [
                'valor_unitario' => $novo['item_pedido_valor_unitario'],
                'desconto_unit' => $novo['item_pedido_desconto_unitario'],
                'desconto' => $novo['item_pedido_desconto'],
                'valor' => $novo['item_pedido_valor'],
                'desconto_combo' => 0,
                'promocao_id' => null,
            ], $novo['item_pedido_sabores'] !== null ? ['sabores' => $novo['item_pedido_sabores']] : []);
        })->all();

        unset($this->resumoTotais, $this->totalPreview);
        $this->ajustarPagamentosAoTotal();
        // O seletor mostra a prévia: passa a exibir o preço normal também.
        $this->dispatch('pedido-previa-substituir', itens: $this->itensCarrinho)->to(PedidoProdutoSelector::class);
    }

    /**
     * Depois de mudar o total (itens de volta ao preço normal), a forma de
     * pagamento acompanha — mesma regra do EntregaPagamentoPicker: a última
     * linha ainda não paga absorve a diferença. Sem isso o save, refeito na
     * mesma requisição, recusaria a soma dos pagamentos.
     */
    private function ajustarPagamentosAoTotal(): void
    {
        $pagamentos = $this->entregaPagamentoData['pagamentos'] ?? [];

        if ($pagamentos === [] || ($this->entregaPagamentoData['fiado'] ?? false)) {
            return;
        }

        $ultimo = array_key_last($pagamentos);

        if (! empty($pagamentos[$ultimo]['pago'])) {
            return;
        }

        $outros = collect($pagamentos)->except($ultimo)->sum(fn (array $p): float => $this->parseValor($p['valor'] ?? '0'));
        $pagamentos[$ultimo]['valor'] = number_format(max(0, $this->totalPreview - $outros), 2, ',', '.');
        $this->entregaPagamentoData['pagamentos'] = $pagamentos;
    }

    /**
     * Campanhas de promoção adicional presentes na prévia: as das ofertas
     * escolhidas e as dos gatilhos lançados pelo preço da campanha.
     *
     * @return Collection<int, int>
     */
    private function campanhasAdicionaisDaPrevia(): Collection
    {
        $regrasDosGatilhos = collect($this->itensCarrinho)
            ->filter(fn (array $item) => empty($item['oferta_id']) && ! empty($item['promocao_adicional_regra_id']))
            ->pluck('promocao_adicional_regra_id')
            ->unique();

        $dosGatilhos = $regrasDosGatilhos->isEmpty()
            ? collect()
            : PromocaoAdicionalRegra::whereIn('id', $regrasDosGatilhos)->pluck('par_promocao_id');

        return collect($this->itensCarrinho)
            ->pluck('promocao_adicional_id')
            ->merge($dosGatilhos)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
    }

    /**
     * Gatilho da prévia lançado pelo preço da promoção adicional cuja campanha
     * não vale mais (encerrou, esgotou as ofertas ou mudou a regra) entre o
     * lançamento e o save: o pedido não é gravado com um preço que acabou.
     */
    private function precoDeGatilhoEncerrado(): ?string
    {
        $precificador = app(PrecificadorService::class);
        $precificador->esquecerPromocoes();

        foreach ($this->itensCarrinho as $item) {
            if (! empty($item['oferta_id']) || empty($item['promocao_adicional_regra_id'])) {
                continue;
            }

            $vigente = $precificador->regraAdicionalDoProduto((int) $item['produto_id']);

            if ($vigente?->id !== (int) $item['promocao_adicional_regra_id'] || $vigente->par_preco_gatilho_override === null) {
                $nome = PromocaoAdicionalRegra::with('promocao')->find($item['promocao_adicional_regra_id'])?->promocao?->promoad_nome ?? 'da promoção';

                return "O preço da promoção \"{$nome}\" não vale mais para {$item['produto_nome']}. Remova o item e lance de novo.";
            }
        }

        return null;
    }

    private function sincronizarItens(Pedido $pedido, bool $souNovo): void
    {
        if (! $souNovo) {
            // Em edição, o PedidoProdutoSelector já persiste cada ação direto no
            // banco (modo dual, ver docblock do componente) — só relemos depois.
            return;
        }

        $criados = [];

        foreach ($this->itensCarrinho as $item) {
            // Oferta da prévia (brotinho da promoção): gravada abaixo, ligada ao gatilho.
            if (! empty($item['oferta_id'])) {
                continue;
            }

            $itemModel = ItensPedido::create([
                'item_pedido_pedido_id' => $pedido->id,
                'item_pedido_produto_id' => $item['produto_id'],
                'item_pedido_quantidade' => $item['quantidade'],
                'item_pedido_valor_unitario' => $item['valor_unitario'],
                // A parte da Promoção Combo da prévia volta ao valor: reaplicar() a
                // refaz no banco, já com a opção de entrega do pedido.
                'item_pedido_valor' => round((float) $item['valor'] + (float) ($item['desconto_combo'] ?? 0), 2),
                'item_pedido_desconto' => round((float) ($item['desconto'] ?? 0) - (float) ($item['desconto_combo'] ?? 0), 2),
                'item_pedido_valor_adicionais' => $item['adicionais_valor'] ?? 0,
                'item_pedido_desconto_unitario' => $item['desconto_unit'] ?? null,
                'item_pedido_promocao_id' => $item['promocao_id'] ?? null,
                // Preço do gatilho da promoção adicional (congela o item, como na edição).
                'item_pedido_promocao_adicional_regra_id' => $item['promocao_adicional_regra_id'] ?? null,
                'item_pedido_observacao' => ($item['observacao'] ?? '') !== '' ? $item['observacao'] : null,
                // Pizza de sabores: uma linha com os sabores congelados.
                'item_pedido_sabores' => $item['sabores'] ?? null,
                'item_pedido_respostas' => $item['respostas'] ?? null,
                'item_pedido_status' => 'INSERIDO',
            ]);

            app(LancamentoItemPedidoService::class)->gravarAdicionais($itemModel, $item['adicionais'] ?? []);

            // Preço da relâmpago veio da prévia: debita o saldo aqui, na
            // transação do save (esgotou = PromocaoIndisponivelException, rollback).
            if ($itemModel->item_pedido_promocao_id) {
                app(PromocaoRelampagoService::class)->consumir($itemModel);
            }

            if (isset($item['id'])) {
                $criados[(string) $item['id']] = $itemModel;
            }
        }

        $this->gravarOfertasDaPrevia($pedido, $criados);
    }

    /**
     * Ofertas escolhidas na prévia (pedido novo): revalida no servidor
     * (vigência, saldo, limite, categoria exigida e opção de entrega) e grava
     * pelo mesmo caminho dos outros canais. Oferta que não vale mais fica de
     * fora com aviso — o pedido é salvo do mesmo jeito.
     *
     * @param  array<string, ItensPedido>  $criados  id da prévia => item gravado
     */
    private function gravarOfertasDaPrevia(Pedido $pedido, array $criados): void
    {
        foreach (collect($this->itensCarrinho)->filter(fn (array $item) => ! empty($item['oferta_id'])) as $item) {
            $gatilho = $criados[(string) ($item['origem_tmp'] ?? '')] ?? null;
            $oferta = PromocaoAdicionalOferta::with('regra.promocao')->find($item['oferta_id']);
            $regra = $oferta?->regra;

            if (! $gatilho || ! $regra || (int) $regra->par_produto_gatilho_id !== (int) $gatilho->item_pedido_produto_id) {
                $this->avisosOfertas[] = 'Oferta de '.($item['produto_nome'] ?? 'promoção').' não aplicada.';

                continue;
            }

            try {
                app(PromocaoAdicionalService::class)->validarRequisitos(
                    $regra->promocao,
                    [],
                    $pedido->id,
                    1,
                    $pedido->pedido_opcaoentrega_id,
                    $pedido->pedido_sessao_mesa_id !== null,
                );
                $gatilho->load('produto');
                app(LancamentoItemPedidoService::class)->gravarOferta(
                    $pedido->id,
                    $gatilho,
                    new LinhaPrecificada([], [], $gatilho->produto, $regra, $oferta),
                );
            } catch (PromocaoIndisponivelException $e) {
                $this->avisosOfertas[] = $e->getMessage();
            }
        }
    }

    /** Formas combinadas: ver PagamentosCombinadosService (também usado na entrega do garçom). */
    private function sincronizarPagamentos(Pedido $pedido, array $pagamentos): void
    {
        $nomes = app(PagamentosCombinadosService::class)->sincronizar($pedido, $pagamentos);

        // Texto legado, no mesmo formato da tela antiga ("Pix, Dinheiro"):
        // ainda é o que a sugestão de pagamento do PDV (OperarVenda) e as
        // telas legadas leem.
        $pedido->update(['pedido_descricao_pagamento' => implode(', ', $nomes) ?: null]);
    }

    /** "confirmado por Ana às 14:32" — exibido ao lado do "Pagamento já efetuado". */
    private function descreverConfirmacao(PagamentosPedido $pagamento): string
    {
        $quem = $pagamento->usuarioPagou?->name;
        $quando = $pagamento->pg_pedido_pago_em?->format($pagamento->pg_pedido_pago_em->isToday() ? 'H:i' : 'd/m H:i');

        return trim('confirmado'.($quem ? " por {$quem}" : '').($quando ? " às {$quando}" : ''));
    }

    private function parseValor(mixed $valor): float
    {
        $digitos = (int) str_replace(['.', ','], '', (string) ($valor ?? '0'));

        return $digitos / 100;
    }

    private function notificarErro(string $mensagem, string $titulo = 'Não foi possível salvar'): void
    {
        Notification::make()
            ->title($titulo)
            ->body($mensagem)
            ->danger()
            ->send();
    }

    /**
     * Opções do Select de status — sem CANCELADO de propósito: cancelar exige o
     * caminho dedicado, com motivo obrigatório e PedidoPolicy::cancel.
     *
     * @return array<string, string>
     */
    public function getOpcoesStatus(): array
    {
        return collect(StatusPedidoEnum::paraSelect())
            ->forget(StatusPedidoEnum::CANCELADO->value)
            ->all();
    }

    /**
     * Resumo do que o operador pode alterar na tela sem gravar na hora. Os itens
     * de um pedido existente já são gravados a cada ação (modo dual do
     * PedidoProdutoSelector), então ficam de fora.
     */
    private function impressaoDoFormulario(): string
    {
        return md5(json_encode([
            $this->clienteData,
            $this->entregaPagamentoData['opcaoEntregaId'] ?? null,
            collect($this->entregaPagamentoData['pagamentos'] ?? [])->map(fn (array $p): array => [
                $p['opcaoPagamentoId'] ?? null, $p['valor'] ?? null, $p['trocoPara'] ?? null,
            ])->all(),
            (bool) ($this->entregaPagamentoData['fiado'] ?? false),
            $this->observacao,
            $this->statusSelecionado,
        ]));
    }

    /**
     * Há alterações na tela que ainda não foram gravadas? Pedido existente cujo
     * formulário mudou, ou cujo total na tela (frete, itens) difere do gravado.
     * Pedido novo nunca foi gravado: sempre sujo.
     */
    #[Computed]
    public function formularioSujo(): bool
    {
        if (! $this->pedidoId) {
            return true;
        }

        if ($this->estadoSalvo !== $this->impressaoDoFormulario()) {
            return true;
        }

        $gravado = (float) Pedido::whereKey($this->pedidoId)->value('pedido_valor_total');

        return abs($gravado - $this->totalPreview) > 0.01;
    }

    /** Maquininhas com Stone Connect ativo — mesmo critério do PDV (OperarVenda). */
    #[Computed]
    public function maquininhasStone()
    {
        return Maquininha::stoneDisponivel()->orderBy('nome')->pluck('nome', 'id');
    }

    /** Cobrança da maquininha ainda em aberto neste pedido (a mais recente), se houver. */
    #[Computed]
    public function cobrancaStonePendente(): ?StonePedido
    {
        return $this->pedidoId ? Pedido::find($this->pedidoId)?->stonePedidosPendentes()->first() : null;
    }

    /**
     * Elegibilidade do pedido GRAVADO para ser cobrado na maquininha (o servidor
     * decide pelo registro persistido, nunca pelo estado da tela).
     *
     * @return array{elegivel: bool, motivo: ?string, oculto: bool}
     */
    #[Computed]
    public function elegibilidadeStone(): array
    {
        $pedido = $this->pedidoId ? Pedido::find($this->pedidoId) : null;

        return $pedido
            ? app(StoneRecebimentoService::class)->elegibilidade($pedido)
            : ['elegivel' => false, 'motivo' => null, 'oculto' => true];
    }

    /** Valor que a maquininha vai cobrar: o devido do pedido gravado. */
    #[Computed]
    public function valorDevidoStone(): float
    {
        $pedido = $this->pedidoId ? Pedido::find($this->pedidoId) : null;

        return $pedido ? app(StoneRecebimentoService::class)->valorDevido($pedido) : 0.0;
    }

    /**
     * Pedido novo ou com formulário alterado: gravar e cobrar numa ação só. Sem
     * isso, a cobrança sairia com o valor antigo do banco.
     */
    #[Computed]
    public function cobrarExigeSalvar(): bool
    {
        return $this->formularioSujo;
    }

    #[Computed]
    public function podeCobrarStone(): bool
    {
        if ($this->somenteLeitura || $this->maquininhasStone->isEmpty()) {
            return false;
        }

        // Pedido novo: o botão "Salvar e cobrar" cria o pedido antes de cobrar.
        if (! $this->pedidoId) {
            return true;
        }

        return $this->cobrancaStonePendente !== null || ! $this->elegibilidadeStone['oculto'];
    }

    public function salvarECobrar(): void
    {
        if ($this->somenteLeitura) {
            return;
        }

        $eraNovo = $this->pedidoId === null;
        $this->salvarOrigem = 'salvarECobrar';

        if ($this->persistir() === null) {
            return;
        }

        $this->abrirModalStone();
        $this->stonePedidoRecemCriado = $eraNovo;
    }

    public function abrirModalStone(): void
    {
        if (! $this->pedidoId) {
            $this->notificarErro('Salve o pedido antes de cobrar na maquininha.');

            return;
        }

        // Cobrança em aberto: mostra o resumo dela em vez de oferecer outro envio.
        $pendente = Pedido::find($this->pedidoId)?->stonePedidosPendentes()->first();
        if ($pendente) {
            $this->stonePedidoId = $pendente->id;
            $this->stoneErroModal = $pendente->stp_status === StonePedidoStatus::Indeterminado ? $pendente->stp_erro : null;
            $this->stoneStatusModal = $pendente->stp_status === StonePedidoStatus::Indeterminado ? 'indeterminado' : 'aguardando';
            $this->modalStoneAberta = true;

            return;
        }

        if ($this->formularioSujo) {
            $this->notificarErro('Há alterações não salvas no pedido. Use "Salvar e cobrar" para gravar antes de cobrar na maquininha.', titulo: 'Não foi possível cobrar');

            return;
        }

        $elegibilidade = $this->elegibilidadeStone;
        if (! $elegibilidade['elegivel']) {
            $this->notificarErro((string) $elegibilidade['motivo'], titulo: 'Não foi possível cobrar');

            return;
        }

        $this->modalStoneAberta = true;
        $this->stoneStatusModal = 'form';
        $this->stoneErroModal = null;
        $this->stonePedidoId = null;
    }

    public function fecharModalStone(): void
    {
        $recemPago = $this->stoneStatusModal === 'pago';

        $this->modalStoneAberta = false;
        $this->stonePedidoId = null;
        $this->stoneErroModal = null;
        $this->stoneStatusModal = 'form';
        $this->stonePedidoRecemCriado = false;
        unset($this->cobrancaStonePendente, $this->elegibilidadeStone, $this->valorDevidoStone);

        // O pagamento integral finaliza o pedido pelo webhook — recarrega a
        // página pra refletir o novo status.
        if ($recemPago) {
            $this->redirect(static::getUrl(['pedido' => $this->pedidoId]));
        }
    }

    /** Falha comprovada no envio: volta ao formulário para tentar de novo. */
    public function voltarAoFormularioStone(): void
    {
        $this->stoneErroModal = null;
        $this->stoneStatusModal = 'form';
    }

    /** Resumo da cobrança pendente → formulário para enviar o que ainda falta pagar. */
    public function prepararEnvioRestanteStone(): void
    {
        if ($this->valorDevidoStone <= 0) {
            return;
        }

        $this->stonePedidoId = null;
        $this->stoneErroModal = null;
        $this->stoneStatusModal = 'form';
    }

    /**
     * Sempre em Listado e sem forma: o pedido entra na lista do POS e quem
     * escolhe crédito/débito/PIX é o entregador na maquininha, no ato da
     * entrega. A forma é resolvida no webhook. Não espera o pagamento na tela.
     */
    public function enviarCobrancaStone(): void
    {
        if (! $this->stoneMaquininhaId) {
            $this->addError('stoneMaquininhaId', 'Selecione a maquininha.');

            return;
        }

        $maquininha = Maquininha::find($this->stoneMaquininhaId);
        $pedido = Pedido::find($this->pedidoId);

        if (! $maquininha || ! $pedido) {
            $this->notificarErro('Pedido ou maquininha não encontrado.');

            return;
        }

        if ($this->formularioSujo) {
            $this->notificarErro('Há alterações não salvas no pedido. Use "Salvar e cobrar" para gravar antes de cobrar na maquininha.', titulo: 'Não foi possível cobrar');

            return;
        }

        session(['stone_ultima_maquininha_id.'.Auth::id() => $this->stoneMaquininhaId]);

        try {
            // Sem valor: o serviço cobra o valor devido do pedido gravado.
            $stonePedido = app(StoneRecebimentoService::class)->iniciarCobrancaDePedido(
                $pedido, null, $maquininha, modo: StonePedidoModo::Listado,
            );
        } catch (StoneResultadoDesconhecidoException $e) {
            $this->stonePedidoId = $e->stonePedidoId();
            $this->stoneStatusModal = 'indeterminado';
            $this->stoneErroModal = $e->getMessage();
            unset($this->cobrancaStonePendente, $this->elegibilidadeStone, $this->valorDevidoStone);

            return;
        } catch (StoneConnectException $e) {
            $this->stoneStatusModal = 'erro';
            $this->stoneErroModal = $e->getMessage();
            unset($this->cobrancaStonePendente, $this->elegibilidadeStone, $this->valorDevidoStone);

            return;
        }

        $this->concluirEnvioStone($stonePedido);
    }

    /** Cobrança entregue à Stone: fecha o modal, avisa e volta à tela (em branco se o pedido foi criado agora). */
    private function concluirEnvioStone(StonePedido $stonePedido): void
    {
        $novo = $this->stonePedidoRecemCriado;
        $valor = number_format((float) $stonePedido->stp_valor_solicitado, 2, ',', '.');
        $maquininha = $stonePedido->maquininha?->nome ?? 'maquininha';

        Notification::make()
            ->title("Pedido #{$this->pedidoId} enviado para a maquininha")
            ->body("{$maquininha} · R$ {$valor}. O pagamento será registrado quando o entregador receber.")
            ->success()
            ->send();

        $this->modalStoneAberta = false;
        $this->stonePedidoId = null;
        $this->stoneErroModal = null;
        $this->stoneStatusModal = 'form';
        $this->stonePedidoRecemCriado = false;
        unset($this->cobrancaStonePendente, $this->elegibilidadeStone, $this->valorDevidoStone);

        $this->redirect($novo ? static::getUrl() : static::getUrl(['pedido' => $this->pedidoId]));
    }

    /** Estado do modal conforme o StonePedido (usado depois de reconsultar). */
    private function aplicarStatusStone(StonePedido $stonePedido): void
    {
        $this->stoneStatusModal = match ($stonePedido->stp_status) {
            StonePedidoStatus::Pago => 'pago',
            StonePedidoStatus::Cancelado, StonePedidoStatus::Estornado => 'cancelado',
            StonePedidoStatus::Falha => 'erro',
            StonePedidoStatus::Indeterminado => 'indeterminado',
            default => 'aguardando',
        };

        $this->stoneErroModal = in_array($this->stoneStatusModal, ['erro', 'indeterminado'], true)
            ? ($stonePedido->stp_erro ?: 'A cobrança falhou na Stone. Tente novamente.')
            : null;
    }

    /** Resultado desconhecido: pergunta à Stone (ou repete o envio com a mesma chave). */
    public function reconsultarCobrancaStone(): void
    {
        $stonePedido = $this->stonePedidoId ? StonePedido::find($this->stonePedidoId) : null;
        if (! $stonePedido) {
            return;
        }

        try {
            app(StoneRecebimentoService::class)->reconsultar($stonePedido);
        } catch (StoneConnectException $e) {
            $this->stoneErroModal = $e->getMessage();

            return;
        }

        $atual = $stonePedido->fresh();

        if (in_array($atual->stp_status, [StonePedidoStatus::Aguardando, StonePedidoStatus::PagoParcial], true)) {
            $this->concluirEnvioStone($atual);

            return;
        }

        $this->aplicarStatusStone($atual);
        unset($this->cobrancaStonePendente, $this->elegibilidadeStone, $this->valorDevidoStone);
    }

    public function cancelarCobrancaStone(): void
    {
        if (! $this->stonePedidoId) {
            return;
        }

        $stonePedido = StonePedido::find($this->stonePedidoId);
        if ($stonePedido) {
            try {
                app(StoneRecebimentoService::class)->cancelarCobranca($stonePedido);
            } catch (StoneConnectException $e) {
                $this->stoneStatusModal = 'erro';
                $this->stoneErroModal = $e->getMessage();

                return;
            }
        }

        $this->fecharModalStone();
    }
}

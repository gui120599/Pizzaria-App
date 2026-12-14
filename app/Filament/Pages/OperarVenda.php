<?php

namespace App\Filament\Pages;

use App\Enums\AcaoAutorizadaEnum;
use App\Enums\FormaPagamento;
use App\Enums\FormaTrocoEnum;
use App\Enums\StonePedidoModo;
use App\Enums\StonePedidoStatus;
use App\Exceptions\AlteracaoVendaException;
use App\Exceptions\CarteiraInfluenciadorException;
use App\Exceptions\EstoqueInsuficienteException;
use App\Exceptions\FinanceiroException;
use App\Exceptions\HaverClienteException;
use App\Exceptions\ItemNaoDivisivelException;
use App\Exceptions\NfeIoException;
use App\Exceptions\PagamentoAcimaDoSaldoException;
use App\Exceptions\StoneConnectException;
use App\Exceptions\StoneResultadoDesconhecidoException;
use App\Exceptions\VendaNaoFinalizavelException;
use App\Filament\Concerns\AutorizaComPinDeGerente;
use App\Filament\Resources\Vendas\VendaResource;
use App\Models\AdicionaisItemPedido;
use App\Models\AdicionaisItemVenda;
use App\Models\CartoesPagamento;
use App\Models\Cliente;
use App\Models\CodigoResgate;
use App\Models\ItensPedido;
use App\Models\ItensVenda;
use App\Models\Lancamento;
use App\Models\Maquininha;
use App\Models\NfEmissao;
use App\Models\OpcoesPagamento;
use App\Models\PagamentosVenda;
use App\Models\Pedido;
use App\Models\Produto;
use App\Models\SessaoCaixa;
use App\Models\SessaoMesa;
use App\Models\StonePedido;
use App\Models\User;
use App\Models\Venda;
use App\Services\AlteracaoVendaService;
use App\Services\CarteiraInfluenciadorService;
use App\Services\CodigoResgateService;
use App\Services\ConsumoCarteiraService;
use App\Services\CortesiaService;
use App\Services\DebitosClienteService;
use App\Services\DivisaoItemPedidoService;
use App\Services\EstoqueService;
use App\Services\FinalizacaoVendaService;
use App\Services\Financeiro\RecebimentoFiadoService;
use App\Services\HaverClienteService;
use App\Services\LancamentoItensVendaService;
use App\Services\LancamentoPagamentosVendaService;
use App\Services\Nfe\EmissaoNfeAutomaticaService;
use App\Services\NfeIoService;
use App\Services\PromocaoDescontoPedidoService;
use App\Services\Stone\StoneRecebimentoService;
use App\Services\TaxaServicoVendaService;
use App\Services\VendaService;
use App\Support\ContaMesa;
use App\Support\RateioCentavos;
use App\Support\SaldoVenda;
use BackedEnum;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use UnitEnum;

/**
 * Tela operacional do PDV (balcão de vendas), substituindo as views blade
 * app.venda.index/edit. Ao contrário do VendaResource (CRUD administrativo
 * simples), esta página persiste cada ação direto no banco — mesmo padrão
 * já usado em App\Livewire\PedidoProdutoSelector — em vez de acumular
 * estado num form do Filament até o submit.
 */
class OperarVenda extends Page
{
    use AutorizaComPinDeGerente;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingCart;

    protected static ?string $navigationLabel = 'Nova Venda';

    protected static UnitEnum|string|null $navigationGroup = 'Comercial';

    protected static ?int $navigationSort = 9;

    protected static ?string $title = 'Venda';

    protected static ?string $slug = 'vendas/operar/{venda?}';

    protected string $view = 'filament.pages.operar-venda';

    /** Sessão de caixa aberta do usuário logado; obrigatória para operar o PDV. */
    public ?int $sessaoCaixaId = null;

    /** Null até o primeiro lançamento (criação lazy) ou venda INICIADA retomada via rota. */
    public ?int $vendaId = null;

    /** @var 'pedidos'|'mesas'|'produtos'|'pendentes' */
    public string $abaAtiva = 'produtos';

    public string $buscaMesa = '';

    public string $buscaPedido = '';

    public string $buscaPendentes = '';

    /** Aba Pendentes: separa os títulos de cada cliente pelo mês da compra. */
    public bool $pendentesPorMes = false;

    /**
     * Padrão inicial de expandido/recolhido dos cards de mesa/pedido —
     * persistido em sessão, mesmo mecanismo que o Filament usa em
     * ProdutosTable::persistFiltersInSession(). Cada card ainda pode ser
     * expandido/recolhido individualmente (estado local do Alpine, sem
     * round-trip); isso só afeta o estado com que cada card nasce.
     */
    public bool $abrirCardsPorPadrao = false;

    private const SESSION_KEY_CARDS_ABERTOS = 'operar_venda_cards_abertos';

    /** Aba que carrega ao abrir a página — persistida em sessão, mesmo mecanismo de SESSION_KEY_CARDS_ABERTOS. */
    private const SESSION_KEY_ABA_PADRAO = 'operar_venda_aba_padrao';

    // ── Aba Produtos (catálogo é só apresentação; a persistência mora aqui) ───
    /** Estoque insuficiente (modo BLOQUEAR) impede o lançamento do item. */
    public ?string $erroEstoque = null;

    /** Estoque baixo (modo AVISAR) apenas informa; o item é lançado normalmente. */
    public ?string $avisoEstoque = null;

    // ── Modal Cliente ────────────────────────────────────────────────────────
    public bool $modalClienteAberta = false;

    public string $buscaCliente = '';

    public ?string $clienteAdHocNome = null;

    public ?string $clienteAdHocCpf = null;

    public ?string $clienteAdHocCnpj = null;

    public ?string $clienteAdHocTelefone = null;

    public ?string $clienteAdHocEmail = null;

    // ── Modal Pagamento ──────────────────────────────────────────────────────
    public bool $modalPagamentoAberta = false;

    public ?int $opcaoPagamentoSelecionadaId = null;

    public ?int $cartaoId = null;

    /** Maquininha do pagamento em cartão/pix — define a taxa da adquirente (TaxaMaquininhaService). */
    public ?int $maquininhaPagamentoId = null;

    public ?string $numeroAutorizacaoCartao = null;

    public float $valorPagamento = 0;

    public float $valorPagoPeloCliente = 0;

    // ── Carteira de influenciador (consumo em pizza) ──
    public string $codigoCarteira = '';

    public ?int $codigoCarteiraId = null;

    /** @var array{nome: string, saldo: float, limite: float}|null */
    public ?array $carteiraInfo = null;

    /** De onde sai o troco (FormaTrocoEnum) — vem do padrão da forma escolhida, o operador pode trocar. */
    public ?string $formaTroco = null;

    /** Setado quando o modal está editando um pagamento já lançado (em vez de criar um novo). */
    public ?int $pagamentoEmEdicaoId = null;

    // ── Modal Cobrança na maquininha Stone ───────────────────────────────────
    public bool $modalStoneAberta = false;

    /** @var 'aguardando'|'pago'|'erro'|'cancelado'|'indeterminado'|null */
    public ?string $stoneStatusModal = null;

    public ?string $stoneErroModal = null;

    public ?int $stonePedidoId = null;

    /** Maquininha escolhida no modal de pagamento para formas integradas à Stone. */
    public ?int $stoneMaquininhaId = null;

    /**
     * Como receber uma forma que permite Stone: 'manual' (qualquer maquininha,
     * bandeira e autorização) ou 'stone' (cobrança enviada à maquininha
     * Connect). Só vale 'stone' quando a forma permite e há maquininha Connect
     * — o servidor revalida em registrarPagamento().
     */
    public string $modoRecebimento = 'manual';

    // ── Modal "Lançar pedido total na maquininha" (modelo Listado) ────────────
    public bool $modalStoneTotalAberta = false;

    public ?int $stoneTotalMaquininhaId = null;

    // ── Modal Dividir Conta ──────────────────────────────────────────────────
    public bool $modalDividirContaAberta = false;

    public int $dividirContaQtdPessoas = 2;

    public ?int $dividirContaOpcaoPagamentoId = null;

    // ── Cancelamento ─────────────────────────────────────────────────────────
    public bool $modalCancelarAberta = false;

    public ?string $motivoCancelamento = null;

    // ── Emissão de NFC-e (NFe.io) ────────────────────────────────────────────
    public bool $modalNfeAberta = false;

    /** @var 'processando'|'erro'|'emitido'|null */
    public ?string $nfeStatusModal = null;

    public ?string $nfeErroModal = null;

    /** Aviso quando a nota saiu sem identificar o cliente (cadastro incompleto). */
    public ?string $nfeAvisoModal = null;

    public ?string $nfeInvoiceId = null;

    // ── Venda fiado / a prazo ────────────────────────────────────────────────
    public bool $vendaFiado = false;

    public ?string $fiadoVencimento = null;

    // ── EM HAVER (crédito pré-pago do cliente) ───────────────────────────────
    public bool $modalGerarHaverAberto = false;

    public float $valorGerarHaver = 0;

    public ?string $observacaoGerarHaver = null;

    /** O modal de recebimento também recebe o adiantamento em haver do cliente da venda. */
    public bool $recebimentoEhAdiantamentoHaver = false;

    // ── Modal Registrar recebimento (aba Pendentes) ──────────────────────────
    public bool $modalRecebimentoAberto = false;

    public ?int $lancamentoRecebimentoId = null;

    public float $valorRecebimento = 0;

    public ?string $formaRecebimento = null;

    /** Bandeira/autorização do cartão — só conciliação interna, sem efeito na NF (ver Lancamento::registrarPagamento()). */
    public ?int $cartaoRecebimentoId = null;

    public ?string $numeroAutorizacaoRecebimento = null;

    /** Ex.: com o que foi compensado — mesmo campo de observações do Contas a Receber. */
    public ?string $observacaoRecebimento = null;

    /** Maquininha do recebimento em cartão/Pix — define a taxa (TaxaMaquininhaService). */
    public ?int $maquininhaRecebimentoId = null;

    public static function canAccess(): bool
    {
        return Auth::user()?->can('operar:venda') ?? false;
    }

    public function mount(?Venda $venda = null): void
    {
        $this->abrirCardsPorPadrao = (bool) session(self::SESSION_KEY_CARDS_ABERTOS, false);
        $this->abaAtiva = session(self::SESSION_KEY_ABA_PADRAO, 'produtos');
        $this->fiadoVencimento = now()->addDays(7)->toDateString();

        $user = Auth::user();

        $sessaoCaixa = SessaoCaixa::where('sessaocaixa_status', 'ABERTA')
            ->where('sessaocaixa_user_id', $user->id)
            ->first();

        if (! $sessaoCaixa) {
            session()->flash('error', 'Nenhuma sessão caixa está aberta para o usuário: '.$user->name_first.'!');
            $this->redirect(route('sessao_caixa'));

            return;
        }

        $this->sessaoCaixaId = $sessaoCaixa->id;

        // Rota com {venda?} ausente: o binding implícito do Livewire resolve
        // uma instância vazia (->exists === false), não null — por isso a
        // checagem é ->exists, não a truthiness do objeto.
        if ($venda?->exists) {
            $this->vendaId = $venda->id;
        }

        // Sem parâmetro: $this->vendaId fica null. A Venda só é criada no
        // primeiro lançamento real (ver iniciarVendaSeNecessario()) — igual
        // ao legado, pra não criar vendas vazias a cada abertura da página.
    }

    /**
     * Cria a Venda no primeiro lançamento real (produto, item de mesa/pedido,
     * ou vínculo de cliente), preservando a sequência numérica da NF-e —
     * chamar sempre antes de qualquer persistência que dependa de vendaId.
     */
    private function iniciarVendaSeNecessario(): void
    {
        if ($this->vendaId !== null) {
            return;
        }

        $novaVenda = Venda::create([
            'venda_status' => 'INICIADA',
            'venda_sessao_caixa_id' => $this->sessaoCaixaId,
            'venda_datahora_iniciada' => now(),
        ]);

        $this->vendaId = $novaVenda->id;
    }

    /**
     * Reaproveita o cliente do pedido/mesa recém-lançado: só preenche
     * venda_cliente_id se a venda ainda não tiver cliente (o primeiro
     * pedido/mesa lançado "ganha" — lançamentos seguintes com cliente
     * diferente não sobrescrevem nem avisam, o operador troca manualmente
     * pelo modal de Cliente se precisar).
     */
    private function preencherClienteSeVazio(?int $clienteId): void
    {
        if ($clienteId === null) {
            return;
        }

        $venda = Venda::find($this->vendaId);
        if (! $venda || $venda->venda_cliente_id !== null) {
            return;
        }

        $venda->update(['venda_cliente_id' => $clienteId]);
    }

    #[On('carrinho-atualizado')]
    public function onCarrinhoAtualizado(): void
    {
        // Método vazio: a mera invocação via #[On] já força o re-render
        // desta Page, que relê o carrinho/totais do banco (Computed).
    }

    // ── Aba Produtos ─────────────────────────────────────────────────────────

    /**
     * Lança 1 unidade do produto na venda. Chamado pelo evento
     * `produto-selecionado`, disparado por App\Livewire\VendaProdutoSelector
     * (componente puramente de catálogo — não persiste nada por conta própria,
     * já que ele pode ser clicado antes de existir uma Venda). Mescla na linha
     * existente quando o produto já está no carrinho sem adicionais e sem
     * fração de meia unidade (mesmas condições do antigo
     * ItensVendaController::adicionarProduto), senão cria uma nova linha.
     */
    #[On('produto-selecionado')]
    public function adicionarProdutoAvulso(int $produtoId): void
    {
        $produto = Produto::find($produtoId);
        if (! $produto) {
            return;
        }

        $this->erroEstoque = null;
        $this->avisoEstoque = null;

        try {
            $avisos = app(EstoqueService::class)->validarDisponibilidade($produto, 1.0);
            if ($avisos !== []) {
                $this->avisoEstoque = implode(' | ', $avisos);
            }
        } catch (EstoqueInsuficienteException $e) {
            $this->erroEstoque = $e->getMessage();

            return;
        }

        $this->iniciarVendaSeNecessario();

        DB::transaction(function () use ($produto) {
            [$precoEfetivo, $descontoUnitario] = $this->precoEfetivoProduto($produto);

            $itemVenda = ItensVenda::where('item_venda_produto_id', $produto->id)
                ->where('item_venda_venda_id', $this->vendaId)
                ->where('item_venda_valor_adicionais', 0)
                ->where('item_venda_quantidade', '<>', 0.5)
                ->whereNull('item_venda_sabores')
                ->whereNull('item_venda_respostas')
                // Linha que veio de mesa/pedido fica separada: a quantidade
                // dela é a dos itens do pedido (ver atualizarQtdItem).
                ->whereNotExists(fn ($query) => $query->select(DB::raw(1))
                    ->from('itens_pedidos')
                    ->whereColumn('itens_pedidos.item_pedido_item_venda_id', 'itens_vendas.id'))
                ->first();

            if ($itemVenda) {
                $itemVenda->item_venda_quantidade += 1;
                $itemVenda->item_venda_desconto += $descontoUnitario;
                $itemVenda->item_venda_valor += $precoEfetivo;
                $itemVenda->item_venda_quantidade_tributavel += 1;
                $this->somarTributosItemVenda($itemVenda, $produto, $precoEfetivo);
                $itemVenda->save();
            } else {
                ItensVenda::create($this->novoItemProdutoAvulsoPayload($produto, $precoEfetivo, $descontoUnitario));
            }

            $produto->increment('produto_qtd_vendas');
        });

        $this->reaplicarDescontoPedido();
        app(VendaService::class)->atualizarValoresdaVenda($this->vendaId);
        $this->limparCachesDoCarrinho();
    }

    public function fecharToastEstoque(): void
    {
        $this->erroEstoque = null;
        $this->avisoEstoque = null;
    }

    /**
     * @return array{0: float, 1: float} [preço efetivo, desconto unitário]
     */
    private function precoEfetivoProduto(Produto $produto): array
    {
        $precoVenda = (float) $produto->produto_preco_venda;
        $precoPromo = (float) ($produto->produto_preco_promocional ?? 0);
        $precoEfetivo = $precoPromo > 0 ? $precoPromo : $precoVenda;
        $descontoUnitario = $precoEfetivo < $precoVenda ? ($precoVenda - $precoEfetivo) : 0;

        return [$precoEfetivo, $descontoUnitario];
    }

    /**
     * @return array<string, mixed>
     */
    private function novoItemProdutoAvulsoPayload(Produto $produto, float $precoEfetivo, float $descontoUnitario): array
    {
        $nextItemNumber = (ItensVenda::where('item_venda_venda_id', $this->vendaId)->max('item_numero') ?? 0) + 1;

        return [
            'item_numero' => $nextItemNumber,
            'item_venda_venda_id' => $this->vendaId,
            'item_venda_produto_id' => $produto->id,
            'item_venda_quantidade' => 1,
            'item_venda_valor_unitario' => $precoEfetivo,
            'item_venda_desconto' => $descontoUnitario,
            'item_venda_valor' => $precoEfetivo,
            'item_venda_status' => 'INSERIDO',
            'item_venda_quantidade_tributavel' => 1,
            'item_venda_valor_unitario_tributavel' => $precoEfetivo,
            'item_venda_valor_base_calculo' => $precoEfetivo,
            'item_venda_valor_icms' => ($precoEfetivo * $produto->produto_valor_percentual_icms) / 100,
            'item_venda_valor_pis' => ($precoEfetivo * $produto->produto_valor_percentual_pis) / 100,
            'item_venda_valor_cofins' => ($precoEfetivo * $produto->produto_valor_percentual_cofins) / 100,
            'item_venda_valor_total_tributos' => ($precoEfetivo * ($produto->produto_valor_percentual_icms + $produto->produto_valor_percentual_pis + $produto->produto_valor_percentual_cofins)) / 100,
        ];
    }

    #[Computed]
    public function venda(): ?Venda
    {
        return Venda::find($this->vendaId);
    }

    #[Computed]
    public function itensCarrinho()
    {
        // Sem venda ainda (criação lazy): where('...', null) do Eloquent vira
        // whereNull, o que traria registros órfãos de outras vendas em vez de
        // uma lista vazia — corta o caso fora antes da query.
        if ($this->vendaId === null) {
            return collect();
        }

        return ItensVenda::with(['produto.categoria', 'adicionaisItemVenda.adicional'])
            ->where('item_venda_venda_id', $this->vendaId)
            ->where('item_venda_status', 'INSERIDO')
            ->orderBy('item_numero')
            ->get();
    }

    public function atualizarQtdItem(int $itemVendaId, float $novaQtd): void
    {
        $itemVenda = ItensVenda::find($itemVendaId);
        if (! $itemVenda || $novaQtd <= 0) {
            return;
        }

        if ($this->avisarSeCortesia($itemVenda)) {
            return;
        }

        // Linha vinda de mesa/pedido: a quantidade é a dos itens do pedido.
        // Mudar só aqui deixaria a venda diferente do que foi marcado como
        // cobrado (sobraria item "pago" sem estar na venda, ou vice-versa).
        if ($this->itensPedidoDaLinha($itemVenda)->isNotEmpty()) {
            Notification::make()
                ->warning()
                ->title('Item lançado de mesa/pedido')
                ->body('Para cobrar menos unidades, desmarque o item na aba de Mesas/Pedidos e use "Dividir".')
                ->send();

            return;
        }

        $precoBase = $this->precoBaseParaDesconto($itemVenda);
        // Desconto escala com a quantidade: preserva o desconto POR UNIDADE
        // (não o valor total fixo) para que dobrar a quantidade dobre o
        // desconto correspondente, em vez de diluí-lo.
        $qtdAnterior = (float) $itemVenda->item_venda_quantidade;
        // O Desconto no Pedido não escala por unidade: sai aqui e é refeito
        // sobre a linha nova (reaplicarDescontoPedido).
        $descontoPromo = (float) $itemVenda->item_venda_desconto_promo_pedido;
        $descontoPorUnidade = $qtdAnterior > 0 ? (((float) $itemVenda->item_venda_desconto - $descontoPromo) / $qtdAnterior) : 0.0;
        $desconto = round($descontoPorUnidade * $novaQtd, 2);
        // Adicional é cobrado pela própria quantidade (1 porção), não pela
        // quantidade do produto — soma cheio, sem escalar pela nova quantidade.
        $adicionais = (float) $itemVenda->item_venda_valor_adicionais;
        $valorBase = round(($precoBase * $novaQtd) + $adicionais - $desconto, 2);

        $itemVenda->item_venda_quantidade = $novaQtd;
        $itemVenda->item_venda_quantidade_tributavel = $novaQtd;
        $itemVenda->item_venda_desconto = $desconto;
        $itemVenda->item_venda_desconto_promo_pedido = 0;
        $itemVenda->item_venda_valor_base_calculo = $valorBase;
        $itemVenda->item_venda_valor = $valorBase;
        $itemVenda->item_venda_valor_icms = round($valorBase * $itemVenda->produto->produto_valor_percentual_icms / 100, 4);
        $itemVenda->item_venda_valor_pis = round($valorBase * $itemVenda->produto->produto_valor_percentual_pis / 100, 4);
        $itemVenda->item_venda_valor_cofins = round($valorBase * $itemVenda->produto->produto_valor_percentual_cofins / 100, 4);
        $itemVenda->item_venda_valor_total_tributos = $itemVenda->item_venda_valor_icms + $itemVenda->item_venda_valor_pis + $itemVenda->item_venda_valor_cofins;
        $itemVenda->save();

        $this->reaplicarDescontoPedido();
        app(VendaService::class)->atualizarValoresdaVenda($this->vendaId);
        unset($this->itensCarrinho, $this->venda);
    }

    /** Linha de cortesia não muda quantidade nem desconto: desfaça a cortesia antes. */
    private function avisarSeCortesia(ItensVenda $itemVenda): bool
    {
        if (! $itemVenda->item_venda_cortesia) {
            return false;
        }

        Notification::make()
            ->warning()
            ->title('Item de cortesia')
            ->body('Desfaça a cortesia antes de mudar quantidade ou desconto.')
            ->send();
        unset($this->itensCarrinho);

        return true;
    }

    public function atualizarDescontoItem(int $itemVendaId, float $novoDesconto): void
    {
        $itemVenda = ItensVenda::find($itemVendaId);
        if (! $itemVenda || $novoDesconto < 0) {
            return;
        }

        if ($this->avisarSeCortesia($itemVenda)) {
            return;
        }

        // Desconto maior que o item deixava a linha negativa (rejeitada na NFC-e).
        $valorBruto = $this->precoBaseParaDesconto($itemVenda) * (float) $itemVenda->item_venda_quantidade
            + (float) $itemVenda->item_venda_valor_adicionais;
        if (round($novoDesconto, 2) > round($valorBruto, 2)) {
            Notification::make()
                ->title('O desconto passa do valor do item (R$ '.number_format($valorBruto, 2, ',', '.').').')
                ->danger()
                ->send();
            unset($this->itensCarrinho);

            return;
        }

        $this->aplicarDescontoNoItem($itemVenda, $novoDesconto);

        $this->reaplicarDescontoPedido();
        app(VendaService::class)->atualizarValoresdaVenda($this->vendaId);
        unset($this->itensCarrinho, $this->venda);
    }

    public function removerItemCarrinho(int $itemVendaId): void
    {
        $itemVenda = ItensVenda::find($itemVendaId);
        if (! $itemVenda) {
            return;
        }

        // A linha pode ter vindo de mesa/pedido: os itens de origem voltam a
        // ficar livres (senão ficariam presos à venda, gerando taxa de serviço
        // e contando como quitados sem estar na venda).
        $itensPedidoIds = $this->itensPedidoDaLinha($itemVenda);
        $this->apagarPagamentosDosPedidos(ItensPedido::whereIn('id', $itensPedidoIds)->distinct()->pluck('item_pedido_pedido_id'));
        ItensPedido::whereIn('id', $itensPedidoIds)
            ->update(['item_pedido_venda_id' => null, 'item_pedido_item_venda_id' => null]);

        $itemVenda->adicionaisItemVenda()->delete();
        $itemVenda->delete();

        $this->reaplicarDescontoPedido();
        app(VendaService::class)->atualizarValoresdaVenda($this->vendaId);
        $this->limparCachesDoCarrinho();
    }

    /**
     * Itens de pedido lançados nesta venda que entraram nesta linha: pelo
     * vínculo gravado no lançamento ou, para lançamentos antigos sem vínculo,
     * pela mesma busca por produto/sabores usada na retirada.
     *
     * @return Collection<int, int>
     */
    private function itensPedidoDaLinha(ItensVenda $itemVenda): Collection
    {
        $vinculados = ItensPedido::where('item_pedido_venda_id', $this->vendaId)
            ->where('item_pedido_item_venda_id', $itemVenda->id)
            ->pluck('id');

        $semVinculo = ItensPedido::where('item_pedido_venda_id', $this->vendaId)
            ->whereNull('item_pedido_item_venda_id')
            ->where('item_pedido_produto_id', $itemVenda->item_venda_produto_id)
            ->get()
            ->filter(fn (ItensPedido $item): bool => ItensVenda::correspondenteAoItemPedido($this->vendaId, $item)?->id === $itemVenda->id)
            ->pluck('id');

        return $vinculados->merge($semVinculo);
    }

    /**
     * Aplica o novo valor de desconto (R$) a um item de venda, recalculando
     * a base de cálculo, o valor líquido e os tributos proporcionalmente.
     * Espelha ItensVendaController::aplicarDescontoNoItem (legado).
     */
    private function aplicarDescontoNoItem(ItensVenda $itemVenda, float $novoDesconto): void
    {
        $precoBaseDesconto = $this->precoBaseParaDesconto($itemVenda);

        $adicionaisDesconto = (float) $itemVenda->item_venda_valor_adicionais;
        $itemVenda->item_venda_valor_base_calculo = ($precoBaseDesconto * $itemVenda->item_venda_quantidade) + $adicionaisDesconto - $novoDesconto;
        $itemVenda->item_venda_desconto = $novoDesconto;
        $itemVenda->item_venda_valor = $itemVenda->item_venda_valor_base_calculo;
        $itemVenda->item_venda_valor_icms = ($itemVenda->item_venda_valor_base_calculo * $itemVenda->produto->produto_valor_percentual_icms) / 100;
        $itemVenda->item_venda_valor_pis = ($itemVenda->item_venda_valor_base_calculo * $itemVenda->produto->produto_valor_percentual_pis) / 100;
        $itemVenda->item_venda_valor_cofins = ($itemVenda->item_venda_valor_base_calculo * $itemVenda->produto->produto_valor_percentual_cofins) / 100;
        $itemVenda->item_venda_valor_total_tributos = $itemVenda->item_venda_valor_icms + $itemVenda->item_venda_valor_pis + $itemVenda->item_venda_valor_cofins;

        $itemVenda->save();
    }

    private function precoBaseParaDesconto(ItensVenda $itemVenda): float
    {
        // Pizza de vários sabores tem o preço congelado no lançamento (média
        // ou maior dos sabores): o produto da linha é só o 1º sabor, e usar o
        // preço dele mudava o total ao dar desconto (mesma regra de
        // ItensPedido::recalcularValores).
        if ($itemVenda->ehMultiSabor() && (float) $itemVenda->item_venda_valor_unitario > 0) {
            return (float) $itemVenda->item_venda_valor_unitario;
        }

        $produto = $itemVenda->produto;

        return ($produto->produto_preco_promocional > 0 && $produto->produto_preco_promocional > $produto->produto_preco_venda)
            ? (float) $produto->produto_preco_promocional
            : (float) $produto->produto_preco_venda;
    }

    // ── Desconto percentual da venda + frete ────────────────────────────────

    /**
     * Aplica um desconto percentual sobre o valor bruto de todos os itens
     * ativos da venda, distribuindo o total proporcionalmente entre eles
     * (sem perder centavos) e somando ao desconto que cada item já tiver.
     * Só pode ser aplicado uma vez por venda — para reaplicar é preciso
     * primeiro desfazer o desconto já lançado. Espelha
     * ItensVendaController::aplicarDescontoPercentualVenda (legado).
     */
    public function aplicarDescontoPercentual(float $percentual): void
    {
        if ($percentual <= 0 || $percentual > 100) {
            return;
        }

        $venda = Venda::find($this->vendaId);
        if (! $venda || ! is_null($venda->venda_desconto_percentual)) {
            return;
        }

        DB::transaction(function () use ($venda, $percentual) {
            $itens = ItensVenda::with('produto')
                ->where('item_venda_venda_id', $venda->id)
                ->where('item_venda_status', 'INSERIDO')
                ->lockForUpdate()
                ->get();

            if ($itens->isEmpty()) {
                return;
            }

            $pesosCents = [];
            foreach ($itens as $item) {
                $precoBase = $this->precoBaseParaDesconto($item);
                $valorBruto = ($precoBase * $item->item_venda_quantidade) + (float) $item->item_venda_valor_adicionais;
                $pesosCents[$item->id] = (int) round($valorBruto * 100);
            }

            $totalCents = array_sum($pesosCents);
            if ($totalCents <= 0) {
                return;
            }

            $descontoTotalCents = (int) round($totalCents * $percentual / 100);
            $rateio = RateioCentavos::ratearProporcional($descontoTotalCents, $pesosCents);

            foreach ($itens as $item) {
                $descontoAdicional = ($rateio[$item->id] ?? 0) / 100;
                $novoDesconto = (float) $item->item_venda_desconto + $descontoAdicional;
                $item->item_venda_desconto_percentual_aplicado = $descontoAdicional;
                $this->aplicarDescontoNoItem($item, $novoDesconto);
            }

            $venda->venda_desconto_percentual = $percentual;
            $venda->save();
        });

        // O automático incide sobre o que sobrou do desconto manual.
        $this->reaplicarDescontoPedido();
        app(VendaService::class)->atualizarValoresdaVenda($this->vendaId);
        $this->limparCachesDoCarrinho();
    }

    /**
     * Desfaz a última aplicação de desconto percentual da venda: subtrai de
     * cada item exatamente o valor que aquela aplicação somou (preservando
     * qualquer desconto anterior, seja do pedido ou manual) e libera a trava
     * para uma nova aplicação percentual. Espelha
     * ItensVendaController::desfazerDescontoPercentualVenda (legado).
     */
    public function desfazerDescontoPercentual(): void
    {
        $venda = Venda::find($this->vendaId);
        if (! $venda || is_null($venda->venda_desconto_percentual)) {
            return;
        }

        DB::transaction(function () use ($venda) {
            $itens = ItensVenda::with('produto')
                ->where('item_venda_venda_id', $venda->id)
                ->where('item_venda_status', 'INSERIDO')
                ->lockForUpdate()
                ->get();

            foreach ($itens as $item) {
                if ((float) $item->item_venda_desconto_percentual_aplicado <= 0) {
                    continue;
                }

                $novoDesconto = max(0, (float) $item->item_venda_desconto - (float) $item->item_venda_desconto_percentual_aplicado);
                $item->item_venda_desconto_percentual_aplicado = 0;
                $this->aplicarDescontoNoItem($item, $novoDesconto);
            }

            $venda->venda_desconto_percentual = null;
            $venda->save();
        });

        $this->reaplicarDescontoPedido();
        app(VendaService::class)->atualizarValoresdaVenda($this->vendaId);
        $this->limparCachesDoCarrinho();
    }

    public function atualizarFrete(float $valor): void
    {
        $venda = Venda::find($this->vendaId);
        if (! $venda || $valor < 0) {
            return;
        }

        $venda->venda_valor_frete = $valor;
        // venda_valor_itens já é líquido do desconto dos itens (soma de
        // item_venda_valor) — subtrair venda_valor_desconto de novo dava o
        // desconto em dobro.
        $venda->venda_valor_total = (float) $venda->venda_valor_itens + $valor + (float) $venda->venda_valor_taxa_servico;
        $venda->save();

        $this->limparCachesDoCarrinho();
    }

    /**
     * Alterna o padrão de expandido/recolhido dos cards de mesa/pedido e
     * grava em sessão (sobrevive a reload, mesmo mecanismo do Filament em
     * ProdutosTable::persistFiltersInSession() — não é por usuário entre
     * dispositivos, só pela sessão HTTP atual).
     */
    public function alternarPadraoCards(): void
    {
        $this->abrirCardsPorPadrao = ! $this->abrirCardsPorPadrao;
        session([self::SESSION_KEY_CARDS_ABERTOS => $this->abrirCardsPorPadrao]);
    }

    /** Fixa a aba atualmente ativa como a que carrega da próxima vez que a página abrir. */
    public function definirAbaPadrao(): void
    {
        session([self::SESSION_KEY_ABA_PADRAO => $this->abaAtiva]);
    }

    public function abaPadraoAtual(): string
    {
        return session(self::SESSION_KEY_ABA_PADRAO, 'produtos');
    }

    // ── Aba Mesas ────────────────────────────────────────────────────────────

    #[Computed]
    public function mesas()
    {
        return SessaoMesa::whereIn('sessao_mesa_status', ['ABERTA', 'FECHADA'])
            ->when($this->buscaMesa, function ($query) {
                $termo = $this->buscaMesa;
                $query->where(function ($q) use ($termo) {
                    $q->whereHas('mesa', fn ($q2) => $q2->where('mesa_nome', 'like', "%{$termo}%"))
                        ->orWhereHas('cliente', fn ($q2) => $q2->where('cliente_nome', 'like', "%{$termo}%"));
                });
            })
            ->with([
                'mesa',
                'cliente',
                'pedidos' => function ($query) {
                    $query->whereNotIn('pedido_status', ['INICIADO', 'CANCELADO', 'FINALIZADO'])
                        ->orderBy('id')
                        ->with([
                            'cliente',
                            'item_pedido_pedido_id.produto.categoria',
                            'item_pedido_pedido_id.adicionaisItemPedido.adicional',
                            'item_pedido_pedido_id.cliente:id,cliente_nome',
                            'item_pedido_pedido_id.venda:id,venda_status',
                            'item_pedido_pedido_id' => function ($query) {
                                $query->where('item_pedido_status', 'INSERIDO');
                            },
                        ]);
                },
            ])
            ->get();
    }

    public function lancarItensDaMesa(int $sessaoMesaId): void
    {
        // Coluna crua (não a relação cliente(), que tem withDefault e nunca
        // retorna null de verdade) — só preenche se a venda ainda não tiver
        // cliente (ver preencherClienteSeVazio()).
        $this->lancarItensPedido(
            $this->idsDosItensDaMesa($sessaoMesaId),
            SessaoMesa::where('id', $sessaoMesaId)->value('sessao_mesa_cliente_id'),
        );
    }

    /**
     * @param  int|'sem_cliente'  $clienteId
     */
    public function lancarItensDoClienteDaMesa(int $sessaoMesaId, $clienteId): void
    {
        $this->lancarItensPedido(
            $this->idsDosItensDaMesa($sessaoMesaId, $clienteId),
            $clienteId === 'sem_cliente' ? null : (int) $clienteId,
        );
    }

    public function removerItensDaMesa(int $sessaoMesaId): void
    {
        $this->retirarItensPedido($this->idsDosItensDaMesa($sessaoMesaId));
    }

    /**
     * Chip da pessoa na mesa: lança os itens dela ainda livres ou, se todos
     * já estão nesta venda, retira.
     *
     * @param  int|'sem_cliente'  $clienteId
     */
    public function alternarClienteDaMesa(int $sessaoMesaId, $clienteId): void
    {
        $this->alternarItensPedido(
            $this->idsDosItensDaMesa($sessaoMesaId, $clienteId),
            $clienteId === 'sem_cliente' ? null : (int) $clienteId,
        );
    }

    /** Checkbox de um pedido (rodada da mesa): mesma regra do chip da pessoa. */
    public function alternarPedido(int $pedidoId): void
    {
        $this->alternarItensPedido($this->idsDosItensDoPedido($pedidoId));
    }

    /** Checkbox de um item: lança se estiver livre, retira se estiver nesta venda. */
    public function alternarItemPedido(int $itemPedidoId): void
    {
        $this->alternarItensPedido(collect([$itemPedidoId]));
    }

    /**
     * Itens ativos (INSERIDO, em pedido que conta na conta) de uma sessão de
     * mesa, opcionalmente só os de uma pessoa ('sem_cliente' = sem pessoa).
     *
     * @param  int|'sem_cliente'|null  $clienteId
     * @return Collection<int, int>
     */
    private function idsDosItensDaMesa(int $sessaoMesaId, $clienteId = null): Collection
    {
        return ItensPedido::query()
            ->whereHas('pedido', fn ($query) => $query
                ->where('pedido_sessao_mesa_id', $sessaoMesaId)
                ->whereNotIn('pedido_status', ContaMesa::STATUS_FORA_DA_CONTA))
            ->where('item_pedido_status', 'INSERIDO')
            ->when($clienteId === 'sem_cliente', fn ($query) => $query->whereNull('item_pedido_cliente_id'))
            ->when($clienteId !== null && $clienteId !== 'sem_cliente', fn ($query) => $query->where('item_pedido_cliente_id', $clienteId))
            ->orderBy('item_pedido_pedido_id')
            ->orderBy('id')
            ->pluck('id');
    }

    /** @return Collection<int, int> */
    private function idsDosItensDoPedido(int $pedidoId): Collection
    {
        return ItensPedido::where('item_pedido_pedido_id', $pedidoId)
            ->where('item_pedido_status', 'INSERIDO')
            ->orderBy('id')
            ->pluck('id');
    }

    /**
     * Lança os livres do grupo; se nenhum estiver livre, retira os que estão
     * nesta venda. Itens de outra venda nunca são tocados.
     *
     * @param  Collection<int, int>  $itemPedidoIds
     */
    private function alternarItensPedido(Collection $itemPedidoIds, ?int $clienteDaVenda = null): void
    {
        $temLivre = ItensPedido::whereIn('id', $itemPedidoIds)->whereNull('item_pedido_venda_id')->exists();

        $temLivre
            ? $this->lancarItensPedido($itemPedidoIds, $clienteDaVenda)
            : $this->retirarItensPedido($itemPedidoIds);
    }

    /**
     * Lança na venda os itens informados que ainda estão livres (INSERIDO,
     * sem venda, em pedido que conta na conta) e marca item_pedido_venda_id.
     * O whereNull + lockForUpdate garante que reclicar não soma de novo e que
     * dois caixas não lançam o mesmo item. Os ids vêm da tela: o filtro
     * aqui é o que vale.
     *
     * @param  Collection<int, int>|array<int, int>  $itemPedidoIds
     * @param  int|null  $clienteDaVenda  Cliente para a venda sem cliente; nulo = o do 1º item lançado
     */
    private function lancarItensPedido(Collection|array $itemPedidoIds, ?int $clienteDaVenda = null): int
    {
        $this->iniciarVendaSeNecessario();

        $itens = DB::transaction(function () use ($itemPedidoIds): Collection {
            $itens = ItensPedido::whereIn('id', collect($itemPedidoIds)->all())
                ->where('item_pedido_status', 'INSERIDO')
                ->whereNull('item_pedido_venda_id')
                ->whereHas('pedido', fn ($query) => $query->whereNotIn('pedido_status', ContaMesa::STATUS_FORA_DA_CONTA)->excetoAppParceiro())
                ->with('adicionaisItemPedido', 'produto', 'pedido.sessaoMesa')
                ->orderBy('item_pedido_pedido_id')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($itens->isEmpty()) {
                return $itens;
            }

            app(LancamentoItensVendaService::class)->lancarItens($this->venda, $itens);

            ItensPedido::whereIn('id', $itens->pluck('id'))
                ->update(['item_pedido_venda_id' => $this->vendaId]);

            return $itens;
        });

        if ($itens->isEmpty()) {
            return 0;
        }

        $primeiro = $itens->first();
        $this->preencherClienteSeVazio(
            $clienteDaVenda
                ?? $primeiro->item_pedido_cliente_id
                ?? $primeiro->pedido?->sessaoMesa?->sessao_mesa_cliente_id
                ?? $primeiro->pedido?->pedido_cliente_id
        );

        app(VendaService::class)->atualizarValoresdaVenda($this->vendaId);
        $this->marcarFiadoSePedidoFiado($itens->pluck('item_pedido_pedido_id')->unique());
        $this->lancarPagamentosDosPedidos($itens->pluck('item_pedido_pedido_id')->unique());
        $this->limparCachesDoCarrinho();

        return $itens->count();
    }

    /**
     * Pedido combinado como fiado / a prazo no atendimento (pedido_fiado): a
     * venda já abre como fiado. O caixa ainda pode desmarcar se o cliente
     * resolver pagar; o limite é revalidado na finalização.
     *
     * @param  Collection<int, int>  $pedidoIds
     */
    private function marcarFiadoSePedidoFiado(Collection $pedidoIds): void
    {
        if ($this->vendaFiado || ! Pedido::whereIn('id', $pedidoIds->filter())->where('pedido_fiado', true)->exists()) {
            return;
        }

        $this->vendaFiado = true;

        Notification::make()
            ->title('Pedido fiado / a prazo')
            ->body('A venda foi marcada como fiado: o saldo vira título a receber do cliente ao finalizar.')
            ->info()
            ->send();
    }

    /**
     * Retira da venda os itens informados que estão nela, abatendo a linha
     * de cada um, e os deixa livres de novo. O filtro por esta venda evita a
     * remoção cruzada (abater a linha mesclada de outro pedido nunca lançado).
     *
     * @param  Collection<int, int>|array<int, int>  $itemPedidoIds
     */
    private function retirarItensPedido(Collection|array $itemPedidoIds): int
    {
        if ($this->vendaId === null) {
            return 0;
        }

        $itens = ItensPedido::whereIn('id', collect($itemPedidoIds)->all())
            ->where('item_pedido_status', 'INSERIDO')
            ->where('item_pedido_venda_id', $this->vendaId)
            ->with('produto')
            ->get();

        DB::transaction(function () use ($itens): void {
            foreach ($itens as $item) {
                $this->removerItemPedidoDaVenda($item);
            }

            ItensPedido::whereIn('id', $itens->pluck('id'))
                ->update(['item_pedido_venda_id' => null, 'item_pedido_item_venda_id' => null]);

            $this->apagarPagamentosDosPedidos($itens->pluck('item_pedido_pedido_id')->unique());
        });

        app(VendaService::class)->atualizarValoresdaVenda($this->vendaId);
        $this->limparCachesDoCarrinho();

        return $itens->count();
    }

    /**
     * Situação de um item de pedido em relação a esta venda, para a tela:
     * livre, nesta venda, em outra venda aberta ou já paga. Usa a relação
     * venda carregada em mesas()/pedidosAvulsos().
     *
     * @return 'livre'|'nesta'|'outra'|'paga'
     */
    public function situacaoDoItem(ItensPedido $item): string
    {
        if ($item->item_pedido_venda_id === null) {
            return 'livre';
        }

        if ($this->vendaId !== null && $item->item_pedido_venda_id === $this->vendaId) {
            return 'nesta';
        }

        return $item->venda?->venda_status === 'FINALIZADA' ? 'paga' : 'outra';
    }

    public function podeDividirItem(ItensPedido $item): bool
    {
        return DivisaoItemPedidoService::podeOferecer($item);
    }

    /**
     * "Dividir" num item com mais de uma unidade: separa as unidades
     * escolhidas numa linha nova do pedido e já lança essa linha na venda.
     */
    public function dividirItemAction(): Action
    {
        return Action::make('dividirItem')
            ->label('Lançar parte do item')
            ->modalHeading('Lançar parte do item')
            ->modalDescription(function (array $arguments): ?string {
                $item = ItensPedido::with('produto')->find($arguments['item'] ?? null);

                return $item
                    ? $this->formatarQuantidade((float) $item->item_pedido_quantidade).'x '.$item->produto?->produto_descricao
                    : null;
            })
            ->modalSubmitActionLabel('Lançar')
            ->modalWidth('sm')
            ->schema(fn (array $arguments): array => [
                TextInput::make('quantidade')
                    ->label('Quantas unidades lançar nesta venda?')
                    ->integer()
                    ->required()
                    ->default(1)
                    ->minValue(1)
                    ->maxValue(max(1, (int) ceil((float) ItensPedido::whereKey($arguments['item'] ?? 0)->value('item_pedido_quantidade')) - 1)),
            ])
            ->action(function (array $data, array $arguments): void {
                $item = ItensPedido::find($arguments['item'] ?? null);
                if (! $item) {
                    return;
                }

                try {
                    $novo = app(DivisaoItemPedidoService::class)->dividir($item, (float) $data['quantidade']);
                } catch (ItemNaoDivisivelException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();

                    return;
                }

                $this->lancarItensPedido([$novo->id]);
            });
    }

    private function formatarQuantidade(float $quantidade): string
    {
        return rtrim(rtrim(number_format($quantidade, 3, ',', '.'), '0'), ',');
    }

    /**
     * Indica se todos os itens ativos (INSERIDO) de um pedido/mesa já estão
     * lançados na venda atual — usado para refletir o estado real do
     * checkbox "Lançado" na UI, sempre a partir do banco (nunca otimista).
     */
    public function itensEstaoLancadosNestaVenda($itensPedido): bool
    {
        // Sem venda ainda (vendaId null): "null === null" bateria pra
        // QUALQUER pedido nunca lançado (item_pedido_venda_id também null),
        // marcando o checkbox indevidamente — não existe venda pra estar
        // "lançado nela" antes dela existir.
        if ($this->vendaId === null) {
            return false;
        }

        // Itens já em outra venda (conta dividida) não contam: o grupo está
        // lançado quando todo o resto está nesta venda.
        $disponiveis = $itensPedido->filter(
            fn ($item) => $item->item_pedido_venda_id === null || $item->item_pedido_venda_id === $this->vendaId
        );

        return $disponiveis->isNotEmpty()
            && $disponiveis->every(fn ($item) => $item->item_pedido_venda_id === $this->vendaId);
    }

    // ── Aba Pedidos avulsos ─────────────────────────────────────────────────

    /**
     * Pedido de app de delivery parceiro fica de fora (D28), aqui e em
     * lancarItensPedido(): a venda dele nasce no "Retirado", com a forma do
     * canal e sem NFC-e; lançado no PDV, seria recebido de novo com outra forma.
     */
    #[Computed]
    public function pedidosAvulsos()
    {
        return Pedido::whereNotIn('pedido_status', ['INICIADO', 'CANCELADO', 'FINALIZADO'])
            ->when($this->buscaPedido, function ($query) {
                $termo = $this->buscaPedido;
                $query->where(function ($q) use ($termo) {
                    $q->where('id', 'like', "%{$termo}%")
                        ->orWhereHas('cliente', fn ($q2) => $q2->where('cliente_nome', 'like', "%{$termo}%"));
                });
            })
            ->with([
                'cliente',
                'item_pedido_pedido_id.produto.categoria',
                'item_pedido_pedido_id.adicionaisItemPedido.adicional',
                'item_pedido_pedido_id.cliente:id,cliente_nome',
                'item_pedido_pedido_id.venda:id,venda_status',
                'item_pedido_pedido_id' => function ($query) {
                    $query->where('item_pedido_status', 'INSERIDO');
                },
            ])
            // Some da lista quando todos os itens já estão em OUTRA venda.
            // Com parte livre (conta dividida) ou ligada à venda atual,
            // continua aparecendo pra o operador lançar/desmarcar.
            // Pedidos de mesa ficam só na aba Mesas.
            ->whereNull('pedido_sessao_mesa_id')
            ->excetoAppParceiro()
            ->where(fn ($query) => $query
                ->whereDoesntHave('item_pedido_pedido_id', fn ($q) => $q
                    ->where('item_pedido_status', 'INSERIDO')
                    ->whereNotNull('item_pedido_venda_id')
                    ->when($this->vendaId !== null, fn ($q) => $q->where('item_pedido_venda_id', '!=', $this->vendaId)))
                ->orWhereHas('item_pedido_pedido_id', fn ($q) => $q
                    ->where('item_pedido_status', 'INSERIDO')
                    ->where(fn ($q) => $q->whereNull('item_pedido_venda_id')
                        ->when($this->vendaId !== null, fn ($q) => $q->orWhere('item_pedido_venda_id', $this->vendaId)))))
            ->orderByDesc('id')
            ->get();
    }

    public function lancarPedidoAvulso(int $pedidoId): void
    {
        $this->lancarItensPedido(
            $this->idsDosItensDoPedido($pedidoId),
            Pedido::where('id', $pedidoId)->value('pedido_cliente_id'),
        );
    }

    public function removerPedidoAvulso(int $pedidoId): void
    {
        $this->retirarItensPedido($this->idsDosItensDoPedido($pedidoId));
    }

    // ── Helpers compartilhados (Mesas + Pedidos avulsos) ────────────────────
    // A cópia ItensPedido → ItensVenda (adicionarItensPedidoNaVenda) mora em
    // App\Services\LancamentoItensVendaService — extraída para ser
    // reaproveitada pelo webhook Stone, que não pode instanciar esta Page.

    private function somarTributosItemVenda(ItensVenda $itemVenda, $produto, float $valorTotal): void
    {
        $itemVenda->item_venda_valor_base_calculo += $valorTotal;
        $itemVenda->item_venda_valor_icms += ($valorTotal * $produto->produto_valor_percentual_icms) / 100;
        $itemVenda->item_venda_valor_pis += ($valorTotal * $produto->produto_valor_percentual_pis) / 100;
        $itemVenda->item_venda_valor_cofins += ($valorTotal * $produto->produto_valor_percentual_cofins) / 100;
        $itemVenda->item_venda_valor_total_tributos += ($valorTotal * ($produto->produto_valor_percentual_icms + $produto->produto_valor_percentual_pis + $produto->produto_valor_percentual_cofins)) / 100;
    }

    /**
     * Reverte um ItensPedido lançado na venda: abate a linha correspondente
     * em ItensVenda (e seus adicionais), removendo-a se a quantidade zerar.
     * Espelha o trecho comum de removerItensSessaoMesa/removerItensPedido (legado).
     */
    private function removerItemPedidoDaVenda(ItensPedido $item): void
    {
        // Pelo vínculo gravado no lançamento; a busca por produto/sabores só
        // para itens lançados antes dele (ou pela tela legada).
        $itemVenda = $item->item_pedido_item_venda_id
            ? ItensVenda::where('id', $item->item_pedido_item_venda_id)->where('item_venda_venda_id', $this->vendaId)->first()
            : null;
        $itemVenda ??= ItensVenda::correspondenteAoItemPedido($this->vendaId, $item);

        if (! $itemVenda) {
            return;
        }

        $itemVenda->item_venda_quantidade -= $item->item_pedido_quantidade;
        $itemVenda->item_venda_desconto -= $item->item_pedido_desconto;
        $itemVenda->item_venda_valor -= $item->item_pedido_valor;
        if ($item->item_pedido_cortesia) {
            $itemVenda->item_venda_valor_tabela = max(0, round((float) $itemVenda->item_venda_valor_tabela - (float) $item->item_pedido_desconto, 2));
        }
        $itemVenda->item_venda_quantidade_tributavel -= $item->item_pedido_quantidade;
        $itemVenda->item_venda_valor_base_calculo -= $item->item_pedido_valor;
        $itemVenda->item_venda_valor_icms -= ($item->item_pedido_valor * $item->produto->produto_valor_percentual_icms) / 100;
        $itemVenda->item_venda_valor_pis -= ($item->item_pedido_valor * $item->produto->produto_valor_percentual_pis) / 100;
        $itemVenda->item_venda_valor_cofins -= ($item->item_pedido_valor * $item->produto->produto_valor_percentual_cofins) / 100;
        $itemVenda->item_venda_valor_total_tributos = $itemVenda->item_venda_valor_icms + $itemVenda->item_venda_valor_pis + $itemVenda->item_venda_valor_cofins;
        $itemVenda->item_venda_valor_adicionais = max(0, round((float) $itemVenda->item_venda_valor_adicionais - (float) $item->item_pedido_valor_adicionais, 2));

        if ($itemVenda->item_venda_quantidade <= 0) {
            AdicionaisItemVenda::where('aiv_item_venda_id', $itemVenda->id)->delete();
            $itemVenda->delete();

            return;
        }

        $adicionaisPedido = AdicionaisItemPedido::where('aip_item_pedido_id', $item->id)->get();
        foreach ($adicionaisPedido as $adicionalPedido) {
            $adicionalVenda = AdicionaisItemVenda::where('aiv_item_venda_id', $itemVenda->id)
                ->where('aiv_adicional_id', $adicionalPedido->aip_adicional_id)
                ->first();

            if (! $adicionalVenda) {
                continue;
            }

            $adicionalVenda->aiv_quantidade -= $adicionalPedido->aip_quantidade;
            $adicionalVenda->aiv_valor_total -= $adicionalPedido->aip_valor_total;

            if ($adicionalVenda->aiv_quantidade <= 0) {
                $adicionalVenda->delete();
            } else {
                $adicionalVenda->save();
            }
        }

        $itemVenda->save();
    }

    private function limparCachesDoCarrinho(): void
    {
        unset($this->itensCarrinho, $this->venda, $this->mesas, $this->pedidosAvulsos, $this->taxaServicoDasMesas);
    }

    // ── Taxa de serviço das mesas ───────────────────────────────────────────

    /** Taxa que as mesas lançadas gerariam, mesmo se o caixa tirou a taxa. */
    #[Computed]
    public function taxaServicoDasMesas(): float
    {
        return $this->vendaId === null ? 0.0 : ContaMesa::taxaServicoDaVenda($this->vendaId);
    }

    /**
     * Cortesia (liga/desliga) numa linha do carrinho: sai do estoque, não é
     * cobrada nem vai para a NFC-e. Linha que veio de pedido passa pelo item do
     * pedido (retira da venda, muda, lança de novo) para a cortesia ficar no
     * pedido; linha avulsa do caixa muda direto (CortesiaService).
     */
    public function cortesiaLinhaAction(): Action
    {
        return Action::make('cortesiaLinha')
            ->modalHeading(fn (array $arguments): string => (ItensVenda::find($arguments['item'] ?? null)?->item_venda_cortesia ? 'Desfazer cortesia' : 'Dar item de cortesia'))
            ->modalDescription('Cortesia sai do estoque, mas não é cobrada e não entra na nota fiscal.')
            ->modalSubmitActionLabel('Confirmar')
            ->color('warning')
            ->modalWidth('sm')
            ->schema(fn (): array => [
                TextInput::make('motivo')->label('Motivo')->required()->maxLength(255),
                ...$this->camposAutorizacao(AcaoAutorizadaEnum::CONCEDER_CORTESIA),
            ])
            ->action(function (array $data, array $arguments): void {
                $linha = ItensVenda::where('item_venda_venda_id', $this->vendaId)->find($arguments['item'] ?? null);
                if (! $linha) {
                    return;
                }

                $this->executarAutorizado(
                    fn () => $this->alternarCortesiaDaLinha($linha, Auth::user(), $data['autorizador_id'] ?? null, $data['pin'] ?? null, $data['motivo']),
                    $linha->item_venda_cortesia ? 'Cortesia desfeita.' : 'Cortesia concedida.',
                );

                // Cortesia sai da base do Desconto no Pedido (mínimo e rateio).
                $this->reaplicarDescontoPedido();
                app(VendaService::class)->atualizarValoresdaVenda($this->vendaId);
                $this->limparCachesDoCarrinho();
            });
    }

    private function alternarCortesiaDaLinha(ItensVenda $linha, User $usuario, ?int $autorizadorId, ?string $pin, string $motivo): void
    {
        $cortesia = app(CortesiaService::class);
        $itensPedido = $this->itensPedidoDaLinha($linha);

        if ($itensPedido->isEmpty()) {
            $cortesia->alternarLinhaDaVenda($linha, $usuario, $autorizadorId, $pin, $motivo);

            return;
        }

        $viraCortesia = ! $linha->item_venda_cortesia;
        $ids = $itensPedido->all();

        $this->retirarItensPedido($ids);

        try {
            foreach (ItensPedido::whereIn('id', $ids)->get() as $item) {
                $viraCortesia
                    ? $cortesia->concederItem($item, $usuario, $autorizadorId, $pin, $motivo)
                    : $cortesia->desfazerItem($item, $usuario, $autorizadorId, $pin, $motivo);
            }
        } finally {
            // Mesmo se a autorização falhar, o item volta para a venda como estava.
            $this->lancarItensPedido($ids);
        }
    }

    public function removerTaxaServicoAction(): Action
    {
        return Action::make('removerTaxaServico')
            ->label('Tirar taxa de serviço')
            ->modalSubmitActionLabel('Tirar taxa')
            ->color('danger')
            ->modalWidth('sm')
            ->schema(fn (): array => [
                TextInput::make('motivo')->label('Motivo')->maxLength(255),
                ...$this->camposAutorizacao(AcaoAutorizadaEnum::REMOVER_TAXA_SERVICO),
            ])
            ->action(function (array $data): void {
                $venda = $this->venda;
                if (! $venda) {
                    return;
                }

                $this->executarAutorizado(fn () => app(TaxaServicoVendaService::class)->remover(
                    $venda, Auth::user(),
                    $data['autorizador_id'] ?? null, $data['pin'] ?? null, $data['motivo'] ?? null,
                ), 'Taxa de serviço retirada.');

                $this->limparCachesDoCarrinho();
            });
    }

    public function restaurarTaxaServico(): void
    {
        $venda = $this->venda;
        if (! $venda) {
            return;
        }

        $this->executarAutorizado(
            fn () => app(TaxaServicoVendaService::class)->restaurar($venda),
            'Taxa de serviço incluída.',
        );

        $this->limparCachesDoCarrinho();
    }

    // ── Modal Cliente ────────────────────────────────────────────────────────

    public function abrirModalCliente(): void
    {
        $this->modalClienteAberta = true;
    }

    public function fecharModalCliente(): void
    {
        $this->modalClienteAberta = false;
        $this->buscaCliente = '';
        $this->clienteAdHocNome = null;
        $this->clienteAdHocCpf = null;
        $this->clienteAdHocCnpj = null;
        $this->clienteAdHocTelefone = null;
        $this->clienteAdHocEmail = null;
        $this->resetErrorBag();
    }

    #[Computed]
    public function clientesEncontrados()
    {
        if (trim($this->buscaCliente) === '') {
            return collect();
        }

        // Telefone é comparado só pelos dígitos (a maioria dos cadastros vem
        // do celular do cliente, geralmente digitado com formatação diferente
        // do que está salvo).
        $somenteDigitos = preg_replace('/\D/', '', $this->buscaCliente);

        return Cliente::where('cliente_nome', 'like', "%{$this->buscaCliente}%")
            ->orWhere('cliente_cpf', 'like', "%{$this->buscaCliente}%")
            ->orWhere('cliente_cnpj', 'like', "%{$this->buscaCliente}%")
            ->when($somenteDigitos !== '', fn ($q) => $q->orWhere(fn ($w) => $w->buscarPorTelefone($somenteDigitos)))
            ->orderBy('cliente_nome')
            ->limit(20)
            ->get();
    }

    public function selecionarCliente(int $clienteId): void
    {
        $this->iniciarVendaSeNecessario();

        Venda::find($this->vendaId)?->update(['venda_cliente_id' => $clienteId]);
        $this->fecharModalCliente();
    }

    public function removerClienteDaVenda(): void
    {
        $venda = Venda::find($this->vendaId);
        if (! $venda) {
            return;
        }

        $venda->update(['venda_cliente_id' => null]);
        unset($this->venda);
    }

    public function salvarClienteAdHoc(): void
    {
        try {
            $cliente = app(FinalizacaoVendaService::class)->resolverClienteAdHoc([
                'nome' => $this->clienteAdHocNome,
                'cpf' => $this->clienteAdHocCpf,
                'cnpj' => $this->clienteAdHocCnpj,
                'telefone' => $this->clienteAdHocTelefone,
                'email' => $this->clienteAdHocEmail,
            ]);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->getMessageBag());

            return;
        }

        $this->iniciarVendaSeNecessario();

        Venda::find($this->vendaId)?->update(['venda_cliente_id' => $cliente->id]);
        $this->fecharModalCliente();
    }

    // ── Modal Pagamento ──────────────────────────────────────────────────────

    #[Computed]
    public function opcoesPagamento()
    {
        return OpcoesPagamento::recebidasNaLoja()->get();
    }

    #[Computed]
    public function cartoes()
    {
        return CartoesPagamento::all();
    }

    /** Maquininhas para o pagamento em cartão/pix lançado à mão (taxa da adquirente). */
    #[Computed]
    public function maquininhas()
    {
        return Maquininha::orderBy('nome')->pluck('nome', 'id');
    }

    /** Maquininhas Stone com número de série — opções do modal de cobrança integrada. */
    #[Computed]
    public function maquininhasStone()
    {
        return Maquininha::stoneDisponivel()->orderBy('nome')->pluck('nome', 'id');
    }

    /** Existe ao menos uma forma de pagamento integrada à Stone cadastrada. */
    #[Computed]
    public function temFormaStone(): bool
    {
        return OpcoesPagamento::where('opcaopag_stone_integrada', true)->exists();
    }

    #[Computed]
    public function pagamentosLancados()
    {
        // Sem venda ainda (criação lazy): where('...', null) do Eloquent vira
        // whereNull, o que traria pagamentos órfãos (pg_venda_venda_id nulo,
        // existentes na base) em vez de uma lista vazia.
        if ($this->vendaId === null) {
            return collect();
        }

        return PagamentosVenda::with(['opcaoPagamento', 'cartao', 'pagamentoPedido'])
            ->where('pg_venda_venda_id', $this->vendaId)
            ->get();
    }

    /** Quanto ainda falta para cobrir o total da venda (nunca negativo). */
    #[Computed]
    public function valorRestante(): float
    {
        if (! $this->venda) {
            return 0.0;
        }

        return max(0, round((float) $this->venda->venda_valor_total - (float) $this->venda->venda_valor_pago, 2));
    }

    /** Saldo das cobranças Stone pendentes da venda (solicitado − já pago). */
    #[Computed]
    public function valorAguardandoMaquininha(): float
    {
        return $this->venda ? SaldoVenda::aguardandoNaMaquininha($this->venda) : 0.0;
    }

    /** O que ainda pode ir para a maquininha: restante − o que já aguarda nela (mesma conta do servidor ao enviar). */
    #[Computed]
    public function valorDevidoStone(): float
    {
        return $this->venda ? app(StoneRecebimentoService::class)->valorDevido($this->venda) : 0.0;
    }

    /** Recebido a mais que o total e ainda sem destino (não virou haver). */
    #[Computed]
    public function excedenteVenda(): float
    {
        return $this->venda ? SaldoVenda::excedente($this->venda) : 0.0;
    }

    /** Pedidos cujos itens já estão lançados nesta venda (via item_pedido_venda_id). */
    #[Computed]
    public function pedidosLancadosNestaVenda()
    {
        if ($this->vendaId === null) {
            return collect();
        }

        return Pedido::whereHas('item_pedido_pedido_id', function ($query) {
            $query->where('item_pedido_venda_id', $this->vendaId);
        })->get();
    }

    /**
     * Sugestão (não vinculante) de forma de pagamento a partir do texto livre
     * do(s) pedido(s) lançados — o Pedido não tem valor por forma de
     * pagamento (só pedido_descricao_pagamento/pedido_observacao_pagamento em
     * texto), então isso nunca cria um PagamentosVenda sozinho, só pré-marca
     * a opção no modal quando o texto bate com exatamente uma OpcoesPagamento
     * cadastrada, e mostra a observação como lembrete pro operador.
     */
    #[Computed]
    public function sugestaoPagamentoPedido(): ?array
    {
        // Pedido cujas formas combinadas já viraram pagamentos (lancarPagamentosDosPedidos) não sugere de novo.
        $pedidosComPagamentoLancado = PagamentosVenda::where('pg_venda_venda_id', $this->vendaId)
            ->join('pagamentos_pedidos', 'pagamentos_pedidos.id', '=', 'pagamentos_vendas.pg_venda_pagamento_pedido_id')
            ->pluck('pagamentos_pedidos.pg_pedido_pedido_id');

        $descricoes = $this->pedidosLancadosNestaVenda
            ->whereNotIn('id', $pedidosComPagamentoLancado)
            ->pluck('pedido_descricao_pagamento')
            ->filter()
            ->map(fn ($d) => trim($d))
            ->filter()
            ->unique();

        $observacoes = $this->pedidosLancadosNestaVenda
            ->pluck('pedido_observacao_pagamento')
            ->filter()
            ->map(fn ($o) => trim($o))
            ->filter()
            ->unique()
            ->values();

        $opcaoSugerida = null;
        if ($descricoes->count() === 1) {
            $opcaoSugerida = OpcoesPagamento::whereRaw('LOWER(opcaopag_nome) = ?', [mb_strtolower($descricoes->first())])->first();
        }

        if ($opcaoSugerida === null && $observacoes->isEmpty()) {
            return null;
        }

        return [
            'opcao_id' => $opcaoSugerida?->id,
            'descricao' => $descricoes->count() === 1 ? $descricoes->first() : null,
            'observacoes' => $observacoes,
        ];
    }

    public function abrirModalPagamento(): void
    {
        // Pré-preenche com o restante a pagar — mesmo comportamento do
        // modal de pagamento do blade legado (preencherRecebidoComRestante()).
        $this->valorPagamento = $this->valorRestante;
        $this->modalPagamentoAberta = true;
        $this->resetErrorBag('valorPagamento');

        $sugestao = $this->sugestaoPagamentoPedido;
        if ($sugestao && $sugestao['opcao_id'] && $this->opcaoPagamentoSelecionadaId === null) {
            $this->opcaoPagamentoSelecionadaId = $sugestao['opcao_id'];
        }

        $this->maquininhaPagamentoId ??= Maquininha::padrao()?->id;
        $this->formaTroco ??= $this->trocoPadraoDaOpcao();
        $this->restaurarModoRecebimento();
    }

    /** Trocar a forma no modal volta o troco para o padrão da forma nova. */
    public function updatedOpcaoPagamentoSelecionadaId(): void
    {
        $this->formaTroco = $this->trocoPadraoDaOpcao();
        $this->limparCarteira();
        $this->restaurarModoRecebimento();

        // Em haver: já sugere o máximo que o saldo do cliente cobre.
        if ($this->opcaoPagamentoSelecionadaId && OpcoesPagamento::find($this->opcaoPagamentoSelecionadaId)?->ehHaverCliente()) {
            $this->valorPagamento = $this->haverDoCliente['limite'] ?? 0.0;
            $this->valorPagoPeloCliente = 0;

            return;
        }

        // Forma que o Desconto no Pedido não aceita: o desconto sai ao
        // registrar, então o valor sugerido já é o restante sem ele.
        if ($this->pagamentoEmEdicaoId === null) {
            $semDesconto = round($this->valorRestante + ($this->avisoDescontoPedidoPagamento['valor'] ?? 0), 2);
            $comDesconto = $this->valorRestante;
            $atual = round((float) $this->valorPagamento, 2);

            if (abs($atual - $comDesconto) < 0.005 || abs($atual - $semDesconto) < 0.005) {
                $this->valorPagamento = $this->avisoDescontoPedidoPagamento ? $semDesconto : $comDesconto;
            }
        }
    }

    /**
     * Desconto no Pedido da venda que não vale para a forma escolhida no
     * modal de pagamento: ao registrar, ele sai e o total sobe.
     *
     * @return array{nome: string, valor: float, formas: string}|null
     */
    #[Computed]
    public function avisoDescontoPedidoPagamento(): ?array
    {
        if (! $this->opcaoPagamentoSelecionadaId || ! $this->venda) {
            return null;
        }

        $desconto = app(PromocaoDescontoPedidoService::class)->descontoDaVenda($this->venda);
        $promocao = $desconto['promocao'];

        if (! $promocao || $desconto['total'] <= 0 || $promocao->pagamentoAceito([(int) $this->opcaoPagamentoSelecionadaId])) {
            return null;
        }

        return ['nome' => $promocao->pdp_nome, 'valor' => $desconto['total'], 'formas' => $promocao->textoPagamentos()];
    }

    /**
     * Desconto no Pedido da venda (linhas avulsas do caixa) para o resumo.
     *
     * @return array{nome: string, valor: float}|null
     */
    #[Computed]
    public function descontoPedidoDaVenda(): ?array
    {
        $desconto = app(PromocaoDescontoPedidoService::class)->descontoDaVenda($this->venda);

        return $desconto['promocao'] && $desconto['total'] > 0
            ? ['nome' => $desconto['promocao']->pdp_nome, 'valor' => $desconto['total']]
            : null;
    }

    /** Refaz o Desconto no Pedido nas linhas avulsas (ver PromocaoDescontoPedidoService::reaplicarNaVenda). */
    private function reaplicarDescontoPedido(): void
    {
        $venda = $this->vendaId ? Venda::find($this->vendaId) : null;

        if ($venda) {
            app(PromocaoDescontoPedidoService::class)->reaplicarNaVenda($venda);
        }

        unset($this->descontoPedidoDaVenda, $this->avisoDescontoPedidoPagamento);
    }

    /**
     * Forma que o Desconto no Pedido não aceita: o desconto sai antes de
     * gravar o pagamento e o total da venda sobe.
     */
    private function tirarDescontoPedidoSeFormaNaoAceita(Venda $venda, OpcoesPagamento $opcaoPagamento): Venda
    {
        if (! $venda->venda_promocao_desconto_id) {
            return $venda;
        }

        app(PromocaoDescontoPedidoService::class)->reaplicarNaVenda($venda, [$opcaoPagamento->id]);

        if ($venda->refresh()->venda_promocao_desconto_id) {
            return $venda;
        }

        app(VendaService::class)->atualizarValoresdaVenda($venda->id);
        $this->limparCachesDoCarrinho();
        unset($this->valorRestante, $this->descontoPedidoDaVenda, $this->avisoDescontoPedidoPagamento);

        return $venda->refresh();
    }

    /** A escolha só aparece para forma que permite Stone com maquininha Connect cadastrada; fora disso, sempre manual. */
    private function podeEscolherModoRecebimento(): bool
    {
        $opcao = $this->opcaoPagamentoSelecionadaId ? OpcoesPagamento::find($this->opcaoPagamentoSelecionadaId) : null;

        return $opcao !== null
            && $opcao->permiteCobrarStone()
            && ! $opcao->ehCarteiraInfluenciador()
            && ! $opcao->ehHaverCliente()
            && $this->pagamentoEmEdicaoId === null
            && $this->maquininhasStone->isNotEmpty();
    }

    #[Computed]
    public function escolhaModoRecebimentoVisivel(): bool
    {
        return $this->podeEscolherModoRecebimento();
    }

    /** Última escolha do operador (por sessão) vale só onde a escolha existe; o padrão é lançar manual. */
    private function restaurarModoRecebimento(): void
    {
        $lembrado = session('stone_modo_recebimento.'.Auth::id(), 'manual');

        $this->modoRecebimento = $this->podeEscolherModoRecebimento() && $lembrado === 'stone' ? 'stone' : 'manual';
    }

    public function updatedModoRecebimento(): void
    {
        if (! in_array($this->modoRecebimento, ['manual', 'stone'], true)) {
            $this->modoRecebimento = 'manual';
        }

        session(['stone_modo_recebimento.'.Auth::id() => $this->modoRecebimento]);
    }

    private function limparCarteira(): void
    {
        $this->codigoCarteira = '';
        $this->codigoCarteiraId = null;
        $this->carteiraInfo = null;
        $this->resetErrorBag('codigoCarteira');
    }

    /** Confere o código de resgate do influenciador e mostra nome, saldo e o máximo que dá para consumir. */
    public function verificarCodigoCarteira(): void
    {
        $this->resetErrorBag('codigoCarteira');
        $this->codigoCarteiraId = null;
        $this->carteiraInfo = null;

        try {
            $codigo = app(CodigoResgateService::class)->consultar($this->codigoCarteira, Auth::id());
        } catch (CarteiraInfluenciadorException $e) {
            $this->addError('codigoCarteira', $e->getMessage());

            return;
        } catch (PagamentoAcimaDoSaldoException $e) {
            $this->addError('valorPagamento', $e->getMessage());

            return;
        }

        $limite = app(ConsumoCarteiraService::class)->limite($codigo, $this->valorRestante);

        $this->codigoCarteiraId = $codigo->id;
        $this->carteiraInfo = [
            'nome' => $codigo->influenciador->influenciador_nome,
            'saldo' => app(CarteiraInfluenciadorService::class)->saldo($codigo->cr_influenciador_id),
            'limite' => $limite,
        ];
        $this->valorPagamento = $limite;
        $this->valorPagoPeloCliente = $limite;
    }

    private function trocoPadraoDaOpcao(): string
    {
        $opcao = $this->opcaoPagamentoSelecionadaId ? OpcoesPagamento::find($this->opcaoPagamentoSelecionadaId) : null;

        return ($opcao?->opcaopag_troco_padrao ?? FormaTrocoEnum::Dinheiro)->value;
    }

    public function fecharModalPagamento(): void
    {
        $this->modalPagamentoAberta = false;
        $this->opcaoPagamentoSelecionadaId = null;
        $this->cartaoId = null;
        $this->maquininhaPagamentoId = null;
        $this->numeroAutorizacaoCartao = null;
        $this->valorPagamento = 0;
        $this->valorPagoPeloCliente = 0;
        $this->formaTroco = null;
        $this->pagamentoEmEdicaoId = null;
        $this->stoneMaquininhaId = null;
        $this->modoRecebimento = 'manual';
        $this->limparCarteira();
    }

    // ── Cobrança na maquininha Stone ─────────────────────────────────────────

    /**
     * Manda a cobrança da venda para uma maquininha Stone (modelo Listado) e
     * abre o modal de acompanhamento. O PagamentosVenda só é criado quando o
     * webhook charge.paid chega (ver StoneRecebimentoService).
     */
    public function iniciarCobrancaStone(OpcoesPagamento $opcao, Venda $venda): void
    {
        $this->resetErrorBag('valorPagamento');

        $stone = app(StoneRecebimentoService::class);
        $valor = round((float) $this->valorPagamento, 2);

        // Restante da venda menos o que já aguarda na maquininha (outras cobranças pendentes).
        $devido = $stone->valorDevido($venda->fresh());

        if ($valor <= 0 || $valor > $devido + 0.005) {
            $this->addError('valorPagamento', 'Informe um valor entre R$ 0,01 e R$ '.number_format($devido, 2, ',', '.').' (restante da venda menos o que já aguarda na maquininha).');

            return;
        }

        $maquininha = $this->stoneMaquininhaId ? Maquininha::find($this->stoneMaquininhaId) : null;
        if (! $maquininha) {
            $this->addError('valorPagamento', 'Selecione a maquininha que vai receber a cobrança.');

            return;
        }

        try {
            $pedido = $stone->iniciarCobranca($venda, $opcao, $maquininha, $valor, StonePedidoModo::Direto);
        } catch (StoneConnectException $e) {
            $this->abrirModalStoneComErro($e);
            $this->fecharModalPagamento();

            return;
        }

        $this->stonePedidoId = $pedido->id;
        $this->stoneStatusModal = 'aguardando';
        $this->stoneErroModal = null;
        $this->modalStoneAberta = true;
        $this->fecharModalPagamento();
    }

    /** Falha no envio: recusa comprovada vira 'erro'; resultado desconhecido vira 'indeterminado' e acompanha o registro para reconsultar. */
    private function abrirModalStoneComErro(StoneConnectException $e): void
    {
        $indeterminado = $e instanceof StoneResultadoDesconhecidoException;

        $this->stonePedidoId = $indeterminado ? $e->stonePedidoId() : null;
        $this->stoneStatusModal = $indeterminado ? 'indeterminado' : 'erro';
        $this->stoneErroModal = $e->getMessage();
        $this->modalStoneAberta = true;
    }

    /**
     * Lança UM pedido Listado com o valor restante da venda — o pedido entra na
     * lista do POS para o operador/entregador selecionar e o cliente pagar
     * (crédito, débito ou PIX escolhidos na maquininha). A forma de pagamento do
     * lançamento é resolvida quando o webhook charge.paid chega.
     */
    public function abrirModalStoneTotal(): void
    {
        $this->stoneTotalMaquininhaId = null;
        $this->resetErrorBag('stoneTotal');
        $this->modalStoneTotalAberta = true;
    }

    public function fecharModalStoneTotal(): void
    {
        $this->modalStoneTotalAberta = false;
        $this->stoneTotalMaquininhaId = null;
        $this->resetErrorBag('stoneTotal');
    }

    public function lancarPedidoTotalStone(): void
    {
        $this->resetErrorBag('stoneTotal');

        $venda = Venda::find($this->vendaId);
        if (! $venda) {
            return;
        }

        $stone = app(StoneRecebimentoService::class);

        if ($stone->valorDevido($venda) <= 0) {
            $this->addError('stoneTotal', 'Não há saldo restante para cobrar na maquininha.');

            return;
        }

        $maquininha = $this->stoneTotalMaquininhaId ? Maquininha::find($this->stoneTotalMaquininhaId) : null;
        if (! $maquininha) {
            $this->addError('stoneTotal', 'Selecione a maquininha que vai receber o pedido.');

            return;
        }

        try {
            // Sem valor: cobra o devido (restante menos o que já aguarda na maquininha).
            $pedido = $stone->iniciarCobranca($venda, null, $maquininha, null, StonePedidoModo::Listado);
        } catch (StoneConnectException $e) {
            $this->fecharModalStoneTotal();
            $this->abrirModalStoneComErro($e);

            return;
        }

        $this->fecharModalStoneTotal();
        $this->stonePedidoId = $pedido->id;
        $this->stoneStatusModal = 'aguardando';
        $this->stoneErroModal = null;
        $this->modalStoneAberta = true;
    }

    /** Chamado via wire:poll enquanto o modal está 'aguardando'. */
    public function verificarStatusStone(): void
    {
        $pedido = $this->stonePedidoId ? StonePedido::find($this->stonePedidoId) : null;
        if (! $pedido) {
            return;
        }

        if ($pedido->stp_status === StonePedidoStatus::Pago) {
            $this->stoneStatusModal = 'pago';
            $this->recarregarPagamentos();

            // Maquininha quitou a venda: finaliza pelo mesmo caminho do botão
            // Finalizar (NFC-e automática e próxima venda). Pagamento parcial
            // fica no modal para o caixa receber o restante.
            if ($this->vendaQuitada()) {
                $this->modalStoneAberta = false;
                $this->stoneStatusModal = null;
                $this->stonePedidoId = null;

                $this->finalizarVenda();
            }

            return;
        }

        if ($pedido->stp_status === StonePedidoStatus::Falha) {
            $this->definirErroStone($pedido->stp_erro ?: 'Não foi possível enviar a cobrança para a maquininha.');

            return;
        }

        if ($pedido->stp_status === StonePedidoStatus::Indeterminado) {
            $this->stoneStatusModal = 'indeterminado';
            $this->stoneErroModal ??= $pedido->stp_erro;

            return;
        }

        if (in_array($pedido->stp_status, [StonePedidoStatus::Cancelado, StonePedidoStatus::Estornado], true)) {
            $this->stoneStatusModal = 'cancelado';

            return;
        }

        if ($pedido->stp_status === StonePedidoStatus::PagoParcial) {
            // Listado permite mais de um cartão — segue aguardando o restante.
            $this->recarregarPagamentos();
        }
    }

    public function cancelarCobrancaStone(): void
    {
        $pedido = $this->stonePedidoId ? StonePedido::find($this->stonePedidoId) : null;
        if (! $pedido) {
            return;
        }

        try {
            app(StoneRecebimentoService::class)->cancelarCobranca($pedido);
            $this->stoneStatusModal = 'cancelado';
        } catch (StoneConnectException $e) {
            $this->definirErroStone($e->getMessage());
        }
    }

    /** Cobranças na maquininha ainda abertas nesta venda (aguardando, pagas em parte ou de resultado desconhecido). */
    #[Computed]
    public function cobrancasStoneAbertas(): \Illuminate\Database\Eloquent\Collection
    {
        return StonePedido::where('stp_venda_id', $this->vendaId)
            ->whereIn('stp_status', StonePedidoStatus::valoresPendentes())
            ->with('maquininha')
            ->latest('id')
            ->get();
    }

    /** Cobrança em acompanhamento no modal, lida do banco a cada renderização. */
    public function cobrancaStoneAtual(): ?StonePedido
    {
        return $this->stonePedidoId ? StonePedido::with('maquininha')->find($this->stonePedidoId) : null;
    }

    /** Reabre o modal de uma cobrança aberta (o caixa fechou o modal e precisa concluir, cancelar ou encerrar). */
    public function abrirCobrancaStone(int $stonePedidoId): void
    {
        $pedido = StonePedido::where('stp_venda_id', $this->vendaId)->whereKey($stonePedidoId)->first();

        if (! $pedido || ! $pedido->stp_status->pendente()) {
            return;
        }

        $indeterminado = $pedido->stp_status === StonePedidoStatus::Indeterminado;

        $this->stonePedidoId = $pedido->id;
        $this->stoneStatusModal = $indeterminado ? 'indeterminado' : 'aguardando';
        $this->stoneErroModal = $indeterminado ? $pedido->stp_erro : null;
        $this->modalStoneAberta = true;
    }

    /**
     * Parte já passou na maquininha e o restante foi pago em outra forma (dinheiro,
     * outra maquininha): fecha o pedido na Stone com o que foi pago, para a venda
     * poder ser finalizada e o pedido não ficar listado no POS.
     */
    public function encerrarRestanteStone(): void
    {
        $pedido = $this->cobrancaStoneAtual();
        if (! $pedido) {
            return;
        }

        try {
            app(StoneRecebimentoService::class)->encerrarRestante($pedido);
        } catch (StoneConnectException $e) {
            $this->definirErroStone($e->getMessage());

            return;
        }

        $this->recarregarPagamentos();
        $this->stoneStatusModal = 'encerrado';
    }

    /** Resultado desconhecido: pergunta à Stone (ou repete o envio com a mesma chave) e volta ao acompanhamento normal. */
    public function reconsultarCobrancaStone(): void
    {
        $pedido = $this->stonePedidoId ? StonePedido::find($this->stonePedidoId) : null;
        if (! $pedido) {
            return;
        }

        try {
            app(StoneRecebimentoService::class)->reconsultar($pedido);
        } catch (StoneConnectException $e) {
            $this->stoneErroModal = $e->getMessage();

            return;
        }

        $this->stoneErroModal = null;
        $this->stoneStatusModal = 'aguardando';
        $this->verificarStatusStone();
    }

    public function fecharModalStone(): void
    {
        $pago = $this->stoneStatusModal === 'pago';

        $this->modalStoneAberta = false;
        $this->stoneStatusModal = null;
        $this->stoneErroModal = null;
        $this->stonePedidoId = null;

        $this->recarregarPagamentos();

        // Pagamento parcial: a venda segue em tela para o caixa lançar o
        // restante. Só sai para a próxima venda pelo caminho da finalização
        // (NFC-e automática e redirect), nunca por um redirect solto.
        if ($pago && $this->vendaQuitada()) {
            $this->finalizarVenda();
        }
    }

    private function vendaQuitada(): bool
    {
        $venda = Venda::find($this->vendaId);

        return $venda !== null
            && $venda->venda_status === 'INICIADA'
            && round((float) $venda->venda_valor_total - (float) $venda->venda_valor_pago, 2) <= 0;
    }

    private function definirErroStone(string $mensagem): void
    {
        $this->stoneStatusModal = 'erro';
        $this->stoneErroModal = $mensagem;
    }

    private function recarregarPagamentos(): void
    {
        unset($this->pagamentosLancados, $this->venda, $this->valorRestante, $this->cobrancasStoneAbertas);
    }

    /**
     * Abre o modal de pagamento pré-preenchido com os dados de um pagamento
     * já lançado, pra correção (ex.: caixa errou a forma de pagamento ou o
     * valor). `registrarPagamento()` detecta `pagamentoEmEdicaoId` e troca o
     * registro antigo pelo novo em vez de simplesmente somar mais um.
     */
    public function editarPagamento(int $pagamentoId): void
    {
        $pagamento = PagamentosVenda::find($pagamentoId);
        if (! $pagamento) {
            return;
        }

        if ($pagamento->pg_venda_tipo_integracao === 'integrated') {
            Notification::make()->title('Pagamento da maquininha Stone não se edita')->body('O valor e a forma vêm da maquininha. Para desfazer, estorne na Stone.')->warning()->send();

            return;
        }

        if ($pagamento->opcaoPagamento?->opcaopag_carteira_influenciador) {
            Notification::make()->title('Pagamento com carteira não se edita')->body('Remova o pagamento (o saldo volta à carteira) e lance de novo com um código novo.')->warning()->send();

            return;
        }

        $this->pagamentoEmEdicaoId = $pagamento->id;
        $this->modoRecebimento = 'manual';
        $this->opcaoPagamentoSelecionadaId = $pagamento->pg_venda_opcaopagamento_id;
        $this->cartaoId = $pagamento->pg_venda_cartao_id;
        $this->maquininhaPagamentoId = $pagamento->pg_venda_maquininha_id;
        $this->numeroAutorizacaoCartao = $pagamento->pg_venda_numero_autorizacao_cartao;
        $this->valorPagamento = (float) $pagamento->pg_venda_valor_pagamento;
        $this->valorPagoPeloCliente = (float) $pagamento->pg_venda_valor_pago_pelo_cliente;
        $this->formaTroco = $pagamento->pg_venda_forma_troco?->value ?? $this->trocoPadraoDaOpcao();
        $this->modalPagamentoAberta = true;
        $this->resetErrorBag('valorPagamento');
    }

    /**
     * Registra um pagamento (parcial ou total) da venda. Espelha
     * PagamentosVendaController::store (legado) — mantém a mesma mutação
     * manual dos totais da venda (não delega a VendaService::atualizarValoresdaVenda,
     * que não soma acréscimo/desconto de pagamento ao total; unificar os dois
     * cálculos afetaria o valor total cobrado/faturado e fica fora do escopo
     * desta migração de UI). Em modo de edição, primeiro estorna o pagamento
     * antigo (mesmo caminho de removerPagamento) antes de aplicar o novo —
     * evita duplicar a matemática de acréscimo/desconto/troco.
     */
    public function registrarPagamento(): void
    {
        $this->resetErrorBag('valorPagamento');

        $opcaoPagamento = OpcoesPagamento::find($this->opcaoPagamentoSelecionadaId);
        if (! $opcaoPagamento) {
            return;
        }

        $venda = Venda::find($this->vendaId);
        if (! $venda) {
            return;
        }

        // "Cobrar na Stone": em vez de gravar o pagamento aqui, manda a
        // cobrança para o POS e espera o webhook charge.paid. O modo vem do
        // estado da tela, então o servidor revalida: forma que não permite,
        // edição de pagamento e carteira de influenciador são sempre manuais.
        if ($this->modoRecebimento === 'stone') {
            if (! $opcaoPagamento->permiteCobrarStone() || $opcaoPagamento->ehCarteiraInfluenciador() || $opcaoPagamento->ehHaverCliente() || $this->pagamentoEmEdicaoId !== null) {
                $this->addError('valorPagamento', 'Esta forma de pagamento não pode ser cobrada na maquininha Stone. Lance o pagamento manualmente.');

                return;
            }

            $venda = $this->tirarDescontoPedidoSeFormaNaoAceita($venda, $opcaoPagamento);
            $this->iniciarCobrancaStone($opcaoPagamento, $venda);

            return;
        }

        $venda = $this->tirarDescontoPedidoSeFormaNaoAceita($venda, $opcaoPagamento);

        if ($opcaoPagamento->opcaopag_carteira_influenciador) {
            $this->registrarPagamentoCarteira($venda, $opcaoPagamento);

            return;
        }

        if ($opcaoPagamento->ehHaverCliente()) {
            $this->registrarPagamentoHaver($venda, $opcaoPagamento);

            return;
        }

        $valorRecebido = (float) $this->valorPagamento;
        $valorPagoPeloCliente = $this->valorPagoPeloCliente > 0 ? (float) $this->valorPagoPeloCliente : $valorRecebido;

        if ($valorRecebido > (float) $venda->venda_valor_total) {
            $this->addError('valorPagamento', 'O valor recebido não pode ser maior que o valor total da venda.');

            return;
        }

        if ($valorRecebido > $valorPagoPeloCliente) {
            $this->addError('valorPagamento', 'O valor recebido não pode ser maior que o valor pago pelo cliente.');

            return;
        }

        try {
            // Edição = apaga o antigo e grava o novo; numa transação só, para a
            // recusa do novo (passa do saldo) não deixar a venda sem o antigo.
            DB::transaction(function () use ($venda, $opcaoPagamento, $valorRecebido, $valorPagoPeloCliente): void {
                $pagamentoAntigo = null;
                if ($this->pagamentoEmEdicaoId) {
                    $pagamentoAntigo = PagamentosVenda::find($this->pagamentoEmEdicaoId);
                    $pagamentoAntigo?->delete();
                    app(VendaService::class)->atualizarValoresdaVenda($this->vendaId);
                    $venda->refresh();
                }

                $this->gravarPagamento($venda, $opcaoPagamento, $valorRecebido, $valorPagoPeloCliente, FormaTrocoEnum::tryFrom((string) $this->formaTroco), [
                    'pg_venda_cartao_id' => $this->cartaoId ?: null,
                    'pg_venda_maquininha_id' => $opcaoPagamento->tipoMaquininha() ? ($this->maquininhaPagamentoId ?: null) : null,
                    'pg_venda_numero_autorizacao_cartao' => $this->numeroAutorizacaoCartao ?: null,
                    // Corrigir um pagamento que veio do pedido mantém o vínculo (retirar o pedido o desfaz).
                    'pg_venda_pagamento_pedido_id' => $pagamentoAntigo?->pg_venda_pagamento_pedido_id,
                ]);
            });
        } catch (PagamentoAcimaDoSaldoException $e) {
            $this->addError('valorPagamento', $e->getMessage());

            return;
        }

        $this->fecharModalPagamento();
        $this->recarregarPagamentos();
    }

    /**
     * Consumo em pizza: o código de resgate prova que quem paga é o próprio
     * influenciador. O valor fica limitado ao menor entre o saldo e o restante,
     * e o pagamento, o débito e o uso do código saem na mesma transação.
     */
    private function registrarPagamentoCarteira(Venda $venda, OpcoesPagamento $opcao): void
    {
        $consumo = app(ConsumoCarteiraService::class);
        $codigo = $this->codigoCarteiraId ? CodigoResgate::find($this->codigoCarteiraId) : null;

        if (! $codigo) {
            $this->addError('codigoCarteira', 'Informe e verifique o código de resgate do influenciador.');

            return;
        }

        $valor = round((float) $this->valorPagamento, 2);
        $limite = $consumo->limite($codigo, $this->valorRestante);

        if ($valor <= 0 || $valor > $limite + 0.001) {
            $this->addError('valorPagamento', 'O valor precisa ficar entre R$ 0,01 e R$ '.number_format($limite, 2, ',', '.').' (menor entre o saldo e o restante).');

            return;
        }

        try {
            DB::transaction(function () use ($venda, $opcao, $valor, $consumo, $codigo): void {
                $pagamento = $this->gravarPagamento($venda, $opcao, $valor, $valor);
                $consumo->consumir($codigo, $pagamento, $valor);
            });
        } catch (CarteiraInfluenciadorException $e) {
            $this->addError('codigoCarteira', $e->getMessage());

            return;
        }

        $this->fecharModalPagamento();
        $this->recarregarPagamentos();
    }

    /**
     * Pagamento com o crédito EM HAVER do cliente da venda. O valor fica
     * limitado ao menor entre o saldo e o restante; o pagamento e o débito no
     * extrato saem na mesma transação (HaverClienteService::debitarConsumo).
     */
    private function registrarPagamentoHaver(Venda $venda, OpcoesPagamento $opcao): void
    {
        if ($this->pagamentoEmEdicaoId !== null) {
            $this->addError('valorPagamento', 'Pagamento em haver não se edita: remova e lance de novo.');

            return;
        }

        $cliente = $venda->venda_cliente_id ? Cliente::find($venda->venda_cliente_id) : null;

        if (! $cliente) {
            $this->addError('valorPagamento', 'Vincule o cliente à venda para pagar com o saldo em haver dele.');

            return;
        }

        $valor = round((float) $this->valorPagamento, 2);
        $limite = $this->haverDoCliente['limite'] ?? 0.0;

        if ($valor <= 0 || $valor > $limite + 0.001) {
            $this->addError('valorPagamento', 'O valor precisa ficar entre R$ 0,01 e R$ '.number_format($limite, 2, ',', '.').' (menor entre o saldo em haver e o restante).');

            return;
        }

        try {
            DB::transaction(function () use ($venda, $opcao, $valor, $cliente): void {
                $pagamento = $this->gravarPagamento($venda, $opcao, $valor, $valor);
                app(HaverClienteService::class)->debitarConsumo($cliente, $pagamento, $valor, Auth::user());
            });
        } catch (HaverClienteException|PagamentoAcimaDoSaldoException $e) {
            $this->addError('valorPagamento', $e->getMessage());

            return;
        }

        unset($this->haverDoCliente);
        $this->fecharModalPagamento();
        $this->recarregarPagamentos();
    }

    /**
     * Saldo em haver do cliente da venda e o máximo que dá para usar agora.
     *
     * @return array{saldo: float, limite: float}|null
     */
    #[Computed]
    public function haverDoCliente(): ?array
    {
        $venda = $this->venda;

        if (! $venda?->venda_cliente_id) {
            return null;
        }

        $saldo = app(HaverClienteService::class)->saldo($venda->venda_cliente_id);
        $restante = max(0.0, SaldoVenda::restante($venda) - SaldoVenda::aguardandoNaMaquininha($venda));

        return ['saldo' => $saldo, 'limite' => round(min(max(0.0, $saldo), $restante), 2)];
    }

    /** Excedente da venda (recebido a mais) vira crédito em haver do cliente escolhido. */
    public function abrirModalGerarHaver(): void
    {
        if (! (Auth::user()?->can(HaverClienteService::PERMISSAO_LANCAR) ?? false)) {
            Notification::make()->title('Sem permissão para gerar haver')->danger()->send();

            return;
        }

        $this->valorGerarHaver = $this->excedenteVenda;
        $this->observacaoGerarHaver = null;
        $this->resetErrorBag('gerarHaver');
        $this->modalGerarHaverAberto = true;
    }

    public function fecharModalGerarHaver(): void
    {
        $this->modalGerarHaverAberto = false;
        $this->valorGerarHaver = 0;
        $this->observacaoGerarHaver = null;
    }

    /** O cliente é o da venda (Selecionar cliente no card): o crédito fica no nome de quem pagou a mais. */
    public function confirmarGerarHaver(): void
    {
        $this->resetErrorBag('gerarHaver');

        $venda = Venda::find($this->vendaId);
        $cliente = $venda?->venda_cliente_id ? Cliente::find($venda->venda_cliente_id) : null;

        if (! $venda || ! $cliente) {
            $this->addError('gerarHaver', 'Vincule à venda o cliente que vai ficar com o crédito.');

            return;
        }

        try {
            app(HaverClienteService::class)->creditarExcedente(
                venda: $venda,
                cliente: $cliente,
                valor: round($this->valorGerarHaver, 2),
                usuario: Auth::user(),
                observacao: filled($this->observacaoGerarHaver) ? trim($this->observacaoGerarHaver) : null,
            );
        } catch (HaverClienteException $e) {
            $this->addError('gerarHaver', $e->getMessage());

            return;
        }

        Notification::make()
            ->title('Crédito em haver gerado')
            ->body('R$ '.number_format($this->valorGerarHaver, 2, ',', '.').' para '.$cliente->cliente_nome.'.')
            ->success()
            ->send();

        $this->fecharModalGerarHaver();
        unset($this->venda, $this->excedenteVenda, $this->haverDoCliente);
    }

    /** Cliente deixa dinheiro adiantado: entra no caixa como recebimento e vira saldo em haver. */
    public function abrirModalAdiantamentoHaver(): void
    {
        if (! $this->venda?->venda_cliente_id) {
            return;
        }

        if (! (Auth::user()?->can(HaverClienteService::PERMISSAO_LANCAR) ?? false)) {
            Notification::make()->title('Sem permissão para receber adiantamento')->danger()->send();

            return;
        }

        $this->fecharModalRecebimento();
        $this->recebimentoEhAdiantamentoHaver = true;
        $this->maquininhaRecebimentoId = Maquininha::padrao()?->id;
        $this->modalRecebimentoAberto = true;
    }

    /**
     * Grava um pagamento na venda mutando os totais do mesmo jeito que o
     * legado (ver docblock de registrarPagamento). Usado pelo modal e pelas
     * formas combinadas no pedido (lancarPagamentosDosPedidos). A regra mora em
     * LancamentoPagamentosVendaService, compartilhada com o webhook Stone.
     *
     * @param  array<string, mixed>  $extras  Colunas adicionais do PagamentosVenda (cartão, maquininha, vínculo com o pedido)
     */
    private function gravarPagamento(Venda $venda, OpcoesPagamento $opcaoPagamento, float $valorRecebido, float $valorPagoPeloCliente, ?FormaTrocoEnum $formaTroco = null, array $extras = []): PagamentosVenda
    {
        return app(LancamentoPagamentosVendaService::class)->gravar($venda, $opcaoPagamento, $valorRecebido, $valorPagoPeloCliente, $formaTroco, $extras);
    }

    /**
     * Formas de pagamento combinadas no pedido (Atender Pedido) viram
     * pagamentos da venda assim que o pedido inteiro entra nela (regra em
     * LancamentoPagamentosVendaService::lancarDosPedidos). Venda fiado: só
     * entra o que já foi recebido de verdade no pedido.
     *
     * @param  Collection<int, int>  $pedidoIds
     */
    private function lancarPagamentosDosPedidos(Collection $pedidoIds): void
    {
        $venda = Venda::find($this->vendaId);
        if (! $venda || $pedidoIds->isEmpty()) {
            return;
        }

        ['lancados' => $lancados, 'naMaquininha' => $naMaquininha] = app(LancamentoPagamentosVendaService::class)
            ->lancarDosPedidos($venda, $pedidoIds, somentePagos: $this->vendaFiado);

        if ($lancados !== []) {
            Notification::make()
                ->title('Pagamentos do pedido lançados')
                ->body(implode(' · ', $lancados))
                ->success()
                ->send();
            $this->recarregarPagamentos();
        }

        if ($naMaquininha !== []) {
            Notification::make()
                ->title('Cobrar na maquininha')
                ->body('O pedido combinou '.implode(', ', array_unique($naMaquininha)).': lance o pagamento (manual ou "Cobrar na Stone") para receber.')
                ->warning()
                ->send();
        }
    }

    /**
     * Apaga desta venda os pagamentos criados a partir das formas combinadas
     * dos pedidos informados (o pedido saiu da venda, ou virou fiado — aí
     * $somenteNaoConfirmados preserva o que já foi recebido no pedido). As
     * formas combinadas continuam no pedido. Quem chama recalcula os totais
     * com VendaService::atualizarValoresdaVenda.
     *
     * @param  Collection<int, int>  $pedidoIds
     * @return Collection<int, PagamentosVenda>
     */
    private function apagarPagamentosDosPedidos(Collection $pedidoIds, bool $somenteNaoConfirmados = false): Collection
    {
        if ($this->vendaId === null || $pedidoIds->isEmpty()) {
            return collect();
        }

        $apagados = PagamentosVenda::where('pg_venda_venda_id', $this->vendaId)
            ->whereHas('pagamentoPedido', fn ($query) => $query
                ->whereIn('pg_pedido_pedido_id', $pedidoIds)
                ->when($somenteNaoConfirmados, fn ($q) => $q->where('pg_pedido_pago', false)))
            ->with('pagamentoPedido')
            ->get()
            ->each->delete();

        if ($apagados->isNotEmpty()) {
            $this->recarregarPagamentos();
        }

        return $apagados;
    }

    /** Pedidos com itens lançados nesta venda. @return Collection<int, int> */
    private function pedidosDaVenda(): Collection
    {
        return ItensPedido::where('item_pedido_venda_id', $this->vendaId)
            ->whereNotNull('item_pedido_pedido_id')
            ->distinct()
            ->pluck('item_pedido_pedido_id');
    }

    /**
     * Marcar fiado: as formas combinadas no pedido que ainda não foram
     * recebidas saem da venda (não entraram no caixa) e continuam salvas no
     * pedido; desmarcar traz de volta. As confirmadas ("pagamento já
     * efetuado") ficam: o saldo do fiado é só o que falta.
     */
    public function updatedVendaFiado(bool $fiado): void
    {
        if ($this->vendaId === null) {
            return;
        }

        $fiado ? $this->desfazerPagamentosDoPedidoParaFiado() : $this->lancarPagamentosDosPedidos($this->pedidosDaVenda());
    }

    private function desfazerPagamentosDoPedidoParaFiado(): void
    {
        $apagados = $this->apagarPagamentosDosPedidos($this->pedidosDaVenda(), somenteNaoConfirmados: true);

        if ($apagados->isEmpty()) {
            return;
        }

        app(VendaService::class)->atualizarValoresdaVenda($this->vendaId);
        $this->recarregarPagamentos();

        Notification::make()
            ->title('Fiado: pagamentos do pedido não entram na venda')
            ->body('Voltaram para o pedido: '.$apagados->map(fn (PagamentosVenda $pagamento): string => 'R$ '.number_format((float) $pagamento->pg_venda_valor_pagamento, 2, ',', '.'))->implode(' · ').'. Se desmarcar o fiado, são lançados de novo.')
            ->warning()
            ->send();
    }

    public function removerPagamento(int $pagamentoId): void
    {
        $pagamento = PagamentosVenda::find($pagamentoId);
        if (! $pagamento) {
            return;
        }

        if ($pagamento->pg_venda_tipo_integracao === 'integrated') {
            Notification::make()->title('Pagamento da maquininha Stone não pode ser excluído')->body('O valor já foi recebido na maquininha. Para desfazer, estorne na Stone.')->warning()->send();

            return;
        }

        $vendaId = $pagamento->pg_venda_venda_id;
        $pagamento->delete();

        // Sem o pagamento, o Desconto no Pedido pode voltar (ex.: saiu o cartão).
        $this->reaplicarDescontoPedido();
        app(VendaService::class)->atualizarValoresdaVenda($vendaId);
        $this->limparCachesDoCarrinho();
        $this->recarregarPagamentos();
    }

    // ── Dividir conta ────────────────────────────────────────────────────────

    public function abrirModalDividirConta(): void
    {
        $this->dividirContaQtdPessoas = 2;
        $this->dividirContaOpcaoPagamentoId = null;
        $this->modalDividirContaAberta = true;
    }

    public function fecharModalDividirConta(): void
    {
        $this->modalDividirContaAberta = false;
    }

    /**
     * Fatia o valor restante da venda em N pagamentos iguais, sem perder
     * centavo (RateioCentavos::fatiaCentavos), usando uma forma de pagamento
     * padrão pra todas as parcelas — sem acréscimo/desconto automático. O
     * caixa ajusta cada parcela individualmente (forma real, autorização de
     * cartão, troco em dinheiro) depois via editarPagamento().
     */
    public function dividirConta(int $qtdPessoas, int $opcaoPagamentoId): void
    {
        if ($qtdPessoas < 1) {
            return;
        }

        $opcaoPagamento = OpcoesPagamento::find($opcaoPagamentoId);
        $venda = Venda::find($this->vendaId);

        if (! $opcaoPagamento || ! $venda) {
            return;
        }

        $dividido = DB::transaction(function () use ($qtdPessoas, $opcaoPagamento, $venda): bool {
            // Com a venda travada: o que aguarda na maquininha não entra na divisão
            // (senão o cliente pagaria duas vezes a mesma parte).
            $venda = Venda::whereKey($venda->id)->lockForUpdate()->first();
            $restante = round(SaldoVenda::restante($venda) - SaldoVenda::aguardandoNaMaquininha($venda), 2);

            if ($restante <= 0) {
                return false;
            }

            $somaPago = 0.0;

            for ($i = 0; $i < $qtdPessoas; $i++) {
                $fatia = RateioCentavos::fatiaCentavos($restante, $qtdPessoas, $i) / 100;

                PagamentosVenda::create([
                    'pg_venda_venda_id' => $venda->id,
                    'pg_venda_opcaopagamento_id' => $opcaoPagamento->id,
                    'pg_venda_valor_pagamento' => $fatia,
                    'pg_venda_valor_recebido' => $fatia,
                    'pg_venda_valor_pago_pelo_cliente' => $fatia,
                    'pg_venda_valor_troco' => 0,
                    'pg_venda_valor_acrescimo' => 0,
                    'pg_venda_valor_desconto' => 0,
                ]);

                $somaPago += $fatia;
            }

            $venda->venda_valor_pago += $somaPago;
            $venda->save();

            return true;
        });

        if (! $dividido) {
            $this->addError('dividirConta', 'Não há saldo a dividir: a venda está quitada ou o restante já aguarda na maquininha.');

            return;
        }

        $this->fecharModalDividirConta();
        $this->recarregarPagamentos();
    }

    // ── Finalizar / cancelar venda ───────────────────────────────────────────

    /**
     * Finaliza a venda via FinalizacaoVendaService. Diferente do legado (que
     * recebia checkboxes id_sessao_mesa[]/id_pedido[] do form), deriva quais
     * mesas/pedidos finalizar a partir do que já está de fato vinculado à
     * venda (item_pedido_venda_id), já que o lançamento acontece no clique,
     * não no fim.
     *
     * Quando algum pagamento usa forma com envio automático de NFC-e
     * (Venda::exigeEnvioNfe()), a nota é emitida e o redirect pra
     * próxima venda só acontece depois que o modal de emissão for fechado
     * (ver fecharModalNfe()) — a finalização em si (status, estoque,
     * pagamento) sempre acontece aqui embaixo de qualquer forma, porque o
     * payload da NFC-e depende de venda_datahora_finalizada, que só existe
     * depois que a venda já foi finalizada de verdade.
     */
    public function finalizarVenda(): void
    {
        $venda = $this->executarFinalizacao();
        if (! $venda) {
            return;
        }

        if (app(EmissaoNfeAutomaticaService::class)->deveEmitir($venda)) {
            $this->iniciarEmissaoNfe($venda);

            return;
        }

        // Redireciona pra própria página (não pra lista de vendas do blade
        // legado): o caixa emenda direto pra próxima venda, sem sair do
        // Filament. Nenhuma Venda nova é criada aqui — só no primeiro
        // lançamento real da próxima operação (ver iniciarVendaSeNecessario()).
        $this->redirect(static::getUrl());
    }

    private function executarFinalizacao(): ?Venda
    {
        $venda = Venda::find($this->vendaId);
        if (! $venda) {
            return null;
        }

        $temCobrancaStonePendente = StonePedido::where('stp_venda_id', $this->vendaId)
            ->whereIn('stp_status', StonePedidoStatus::pendentes())
            ->exists();

        if ($temCobrancaStonePendente) {
            $this->addError('finalizar', 'Há uma cobrança na maquininha aguardando pagamento. Conclua ou cancele antes de finalizar a venda.');

            return null;
        }

        $pedidoIds = ItensPedido::where('item_pedido_venda_id', $this->vendaId)
            ->whereNotNull('item_pedido_pedido_id')
            ->distinct()
            ->pluck('item_pedido_pedido_id');

        $pedidosVinculados = Pedido::whereIn('id', $pedidoIds)->get();
        $idSessaoMesa = $pedidosVinculados->pluck('pedido_sessao_mesa_id')->filter()->unique()->values()->all();
        $idPedido = $pedidosVinculados->whereNull('pedido_sessao_mesa_id')->pluck('id')->all();

        if ($this->vendaFiado) {
            $this->desfazerPagamentosDoPedidoParaFiado();
            $venda->refresh();
        }

        $fiadoVencimento = $this->vendaFiado && $this->fiadoVencimento
            ? Carbon::parse($this->fiadoVencimento)
            : null;

        try {
            app(FinalizacaoVendaService::class)->finalizar(
                $venda,
                null,
                $idSessaoMesa,
                $idPedido,
                $this->vendaFiado,
                $fiadoVencimento,
            );
        } catch (VendaNaoFinalizavelException $e) {
            $this->addError('finalizar', $e->getMessage());

            return null;
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->getMessageBag());

            return null;
        }

        return $venda;
    }

    /** Crédito ainda disponível do cliente vinculado à venda atual. Null = sem limite configurado (fiado bloqueado). */
    #[Computed]
    public function limiteCreditoDisponivel(): ?float
    {
        $clienteId = $this->venda?->venda_cliente_id;
        if ($clienteId === null) {
            return null;
        }

        return Cliente::find($clienteId)?->limiteCreditoDisponivel();
    }

    public function iniciarEmissaoNfe(?Venda $venda = null): void
    {
        $venda ??= Venda::find($this->vendaId);
        if (! $venda) {
            return;
        }

        $this->modalNfeAberta = true;
        $this->nfeStatusModal = 'processando';
        $this->nfeErroModal = null;
        $this->nfeAvisoModal = null;

        // Reenvio (botão "tentar novamente" do modal) reaproveita a reserva já gravada em nf_emissoes.
        try {
            app(EmissaoNfeAutomaticaService::class)->emitir($venda);
            $this->nfeInvoiceId = $venda->fresh()->venda_id_nfe;

            $motivo = NfEmissao::where('venda_id', $venda->id)->latest('id')->value('comprador_motivo_omissao');
            $this->nfeAvisoModal = $motivo ? "Cadastro do cliente incompleto ({$motivo}): a nota foi enviada sem identificar o cliente." : null;
        } catch (NfeIoException $e) {
            $this->nfeStatusModal = 'erro';
            $this->nfeErroModal = $e->getMessage();
        }
    }

    /** Chamado via wire:poll enquanto o modal estiver 'processando' — a emissão é assíncrona na NFe.io. */
    public function verificarStatusNfe(): void
    {
        $venda = Venda::find($this->vendaId);
        if (! $venda || blank($venda->venda_id_nfe)) {
            return;
        }

        try {
            $status = app(NfeIoService::class)->sincronizarStatusLocal($venda);
        } catch (NfeIoException $e) {
            $this->nfeStatusModal = 'erro';
            $this->nfeErroModal = $e->getMessage();

            return;
        }

        if ($status === 'Issued') {
            $this->nfeStatusModal = 'emitido';
        } elseif (in_array($status, ['Error', 'Failed', 'Cancelled'], true)) {
            $this->nfeStatusModal = 'erro';
            $this->nfeErroModal = "A NFe.io retornou o status '{$status}' para esta nota.";
        }
        // qualquer outro status (ex. 'Processing'): mantém 'processando', o poll continua.
    }

    /** Único ponto que redireciona pra próxima venda quando a venda emitiu NFC-e. */
    public function fecharModalNfe(): void
    {
        $this->modalNfeAberta = false;
        $this->nfeStatusModal = null;
        $this->nfeErroModal = null;
        $this->nfeInvoiceId = null;

        $this->redirect(static::getUrl());
    }

    // ── Aba Pendentes (vendas fiado/parcial em aberto) ──────────────────────

    /**
     * Títulos a receber (Pendente/Parcial) originados de vendas do PDV,
     * agrupados por cliente e abertos por pedido — atalho de cobrança no balcão.
     *
     * @return Collection<int, array<string, mixed>>
     */
    #[Computed]
    public function debitosPendentes(): Collection
    {
        return (new DebitosClienteService([
            'somente_vendas' => true,
            'busca' => $this->buscaPendentes,
        ]))->porCliente();
    }

    /** Saldo em aberto (todos os títulos a receber) do cliente da venda atual — aviso no card do cliente. */
    #[Computed]
    public function saldoDevedorDoCliente(): float
    {
        return $this->venda?->cliente?->saldoDevedor() ?? 0.0;
    }

    /** Leva o caixa à aba Pendentes já filtrada pelo cliente da venda. */
    public function verDebitosDoCliente(): void
    {
        $this->buscaPendentes = (string) $this->venda?->cliente?->cliente_nome;
        $this->abaAtiva = 'pendentes';
    }

    /** Pagamentos já registrados do título em recebimento no modal — histórico exibido ao caixa. */
    #[Computed]
    public function pagamentosDoLancamentoEmRecebimento()
    {
        if ($this->lancamentoRecebimentoId === null) {
            return collect();
        }

        return Lancamento::find($this->lancamentoRecebimentoId)?->pagamentos ?? collect();
    }

    public function abrirModalRecebimento(int $lancamentoId): void
    {
        $lancamento = Lancamento::find($lancamentoId);
        if (! $lancamento) {
            return;
        }

        $this->lancamentoRecebimentoId = $lancamento->id;
        $this->valorRecebimento = (float) $lancamento->valor_restante;
        $this->formaRecebimento = null;
        $this->cartaoRecebimentoId = null;
        $this->numeroAutorizacaoRecebimento = null;
        $this->observacaoRecebimento = null;
        $this->maquininhaRecebimentoId = Maquininha::padrao()?->id;
        $this->modalRecebimentoAberto = true;
    }

    public function fecharModalRecebimento(): void
    {
        $this->modalRecebimentoAberto = false;
        $this->recebimentoEhAdiantamentoHaver = false;
        $this->lancamentoRecebimentoId = null;
        $this->valorRecebimento = 0;
        $this->formaRecebimento = null;
        $this->cartaoRecebimentoId = null;
        $this->numeroAutorizacaoRecebimento = null;
        $this->observacaoRecebimento = null;
        $this->maquininhaRecebimentoId = null;
    }

    /**
     * Registra um recebimento (parcial ou total) de um título fiado. Já entra
     * no razão (RecebimentoFiadoService): dinheiro no Caixa PDV, cartão/Pix de
     * maquininha na conta da maquininha com a taxa como despesa, PIX CNPJ na
     * conta da opção.
     */
    public function confirmarRecebimento(): void
    {
        if ($this->recebimentoEhAdiantamentoHaver) {
            $this->confirmarAdiantamentoHaver();

            return;
        }

        $lancamento = Lancamento::find($this->lancamentoRecebimentoId);
        if (! $lancamento || $this->valorRecebimento <= 0) {
            return;
        }

        $forma = $this->formaRecebimento ? FormaPagamento::tryFrom($this->formaRecebimento) : null;
        $ehCartao = in_array($forma, [FormaPagamento::CartaoCredito, FormaPagamento::CartaoDebito], true);

        try {
            app(RecebimentoFiadoService::class)->receber(
                titulo: $lancamento,
                valor: $this->valorRecebimento,
                forma: $forma,
                observacoes: filled($this->observacaoRecebimento) ? trim($this->observacaoRecebimento) : null,
                sessaoCaixaId: $this->sessaoCaixaId,
                cartaoId: $ehCartao ? $this->cartaoRecebimentoId : null,
                numeroAutorizacaoCartao: $ehCartao ? $this->numeroAutorizacaoRecebimento : null,
                maquininhaId: $this->maquininhaRecebimentoId,
            );
        } catch (FinanceiroException $e) {
            Notification::make()->title('Recebimento não registrado')->body($e->getMessage())->danger()->send();

            return;
        }

        $this->fecharModalRecebimento();
        unset($this->debitosPendentes, $this->saldoDevedorDoCliente);
    }

    private function confirmarAdiantamentoHaver(): void
    {
        $cliente = $this->venda?->venda_cliente_id ? Cliente::find($this->venda->venda_cliente_id) : null;
        $forma = $this->formaRecebimento ? FormaPagamento::tryFrom($this->formaRecebimento) : null;

        if (! $cliente || ! $forma || $this->valorRecebimento <= 0) {
            Notification::make()->title('Informe o valor e a forma de recebimento')->warning()->send();

            return;
        }

        $ehCartao = in_array($forma, [FormaPagamento::CartaoCredito, FormaPagamento::CartaoDebito], true);

        try {
            app(HaverClienteService::class)->creditarAdiantamento(
                cliente: $cliente,
                valor: $this->valorRecebimento,
                forma: $forma,
                sessaoCaixaId: $this->sessaoCaixaId,
                usuario: Auth::user(),
                observacao: filled($this->observacaoRecebimento) ? trim($this->observacaoRecebimento) : null,
                cartaoId: $ehCartao ? $this->cartaoRecebimentoId : null,
                numeroAutorizacaoCartao: $ehCartao ? $this->numeroAutorizacaoRecebimento : null,
                maquininhaId: $this->maquininhaRecebimentoId,
            );
        } catch (HaverClienteException $e) {
            Notification::make()->title('Adiantamento não registrado')->body($e->getMessage())->danger()->send();

            return;
        }

        Notification::make()
            ->title('Adiantamento em haver registrado')
            ->body('R$ '.number_format($this->valorRecebimento, 2, ',', '.').' para '.$cliente->cliente_nome.'.')
            ->success()
            ->send();

        $this->fecharModalRecebimento();
        unset($this->haverDoCliente);
    }

    public function abrirModalCancelar(): void
    {
        $this->modalCancelarAberta = true;
    }

    public function fecharModalCancelar(): void
    {
        $this->modalCancelarAberta = false;
        $this->motivoCancelamento = null;
    }

    public function confirmarCancelamento(): void
    {
        $venda = Venda::find($this->vendaId);
        if (! $venda || ! $this->motivoCancelamento) {
            return;
        }

        try {
            app(FinalizacaoVendaService::class)->cancelar($venda, $this->motivoCancelamento);
        } catch (HaverClienteException $e) {
            Notification::make()->title('Não foi possível cancelar')->body($e->getMessage())->danger()->send();

            return;
        }

        $this->redirect(static::getUrl());
    }

    /**
     * Desfaz a alteração em andamento (venda reaberta pela tabela de vendas):
     * restaura a venda como estava e a finaliza de novo (AlteracaoVendaService).
     */
    public function descartarAlteracao(): void
    {
        $venda = Venda::find($this->vendaId);

        if (! $venda?->alteracaoAberta) {
            return;
        }

        if (! (Auth::user()?->can('alterar_finalizada:venda') ?? false)) {
            Notification::make()->title('Sem permissão para descartar a alteração')->danger()->send();

            return;
        }

        try {
            app(AlteracaoVendaService::class)->descartar($venda);
        } catch (AlteracaoVendaException $e) {
            Notification::make()->title('Não foi possível descartar')->body($e->getMessage())->danger()->send();

            return;
        }

        Notification::make()->title("Alterações da venda #{$venda->id} descartadas")->body('A venda voltou ao estado original.')->success()->send();

        $this->redirect(VendaResource::getUrl('index'));
    }
}

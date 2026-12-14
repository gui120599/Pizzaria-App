{{--
    Pedido para viagem do Painel do Garçom (retirada ou entrega). Montando:
    cliente (+ endereço/frete/forma combinada na entrega) e PedidoProdutoSelector
    no rascunho; o botão do selector dispara #pedido-form → enviar(). Enviado:
    status e itens; retirada tem cobrança Stone e "Entregue ao cliente".
--}}
<x-filament-panels::page>
    <div class="w-full space-y-4">
        @include('filament.garcom.partials.sem-conexao')

        <a href="{{ \App\Filament\Garcom\Pages\MapaMesas::getUrl(['tipo' => 'RETIRADA']) }}" wire:navigate
           class="inline-block text-sm font-semibold text-primary-600 dark:text-primary-400">&larr; Viagem</a>

        @if (! $pedidoId)
            {{-- O rascunho é deste aparelho: o id na URL faz o recarregar voltar
                 a ele, e outro aparelho com o mesmo login monta o seu. --}}
            <div x-data x-init="history.replaceState(history.state, '', @js(\App\Filament\Garcom\Pages\AtenderRetirada::getUrl(['rascunho' => $rascunhoId])))"
                 wire:key="url-rascunho-{{ $rascunhoId }}" class="hidden"></div>

            {{-- Desktop (≥ lg): cardápio à esquerda, painel fixo à direita com
                 tipo, cliente, carrinho e envio. No celular a ordem é a do DOM. --}}
            <div class="space-y-4 lg:grid lg:grid-cols-12 lg:items-start lg:gap-6 lg:space-y-0">
            <div class="space-y-4 lg:sticky lg:top-4 lg:has-[[data-stone-modal]]:z-40 lg:order-2 lg:col-span-5 lg:max-h-[calc(100vh-2rem)] lg:overflow-y-auto lg:pr-1 2xl:col-span-4">
            <div class="grid grid-cols-2 gap-1 rounded-2xl bg-gray-100 p-1 dark:bg-white/5">
                @foreach (['retirada' => 'Retirada', 'entrega' => 'Entrega'] as $valor => $rotulo)
                    <button type="button" wire:click="usarTipo('{{ $valor }}')"
                            @class([
                                'rounded-xl py-3 text-base font-semibold transition',
                                'bg-white text-gray-900 shadow dark:bg-gray-800 dark:text-white' => $tipo === $valor,
                                'text-gray-500 dark:text-gray-400' => $tipo !== $valor,
                            ])>
                        {{ $rotulo }}
                    </button>
                @endforeach
            </div>

            @if ($tipo === 'retirada')
            {{-- Como o cliente leva: só aparece com mais de uma opção sem endereço --}}
            @php $opcoesRetirada = $this->opcoesRetirada(); @endphp
            @if ($opcoesRetirada->count() > 1)
                <div class="flex flex-wrap gap-2">
                    @foreach ($opcoesRetirada as $opcaoRetirada)
                        <button type="button" wire:click="usarOpcaoRetirada({{ $opcaoRetirada->id }})"
                                @class([
                                    'rounded-full px-4 py-2 text-sm font-semibold ring-1 transition',
                                    'bg-primary-600 text-white ring-primary-600' => $opcaoRetiradaId === $opcaoRetirada->id,
                                    'bg-white text-gray-700 ring-gray-300 dark:bg-gray-900 dark:text-gray-200 dark:ring-white/10' => $opcaoRetiradaId !== $opcaoRetirada->id,
                                ])>
                            {{ $opcaoRetirada->opcaoentrega_nome }}
                        </button>
                    @endforeach
                </div>
            @endif

            {{-- Cliente --}}
            <div class="space-y-3 rounded-2xl bg-white p-4 ring-1 ring-gray-200 dark:bg-gray-900 dark:ring-white/10">
                <div class="flex items-center justify-between">
                    <h2 class="text-sm font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Cliente</h2>
                    <button type="button" wire:click="$set('buscaClienteAberta', true)"
                            class="text-xs font-medium text-primary-600 hover:text-primary-700 dark:text-primary-400">
                        Buscar cliente
                    </button>
                </div>
                <div>
                    <label class="text-xs text-gray-500 dark:text-gray-400" for="retirada-celular">Celular</label>
                    <input id="retirada-celular" type="tel" inputmode="tel" autocomplete="off"
                           wire:model.live.debounce.500ms="celular"
                           x-mask:dynamic="{{ \App\Support\Telefone::MASCARA_ALPINE }}"
                           placeholder="(00) 00000-0000"
                           class="mt-1 w-full rounded-xl border border-gray-300 bg-white px-3 py-3 text-base text-gray-900 focus:outline-none focus:ring-2 focus:ring-primary-500 dark:border-white/10 dark:bg-gray-800 dark:text-white">
                </div>
                <div>
                    <label class="text-xs text-gray-500 dark:text-gray-400" for="retirada-nome">Nome</label>
                    <input id="retirada-nome" type="text" autocomplete="off" wire:model.blur="nome" maxlength="120"
                           placeholder="Nome para chamar na retirada"
                           class="mt-1 w-full rounded-xl border border-gray-300 bg-white px-3 py-3 text-base text-gray-900 focus:outline-none focus:ring-2 focus:ring-primary-500 dark:border-white/10 dark:bg-gray-800 dark:text-white">
                    @if ($clienteEncontrado)
                        <p class="mt-1 text-xs text-emerald-600 dark:text-emerald-400">Cliente já cadastrado.</p>
                    @endif
                </div>
            </div>

            {{-- Busca por nome ou telefone (mesmo modal da entrega), no body para
                 ficar à frente do cardápio. --}}
            @if ($buscaClienteAberta)
                @teleport('body')
                <div class="fixed inset-0 z-50 flex items-end sm:items-center justify-center bg-black/70 backdrop-blur-sm p-4"
                     x-trap.noscroll="true" wire:click.self="$set('buscaClienteAberta', false)">
                    <div class="w-full sm:max-w-md bg-white dark:bg-gray-800 rounded-t-2xl sm:rounded-2xl p-4 space-y-3">
                        <div class="flex items-center justify-between">
                            <h4 class="text-sm font-semibold text-gray-700 dark:text-gray-200">Buscar cliente</h4>
                            <button type="button" wire:click="$set('buscaClienteAberta', false)" class="text-gray-400 hover:text-gray-600 dark:hover:text-gray-200">
                                <x-heroicon-o-x-mark class="h-5 w-5" />
                            </button>
                        </div>

                        <input type="text" wire:model.live.debounce.300ms="buscaCliente" placeholder="Nome ou telefone..."
                               class="w-full px-3 py-2 text-sm border border-gray-300 dark:border-white/10 rounded-lg bg-white dark:bg-gray-900 text-gray-700 dark:text-gray-200 focus:outline-none focus:ring-2 focus:ring-primary-500">

                        <div class="max-h-64 overflow-y-auto divide-y divide-gray-100 dark:divide-white/10">
                            @forelse ($this->resultadosBuscaCliente() as $resultado)
                                <button type="button" wire:click="selecionarCliente({{ $resultado->id }})"
                                        class="w-full text-left px-2 py-2 hover:bg-gray-50 dark:hover:bg-white/5 rounded-lg">
                                    <p class="text-sm font-medium text-gray-700 dark:text-gray-200">{{ $resultado->cliente_nome }}</p>
                                    <p class="text-xs text-gray-400">{{ \App\Support\Telefone::formatar($resultado->cliente_celular) ?? 'sem telefone' }}</p>
                                </button>
                            @empty
                                <p class="text-xs text-gray-400 py-4 text-center">{{ trim($buscaCliente) === '' ? 'Digite o nome ou o telefone.' : 'Nenhum resultado.' }}</p>
                            @endforelse
                        </div>
                    </div>
                </div>
                @endteleport
            @endif

            {{-- Pagamento opcional: sem forma escolhida, o cliente paga no caixa. --}}
            @livewire('entrega-pagamento-picker', ['inicial' => $entregaPagamentoData, 'total' => $this->totaisRetirada()['total'], 'semOpcaoEntrega' => true], key('retirada-pagamento-'.$rascunhoId))
            @unless ($entregaPagamentoData['fiado'] ?? false)
                <p class="-mt-2 px-1 text-xs text-gray-500 dark:text-gray-400">Opcional: sem forma escolhida, o cliente paga no caixa.</p>
            @endunless

            @else
                {{-- Opção de entrega: o botão "Entrega" já escolheu a padrão (com
                     o frete); só aparece escolha com mais de uma opção com endereço. --}}
                @php $opcoesEntrega = $this->opcoesEntrega(); @endphp
                @if ($opcoesEntrega->isEmpty())
                    <p class="rounded-xl bg-warning-50 px-4 py-3 text-sm text-warning-700 dark:bg-warning-500/10 dark:text-warning-400">
                        Nenhuma opção de entrega com endereço. Marque "Requer endereço" no cadastro de Opções de Entrega.
                    </p>
                @elseif ($opcoesEntrega->count() > 1)
                    <div class="flex flex-wrap gap-2">
                        @foreach ($opcoesEntrega as $opcaoEntrega)
                            <button type="button" wire:click="usarOpcaoEntrega({{ $opcaoEntrega->id }})"
                                    @class([
                                        'rounded-full px-4 py-2 text-sm font-semibold ring-1 transition',
                                        'bg-primary-600 text-white ring-primary-600' => $opcaoEntregaId === $opcaoEntrega->id,
                                        'bg-white text-gray-700 ring-gray-300 dark:bg-gray-900 dark:text-gray-200 dark:ring-white/10' => $opcaoEntregaId !== $opcaoEntrega->id,
                                    ])>
                                {{ $opcaoEntrega->opcaoentrega_nome }}
                            </button>
                        @endforeach
                    </div>
                @endif

                {{-- Entrega: mesmos componentes do AtenderPedido (cliente com
                     endereço/CEP + forma combinada); a opção vem do botão acima. --}}
                @livewire('cliente-picker', ['inicial' => ['requerEndereco' => true] + $clienteData], key('entrega-cliente-'.$rascunhoId))

                @livewire('entrega-pagamento-picker', ['inicial' => $entregaPagamentoData, 'total' => $this->totaisEntrega()['total'], 'semOpcaoEntrega' => true], key('entrega-pagamento-'.$rascunhoId))

                @php $totaisEntrega = $this->totaisEntrega(); @endphp
                <p class="text-right text-sm text-gray-600 dark:text-gray-300">
                    Itens R$ {{ number_format($totaisEntrega['itens'] - $totaisEntrega['desconto'], 2, ',', '.') }}
                    · Frete {{ $totaisEntrega['frete'] > 0 ? 'R$ '.number_format($totaisEntrega['frete'], 2, ',', '.') : 'grátis' }}
                    · <strong>Total R$ {{ number_format($totaisEntrega['total'], 2, ',', '.') }}</strong>
                </p>
            @endif

            <div class="hidden lg:block">
                @include('filament.garcom.partials.carrinho-lateral', [
                    'acaoEnviar' => 'enviar',
                    'tituloCarrinho' => $tipo === 'entrega' ? 'Itens da entrega' : 'Itens da retirada',
                    'totalExibido' => $tipo === 'entrega' ? $this->totaisEntrega()['total'] : null,
                ])
            </div>
            </div>

            <div class="lg:order-1 lg:col-span-7 2xl:col-span-8">
                @livewire('pedido-produto-selector', [
                    'pedidoId' => $rascunhoId,
                    'saveButtonLabel' => 'Enviar para a cozinha',
                    'layoutDesktop' => true,
                ], key('retirada-'.$rascunhoId))
            </div>
            </div>

            <form id="pedido-form" wire:submit="enviar" class="hidden"></form>
        @else
            @php
                $retirada = $this->retirada();
                $status = \App\Enums\StatusPedidoEnum::tryFrom($retirada->pedido_status);
                $pago = $retirada->pedido_venda_id !== null || $status === \App\Enums\StatusPedidoEnum::FINALIZADO;
                // Mesma linha do tempo do acompanhamento do cliente (retirada sem etapa de entrega).
                $etapas = new \App\Support\Pedido\EtapasAcompanhamento($retirada);
                $ehRetirada = ! $retirada->exigeEntrega();
            @endphp

            <div wire:poll.{{ (int) config('pizzaria.salao.polling_mesa_segundos') }}s="atualizar"
                 class="w-full max-w-6xl space-y-4 lg:grid lg:grid-cols-2 lg:items-start lg:gap-6 lg:space-y-0">
                @include('filament.garcom.partials.alerta-pronto')

                <div class="rounded-2xl bg-white p-4 ring-1 ring-gray-200 dark:bg-gray-900 dark:ring-white/10">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <p class="text-lg font-semibold text-gray-900 dark:text-white">{{ $retirada->cliente?->cliente_nome }}</p>
                            <p class="text-sm text-gray-500">{{ \App\Support\Telefone::formatar($retirada->cliente?->cliente_celular) }} · {{ $retirada->garcom?->name_first ?: $retirada->garcom?->name }}</p>
                        </div>
                        <span @class([
                            'shrink-0 rounded-full px-2.5 py-1 text-xs font-semibold',
                            'bg-sky-100 text-sky-800' => $status === \App\Enums\StatusPedidoEnum::ABERTO,
                            'bg-amber-100 text-amber-800' => $status === \App\Enums\StatusPedidoEnum::PREPARANDO,
                            'bg-emerald-500 text-white' => $status === \App\Enums\StatusPedidoEnum::PRONTO,
                            'bg-gray-100 text-gray-700' => in_array($status, [\App\Enums\StatusPedidoEnum::ENTREGUE, \App\Enums\StatusPedidoEnum::FINALIZADO], true),
                            'bg-red-100 text-red-700' => $status === \App\Enums\StatusPedidoEnum::CANCELADO,
                        ])>
                            {{ match ($status) {
                                \App\Enums\StatusPedidoEnum::ABERTO => 'Enviado',
                                \App\Enums\StatusPedidoEnum::PREPARANDO => 'Em preparo',
                                \App\Enums\StatusPedidoEnum::PRONTO => $ehRetirada ? 'Pronto para retirar' : 'Pronto',
                                \App\Enums\StatusPedidoEnum::EM_TRANSPORTE => 'Saiu para entrega',
                                \App\Enums\StatusPedidoEnum::ENTREGUE => $ehRetirada ? 'Retirado' : 'Entregue',
                                \App\Enums\StatusPedidoEnum::FINALIZADO => $ehRetirada ? 'Retirado e pago' : 'Entregue e pago',
                                \App\Enums\StatusPedidoEnum::CANCELADO => 'Cancelado',
                                default => $retirada->pedido_status,
                            } }}
                        </span>
                    </div>

                    @unless ($etapas->cancelado())
                        <x-pedido.passos :etapas="$etapas->etapas()" orientacao="vertical" class="mt-4 rounded-xl bg-gray-50 p-3 dark:bg-white/5" />
                    @endunless

                    <ul class="mt-3 divide-y divide-gray-100 dark:divide-white/10">
                        @foreach ($retirada->item_pedido_pedido_id as $item)
                            <li wire:key="item-{{ $item->id }}" class="flex items-start gap-3 py-2.5">
                                <div class="min-w-0 flex-1">
                                    <p class="text-sm font-medium text-gray-900 dark:text-white">
                                        {{ \App\Support\FormatoQuantidade::item($item->item_pedido_quantidade) }}× {{ $item->nomeProduto() }}
                                    </p>
                                    @foreach ($item->linhasRespostas() as $resposta)
                                        <p class="text-xs text-gray-600 dark:text-gray-300">{{ $resposta }}</p>
                                    @endforeach
                                    @if ($item->adicionaisItemPedido->isNotEmpty())
                                        <p class="text-xs text-gray-500">+ {{ $item->adicionaisItemPedido->map(fn ($a) => $a->adicional?->adicional_nome)->filter()->implode(', ') }}</p>
                                    @endif
                                    @if ($item->item_pedido_observacao)
                                        <p class="text-xs italic text-amber-700 dark:text-amber-400">{{ $item->item_pedido_observacao }}</p>
                                    @endif
                                </div>
                                @if ($item->item_pedido_cortesia)
                            <span class="rounded bg-amber-100 px-1.5 py-0.5 text-xs font-semibold text-amber-800 dark:bg-amber-500/20 dark:text-amber-300">CORTESIA</span>
                        @else
                            <span class="text-sm text-gray-700 dark:text-gray-300">R$ {{ number_format((float) $item->item_pedido_valor, 2, ',', '.') }}</span>
                        @endif
                                @if (! $pago && $status !== \App\Enums\StatusPedidoEnum::CANCELADO && $item->item_pedido_venda_id === null)
                                    <button type="button" wire:click="mountAction('cortesiaItem', { item: {{ $item->id }} })"
                                            class="rounded-lg px-2 py-1 text-xs font-semibold text-amber-700 ring-1 ring-amber-200 active:scale-95 dark:text-amber-400 dark:ring-amber-500/30">
                                        {{ $item->item_pedido_cortesia ? 'Desfazer cortesia' : 'Cortesia' }}
                                    </button>
                                    <button type="button" wire:click="mountAction('cancelarItem', { item: {{ $item->id }} })"
                                            class="rounded-lg px-2 py-1 text-xs font-semibold text-red-600 ring-1 ring-red-200 active:scale-95 dark:ring-red-500/30">
                                        Cancelar
                                    </button>
                                @endif
                            </li>
                        @endforeach
                    </ul>

                    <div class="mt-2 flex justify-between border-t border-gray-100 pt-3 text-xl font-bold text-gray-900 dark:border-white/10 dark:text-white">
                        <span>Total</span>
                        <span>R$ {{ number_format((float) $retirada->pedido_valor_total, 2, ',', '.') }}</span>
                    </div>
                </div>

                <div class="space-y-4">
                @if ($retirada->exigeEntrega())
                    <div class="space-y-1 rounded-2xl bg-white p-4 text-sm ring-1 ring-gray-200 dark:bg-gray-900 dark:ring-white/10">
                        <p class="font-semibold text-gray-900 dark:text-white">Entrega · {{ $retirada->opcaoEntrega?->opcaoentrega_nome }}</p>
                        <p class="text-gray-600 dark:text-gray-300">{{ $retirada->pedido_endereco_entrega }}</p>
                        @foreach ($retirada->pagamentosCombinados as $combinado)
                            <p class="text-gray-600 dark:text-gray-300">
                                {{ $combinado->pg_pedido_opcaopagamento_nome }}: R$ {{ number_format((float) $combinado->pg_pedido_valor, 2, ',', '.') }}
                                @if ($combinado->pg_pedido_valor_troco_para)
                                    (troco para R$ {{ number_format((float) $combinado->pg_pedido_valor_troco_para, 2, ',', '.') }})
                                @endif
                                @if ($combinado->pg_pedido_pago)
                                    <span class="ml-1 inline-flex rounded bg-emerald-50 px-1.5 py-0.5 text-xs font-medium text-emerald-700 dark:bg-emerald-500/10 dark:text-emerald-400">pago</span>
                                @endif
                            </p>
                        @endforeach
                        @if ($retirada->pedido_fiado)
                            <p class="font-medium text-amber-700 dark:text-amber-400">Fiado / a prazo</p>
                            <p class="pt-1 text-xs text-gray-500">O entregador só leva: não cobra. O caixa fecha a venda como fiado.</p>
                        @else
                            <p class="pt-1 text-xs text-gray-500">O entregador leva e cobra pelo Painel do Entregador.</p>
                        @endif
                    </div>
                @endif

                @if (! $retirada->exigeEntrega() && $retirada->pagamentosCombinados->isNotEmpty())
                    <div class="space-y-1 rounded-2xl bg-white p-4 text-sm ring-1 ring-gray-200 dark:bg-gray-900 dark:ring-white/10">
                        <p class="font-semibold text-gray-900 dark:text-white">Pagamento combinado</p>
                        @foreach ($retirada->pagamentosCombinados as $combinado)
                            <p class="text-gray-600 dark:text-gray-300">
                                {{ $combinado->pg_pedido_opcaopagamento_nome }}: R$ {{ number_format((float) $combinado->pg_pedido_valor, 2, ',', '.') }}
                                @if ($combinado->pg_pedido_valor_troco_para)
                                    (troco para R$ {{ number_format((float) $combinado->pg_pedido_valor_troco_para, 2, ',', '.') }})
                                @endif
                                @if ($combinado->pg_pedido_pago)
                                    <span class="ml-1 inline-flex rounded bg-emerald-50 px-1.5 py-0.5 text-xs font-medium text-emerald-700 dark:bg-emerald-500/10 dark:text-emerald-400">pago</span>
                                @endif
                            </p>
                        @endforeach
                        <p class="pt-1 text-xs text-gray-500">O caixa lança essas formas ao fechar a venda do pedido.</p>
                    </div>
                @endif

                @if ($status === \App\Enums\StatusPedidoEnum::PRONTO && ! $retirada->exigeEntrega())
                    <button type="button" wire:click="entregarAoCliente" wire:loading.attr="disabled"
                            class="w-full rounded-xl bg-emerald-600 py-4 text-base font-semibold text-white active:scale-[.98]">
                        Cliente retirou o pedido
                    </button>
                @endif

                @if ($retirada->pedido_fiado && ! $retirada->exigeEntrega())
                    <div class="space-y-1 rounded-2xl bg-white p-4 text-sm ring-1 ring-gray-200 dark:bg-gray-900 dark:ring-white/10">
                        <p class="font-semibold text-amber-700 dark:text-amber-400">Fiado / a prazo</p>
                        <p class="text-xs text-gray-500">Sem cobrança na retirada: o caixa fecha a venda deste pedido como fiado.</p>
                    </div>
                @elseif (! $pago && $status !== \App\Enums\StatusPedidoEnum::CANCELADO && ! $retirada->exigeEntrega())
                    @livewire('mesa-stone-cobranca', ['pedidoId' => $retirada->id], key('stone-retirada-'.$retirada->id))

                    <p class="text-xs text-gray-500 dark:text-gray-400">
                        Dinheiro ou PIX: o caixa lança esta retirada em "Pedidos avulsos" e recebe.
                    </p>
                @elseif ($pago && ! $retirada->exigeEntrega())
                    <p class="rounded-xl bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-700 dark:bg-emerald-500/10 dark:text-emerald-400">Pagamento registrado.</p>
                @endif
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>

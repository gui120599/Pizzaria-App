<x-filament-panels::page>
    <div
        x-data="{
            vendaId: @js($this->vendaId),
            urlCancelarVazia: @js($this->vendaId ? route('venda.cancelar_vazia', ['venda' => $this->vendaId]) : null),
            csrfToken: @js(csrf_token()),
        }"
        x-init="
            window.addEventListener('beforeunload', () => {
                if (urlCancelarVazia) {
                    navigator.sendBeacon(urlCancelarVazia, new URLSearchParams({ _token: csrfToken }));
                }
            });
        "
        @keydown.window.alt.c.prevent="$wire.abrirModalCliente()"
        @keydown.window.alt.p.prevent="$wire.abrirModalPagamento()"
        @keydown.window.alt.e.prevent="$wire.set('abaAtiva', 'pedidos')"
        @keydown.window.alt.m.prevent="$wire.set('abaAtiva', 'mesas')"
        @keydown.window.alt.o.prevent="$wire.set('abaAtiva', 'produtos')"
        @keydown.window.escape="$wire.fecharModalCliente(); $wire.fecharModalPagamento(); $wire.fecharModalCancelar(); $wire.fecharModalDividirConta()"
    >
    @if ($alteracao = $this->venda?->alteracaoAberta)
        <div class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-300">
            <div>
                <p class="font-semibold">Venda #{{ $alteracao->venda_id }} em alteração</p>
                <p class="text-xs">Reaberta por {{ $alteracao->user?->name ?? 'usuário removido' }} em {{ $alteracao->created_at->format('d/m/Y H:i') }} — motivo: {{ $alteracao->motivo }}. Faça as mudanças e finalize a venda para concluir.</p>
            </div>
            @can('alterar_finalizada:venda')
                <button type="button"
                    wire:click="descartarAlteracao"
                    wire:confirm="Descartar as alterações e restaurar a venda como estava antes? (Itens divididos durante a alteração não voltam a ser um só.)"
                    class="rounded-lg border border-amber-200 px-3 py-1.5 text-xs font-semibold hover:bg-amber-100 dark:border-amber-500/30 dark:hover:bg-amber-500/20">
                    Descartar alterações
                </button>
            @endcan
        </div>
    @endif

    <div class="grid grid-cols-1 gap-6 xl:grid-cols-5">
        {{-- Coluna de fontes de itens: abas Pedidos / Mesas / Produtos --}}
        <div class="xl:col-span-3 space-y-4">
            <div class="flex items-center gap-2">
                @foreach (['pedidos' => 'Pedidos', 'mesas' => 'Mesas', 'produtos' => 'Produtos', 'pendentes' => 'Pendentes'] as $aba => $label)
                    <button
                        x-on:click="$wire.set('abaAtiva', '{{ $aba }}').then(() => $nextTick(() => document.querySelector('[data-busca-input]')?.focus()))"
                        type="button"
                        class="px-4 py-2 rounded-lg text-sm font-semibold border transition-colors
                            {{ $abaAtiva === $aba ? 'bg-primary-600 border-primary-600 text-white' : 'border-gray-300 dark:border-white/10 text-gray-600 dark:text-gray-300 hover:border-gray-400 dark:hover:border-white/20' }}"
                    >
                        {{ $label }}
                    </button>
                @endforeach

                @if ($abaAtiva !== $this->abaPadraoAtual())
                    <button
                        wire:click="definirAbaPadrao"
                        type="button"
                        title="Definir '{{ ucfirst($abaAtiva) }}' como aba padrão ao abrir esta página"
                        class="ml-auto flex items-center gap-1 text-xs font-medium text-gray-500 dark:text-gray-400 hover:underline shrink-0"
                    >
                        <x-filament::icon icon="heroicon-o-bookmark" class="h-3.5 w-3.5" />
                        Definir como padrão
                    </button>
                @endif

                @if (in_array($abaAtiva, ['mesas', 'pedidos']))
                    <button
                        wire:click="alternarPadraoCards"
                        type="button"
                        class="{{ $abaAtiva === $this->abaPadraoAtual() ? 'ml-auto' : '' }} text-xs font-medium text-gray-500 dark:text-gray-400 hover:underline shrink-0"
                    >
                        {{ $this->abrirCardsPorPadrao ? 'Ocultar itens por padrão' : 'Mostrar itens por padrão' }}
                    </button>
                @endif
            </div>

            @if ($abaAtiva === 'produtos')
                @if ($erroEstoque)
                    <div class="flex items-start gap-2 px-4 py-3 bg-red-50 dark:bg-red-500/10 border border-red-200 dark:border-red-500/30 rounded-xl text-red-700 dark:text-red-400 text-sm">
                        <x-filament::icon icon="heroicon-o-exclamation-circle" class="h-4 w-4 mt-0.5 shrink-0" />
                        <span class="flex-1">{{ $erroEstoque }}</span>
                        <button wire:click="fecharToastEstoque" type="button" class="text-red-400 hover:text-red-600 shrink-0">
                            <x-filament::icon icon="heroicon-o-x-mark" class="h-4 w-4" />
                        </button>
                    </div>
                @endif
                @if ($avisoEstoque)
                    <div class="flex items-start gap-2 px-4 py-3 bg-amber-50 dark:bg-amber-500/10 border border-amber-200 dark:border-amber-500/30 rounded-xl text-amber-700 dark:text-amber-400 text-sm">
                        <x-filament::icon icon="heroicon-o-exclamation-triangle" class="h-4 w-4 mt-0.5 shrink-0" />
                        <span class="flex-1">{{ $avisoEstoque }}</span>
                        <button wire:click="fecharToastEstoque" type="button" class="text-amber-400 hover:text-amber-600 shrink-0">
                            <x-filament::icon icon="heroicon-o-x-mark" class="h-4 w-4" />
                        </button>
                    </div>
                @endif
                @livewire('venda-produto-selector')
            @elseif ($abaAtiva === 'mesas')
                <div class="relative">
                    <svg class="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-400 dark:text-gray-500 pointer-events-none" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
                    </svg>
                    <input
                        wire:model.live.debounce.300ms="buscaMesa"
                        type="text"
                        data-busca-input
                        placeholder="Buscar mesa ou cliente..."
                        class="w-full pl-9 pr-4 py-2 text-sm border border-gray-300 dark:border-white/10 rounded-xl bg-white dark:bg-gray-900 text-gray-700 dark:text-gray-200 placeholder-gray-400 dark:placeholder-gray-500 focus:outline-none focus:ring-2 focus:ring-primary-500 focus:border-transparent"
                    />
                </div>
                <div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-white/10 divide-y divide-gray-100 dark:divide-white/10 overflow-y-auto" style="max-height: clamp(20rem, 65vh, 52rem)">
                    @forelse ($this->mesas as $sessaoMesa)
                        @php
                            $itensDaMesa = $sessaoMesa->pedidos->flatMap(fn ($p) => $p->item_pedido_pedido_id);
                            $situacoes = $itensDaMesa->mapWithKeys(fn ($item) => [$item->id => $this->situacaoDoItem($item)]);
                            $qtdItensPendentes = $situacoes->filter(fn ($s) => $s === 'livre')->count();
                            $mesaLancada = $this->itensEstaoLancadosNestaVenda($itensDaMesa);
                            $somaPorSituacao = fn (array $quais) => (float) $itensDaMesa->filter(fn ($item) => in_array($situacoes[$item->id], $quais, true))->sum('item_pedido_valor');
                            // Chips por pessoa: só os itens que ainda podem entrar nesta venda.
                            $pessoas = $itensDaMesa
                                ->filter(fn ($item) => in_array($situacoes[$item->id], ['livre', 'nesta'], true))
                                ->groupBy(fn ($item) => $item->item_pedido_cliente_id ?? 'sem_cliente')
                                ->map(fn ($itens, $chave) => [
                                    'chave' => $chave,
                                    'nome' => $chave === 'sem_cliente' ? 'Mesa' : ($itens->first()->cliente?->cliente_nome ?? 'Cliente'),
                                    'valor' => (float) $itens->sum('item_pedido_valor'),
                                    'lancada' => $itens->every(fn ($item) => $situacoes[$item->id] === 'nesta'),
                                ]);
                        @endphp
                        <div wire:key="mesa-{{ $sessaoMesa->id }}" class="p-4 space-y-2" x-data="{ aberto: @js($this->abrirCardsPorPadrao) }">
                            <div class="flex items-center justify-between gap-2">
                                <button type="button" x-on:click="aberto = !aberto" class="flex items-center gap-2 text-left min-w-0">
                                    <x-filament::icon icon="heroicon-o-chevron-right" x-bind:class="aberto ? 'rotate-90' : ''" class="h-3.5 w-3.5 text-gray-400 dark:text-gray-500 transition-transform shrink-0" />
                                    <div class="min-w-0">
                                        <p class="text-sm font-semibold text-gray-800 dark:text-gray-200 truncate">{{ $sessaoMesa->mesa->mesa_nome }}</p>
                                        <p class="text-xs text-gray-400 dark:text-gray-500">{{ $sessaoMesa->cliente->cliente_nome }} · {{ $qtdItensPendentes }} {{ Str::plural('item', $qtdItensPendentes) }} a cobrar</p>
                                    </div>
                                </button>
                                <button type="button"
                                    onclick="window.open('{{ route('sessaoMesa.imprimir', ['id' => $sessaoMesa->id]) }}', '_blank', 'width=600,height=400')"
                                    title="Imprimir comanda"
                                    class="text-gray-400 dark:text-gray-500 hover:text-gray-600 dark:hover:text-gray-300 shrink-0">
                                    <x-filament::icon icon="heroicon-o-printer" class="h-4 w-4" />
                                </button>
                                <label class="flex items-center gap-2 shrink-0 cursor-pointer select-none">
                                    <span class="text-xs font-medium text-gray-600 dark:text-gray-300">Mesa inteira</span>
                                    <input
                                        type="checkbox"
                                        wire:loading.attr="disabled"
                                        @checked($mesaLancada)
                                        x-on:change="$event.target.checked ? $wire.lancarItensDaMesa({{ $sessaoMesa->id }}) : $wire.removerItensDaMesa({{ $sessaoMesa->id }})"
                                        class="h-4 w-4 rounded border-gray-300 dark:border-white/20 dark:bg-gray-900 text-primary-600 focus:ring-primary-500 disabled:opacity-50"
                                    />
                                </label>
                            </div>

                            <div x-show="aberto" x-cloak class="pl-6 space-y-2">
                                @if ($pessoas->keys()->reject(fn ($chave) => $chave === 'sem_cliente')->isNotEmpty())
                                    <div class="flex flex-wrap gap-1.5">
                                        @foreach ($pessoas as $pessoa)
                                            <button type="button"
                                                wire:key="mesa-{{ $sessaoMesa->id }}-pessoa-{{ $pessoa['chave'] }}"
                                                wire:loading.attr="disabled"
                                                wire:click="alternarClienteDaMesa({{ $sessaoMesa->id }}, @js($pessoa['chave']))"
                                                title="{{ $pessoa['lancada'] ? 'Retirar os itens desta pessoa' : 'Lançar os itens desta pessoa' }}"
                                                @class([
                                                    'inline-flex items-center gap-1 rounded-full border px-2.5 py-1 text-xs font-medium transition disabled:opacity-50',
                                                    'border-primary-600 bg-primary-600 text-white' => $pessoa['lancada'],
                                                    'border-gray-300 text-gray-700 hover:border-primary-500 hover:text-primary-600 dark:border-white/20 dark:text-gray-200' => ! $pessoa['lancada'],
                                                ])>
                                                @if ($pessoa['lancada'])
                                                    <x-filament::icon icon="heroicon-m-check" class="h-3 w-3" />
                                                @endif
                                                {{ $pessoa['nome'] }} · R$ {{ number_format($pessoa['valor'], 2, ',', '.') }}
                                            </button>
                                        @endforeach
                                    </div>
                                @endif

                                @forelse ($sessaoMesa->pedidos as $pedido)
                                    @continue($pedido->item_pedido_pedido_id->isEmpty())
                                    <div wire:key="mesa-{{ $sessaoMesa->id }}-pedido-{{ $pedido->id }}" class="space-y-1">
                                        <label class="flex items-center gap-2 cursor-pointer select-none text-[11px] font-semibold uppercase tracking-wide text-gray-400 dark:text-gray-500">
                                            <input
                                                type="checkbox"
                                                wire:loading.attr="disabled"
                                                @checked($this->itensEstaoLancadosNestaVenda($pedido->item_pedido_pedido_id))
                                                @disabled($pedido->item_pedido_pedido_id->every(fn ($item) => in_array($situacoes[$item->id], ['outra', 'paga'], true)))
                                                x-on:change="$wire.alternarPedido({{ $pedido->id }})"
                                                class="h-3.5 w-3.5 rounded border-gray-300 dark:border-white/20 dark:bg-gray-900 text-primary-600 focus:ring-primary-500 disabled:opacity-40"
                                            />
                                            Pedido #{{ $pedido->id }} · {{ $pedido->created_at?->format('H:i') }}
                                        </label>
                                        <div class="pl-5 space-y-1">
                                            @foreach ($pedido->item_pedido_pedido_id as $itemPedido)
                                                @include('filament.pages.operar-venda.item-pedido', ['itemPedido' => $itemPedido, 'mostrarPessoa' => true])
                                            @endforeach
                                        </div>
                                    </div>
                                @empty
                                    <p class="text-xs text-gray-400 dark:text-gray-500">Nenhum item pendente.</p>
                                @endforelse

                                @if ($itensDaMesa->isNotEmpty())
                                    <p class="flex flex-wrap gap-x-3 border-t border-gray-100 pt-1.5 text-[11px] text-gray-500 dark:border-white/10 dark:text-gray-400">
                                        <span>A cobrar: <strong>R$ {{ number_format($somaPorSituacao(['livre']), 2, ',', '.') }}</strong></span>
                                        <span>Nesta venda: <strong>R$ {{ number_format($somaPorSituacao(['nesta']), 2, ',', '.') }}</strong></span>
                                        @if ($somaPorSituacao(['outra', 'paga']) > 0)
                                            <span>Outras vendas: R$ {{ number_format($somaPorSituacao(['outra', 'paga']), 2, ',', '.') }}</span>
                                        @endif
                                    </p>
                                @endif
                            </div>
                        </div>
                    @empty
                        <div class="p-10 text-center text-sm text-gray-400 dark:text-gray-500">Nenhuma mesa aberta no momento.</div>
                    @endforelse
                </div>
            @elseif ($abaAtiva === 'pedidos')
                <div class="relative">
                    <svg class="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-400 dark:text-gray-500 pointer-events-none" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
                    </svg>
                    <input
                        wire:model.live.debounce.300ms="buscaPedido"
                        type="text"
                        data-busca-input
                        placeholder="Buscar por número do pedido ou cliente..."
                        class="w-full pl-9 pr-4 py-2 text-sm border border-gray-300 dark:border-white/10 rounded-xl bg-white dark:bg-gray-900 text-gray-700 dark:text-gray-200 placeholder-gray-400 dark:placeholder-gray-500 focus:outline-none focus:ring-2 focus:ring-primary-500 focus:border-transparent"
                    />
                </div>
                <div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-white/10 divide-y divide-gray-100 dark:divide-white/10 overflow-y-auto" style="max-height: clamp(20rem, 65vh, 52rem)">
                    @forelse ($this->pedidosAvulsos as $pedido)
                        @php $pedidoLancado = $this->itensEstaoLancadosNestaVenda($pedido->item_pedido_pedido_id); @endphp
                        <div wire:key="pedido-avulso-{{ $pedido->id }}" class="p-4 space-y-2" x-data="{ aberto: @js($this->abrirCardsPorPadrao) }">
                            <div class="flex items-center justify-between gap-2">
                                <button type="button" x-on:click="aberto = !aberto" class="flex items-center gap-2 text-left min-w-0">
                                    <x-filament::icon icon="heroicon-o-chevron-right" x-bind:class="aberto ? 'rotate-90' : ''" class="h-3.5 w-3.5 text-gray-400 dark:text-gray-500 transition-transform shrink-0" />
                                    <div class="min-w-0">
                                        <p class="text-sm font-semibold text-gray-800 dark:text-gray-200 truncate">Pedido #{{ $pedido->id }}</p>
                                        <p class="text-xs text-gray-400 dark:text-gray-500">{{ $pedido->cliente->cliente_nome }} · R$ {{ number_format((float) $pedido->pedido_valor_total, 2, ',', '.') }}</p>
                                    </div>
                                </button>
                                <button type="button"
                                    onclick="window.open('{{ $pedido->linkImpressao() }}', '_blank', 'width=600,height=400')"
                                    title="Imprimir pedido"
                                    class="text-gray-400 dark:text-gray-500 hover:text-gray-600 dark:hover:text-gray-300 shrink-0">
                                    <x-filament::icon icon="heroicon-o-printer" class="h-4 w-4" />
                                </button>
                                <label class="flex items-center gap-2 shrink-0 cursor-pointer select-none">
                                    <span class="text-xs font-medium text-gray-600 dark:text-gray-300">Lançado</span>
                                    <input
                                        type="checkbox"
                                        wire:loading.attr="disabled"
                                        @checked($pedidoLancado)
                                        x-on:change="$event.target.checked ? $wire.lancarPedidoAvulso({{ $pedido->id }}) : $wire.removerPedidoAvulso({{ $pedido->id }})"
                                        class="h-4 w-4 rounded border-gray-300 dark:border-white/20 dark:bg-gray-900 text-primary-600 focus:ring-primary-500 disabled:opacity-50"
                                    />
                                </label>
                            </div>

                            <div x-show="aberto" x-cloak class="pl-6 space-y-1">
                                @foreach ($pedido->item_pedido_pedido_id as $itemPedido)
                                    @include('filament.pages.operar-venda.item-pedido', ['itemPedido' => $itemPedido])
                                @endforeach
                            </div>
                        </div>
                    @empty
                        <div class="p-10 text-center text-sm text-gray-400 dark:text-gray-500">Nenhum pedido avulso pendente.</div>
                    @endforelse
                </div>
            @elseif ($abaAtiva === 'pendentes')
                <div class="relative">
                    <svg class="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-400 dark:text-gray-500 pointer-events-none" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
                    </svg>
                    <input
                        wire:model.live.debounce.300ms="buscaPendentes"
                        type="text"
                        data-busca-input
                        placeholder="Buscar por cliente, nº da venda ou do pedido..."
                        class="w-full pl-9 pr-4 py-2 text-sm border border-gray-300 dark:border-white/10 rounded-xl bg-white dark:bg-gray-900 text-gray-700 dark:text-gray-200 placeholder-gray-400 dark:placeholder-gray-500 focus:outline-none focus:ring-2 focus:ring-primary-500 focus:border-transparent"
                    />
                </div>
                @php $debitosPendentes = $this->debitosPendentes; @endphp
                @if ($debitosPendentes->isNotEmpty())
                    <div class="flex flex-wrap items-center justify-between gap-2 px-1 text-xs text-gray-500 dark:text-gray-400">
                        <span>{{ $debitosPendentes->count() }} {{ $debitosPendentes->count() === 1 ? 'cliente' : 'clientes' }} devendo</span>
                        <label class="flex items-center gap-1.5">
                            <input type="checkbox" wire:model.live="pendentesPorMes" class="h-3.5 w-3.5 rounded border-gray-300 dark:border-white/20 dark:bg-gray-900 text-primary-600 focus:ring-primary-500" />
                            Agrupar por mês
                        </label>
                        <span>Total em aberto <strong class="text-gray-800 dark:text-gray-200">R$ {{ number_format($debitosPendentes->sum('total'), 2, ',', '.') }}</strong></span>
                    </div>
                @endif
                <div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-white/10 divide-y divide-gray-100 dark:divide-white/10 overflow-y-auto" style="max-height: clamp(20rem, 65vh, 52rem)">
                    @forelse ($debitosPendentes as $debito)
                        <x-debitos-cliente
                            wire:key="pendente-cliente-{{ $debito['cliente']?->id ?? 0 }}-{{ $pendentesPorMes ? 'mes' : 'lista' }}"
                            :debito="$debito"
                            :receber="true"
                            :somente-vendas="true"
                            :por-mes="$pendentesPorMes"
                            :aberto="$pendentesPorMes || $debitosPendentes->count() === 1" />
                    @empty
                        <div class="p-10 text-center text-sm text-gray-400 dark:text-gray-500">Nenhuma venda fiado pendente de recebimento.</div>
                    @endforelse
                </div>
            @endif
        </div>

        {{-- Coluna da venda atual: carrinho, cliente, pagamento, totais --}}
        <div class="xl:col-span-2 space-y-4">
            <div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-white/10 overflow-hidden">
                <div class="px-4 py-3 border-b border-gray-100 dark:border-white/10">
                    <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-200">{{ $this->vendaId ? 'Itens da venda #'.$this->vendaId : 'Nova venda' }}</h3>
                </div>

                <div class="divide-y divide-gray-100 dark:divide-white/10 overflow-y-auto" style="max-height: clamp(16rem, 45vh, 36rem)">
                    @forelse ($this->itensCarrinho as $item)
                        <div wire:key="item-carrinho-{{ $item->id }}" class="px-4 py-3 space-y-2">
                            <div class="flex items-start justify-between gap-2">
                                <div class="min-w-0">
                                    <x-item-nome :item="$item" class="block text-sm font-medium text-gray-800 dark:text-gray-200" />
                                    @if ($item->item_venda_cortesia)
                                        <span class="mt-0.5 inline-flex rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-bold text-amber-900 dark:bg-amber-500/20 dark:text-amber-300">CORTESIA</span>
                                    @endif
                                </div>
                                <button wire:click="mountAction('cortesiaLinha', { item: {{ $item->id }} })" type="button" title="{{ $item->item_venda_cortesia ? 'Desfazer cortesia' : 'Dar item de cortesia' }}" class="ml-auto text-gray-400 dark:text-gray-500 hover:text-amber-600 dark:hover:text-amber-400 shrink-0">
                                    <x-filament::icon icon="heroicon-o-gift" class="h-4 w-4" />
                                </button>
                                <button wire:click="removerItemCarrinho({{ $item->id }})" type="button" class="text-gray-400 dark:text-gray-500 hover:text-red-600 dark:hover:text-red-400 shrink-0">
                                    <x-filament::icon icon="heroicon-o-trash" class="h-4 w-4" />
                                </button>
                            </div>

                            <div class="flex items-center justify-between gap-3">
                                <div class="flex items-center gap-2">
                                    <button
                                        wire:click="atualizarQtdItem({{ $item->id }}, {{ max(0, (float) $item->item_venda_quantidade - 1) }})"
                                        type="button"
                                        class="w-7 h-7 rounded-full border border-gray-300 dark:border-white/10 text-gray-600 dark:text-gray-300 hover:border-gray-400 dark:hover:border-white/20 flex items-center justify-center"
                                    >
                                        <x-filament::icon icon="heroicon-o-minus" class="h-3.5 w-3.5" />
                                    </button>
                                    <span class="text-sm font-semibold w-8 text-center text-gray-800 dark:text-gray-200">{{ rtrim(rtrim(number_format((float) $item->item_venda_quantidade, 3, ',', '.'), '0'), ',') }}</span>
                                    <button
                                        wire:click="atualizarQtdItem({{ $item->id }}, {{ (float) $item->item_venda_quantidade + 1 }})"
                                        type="button"
                                        class="w-7 h-7 rounded-full border border-gray-300 dark:border-white/10 text-gray-600 dark:text-gray-300 hover:border-gray-400 dark:hover:border-white/20 flex items-center justify-center"
                                    >
                                        <x-filament::icon icon="heroicon-o-plus" class="h-3.5 w-3.5" />
                                    </button>
                                </div>

                                <div class="flex items-center gap-1 text-xs text-gray-500 dark:text-gray-400">
                                    <span>Desc. R$</span>
                                    <input
                                        type="text"
                                        inputmode="decimal"
                                        value="{{ number_format((float) $item->item_venda_desconto, 2, ',', '.') }}"
                                        x-on:input="$el.value = Currency.masking($el.value, {locales:'pt-BR'})"
                                        x-on:change="$wire.atualizarDescontoItem({{ $item->id }}, Number($el.value.replace(/\D/g, '')) / 100)"
                                        class="w-16 text-xs border border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100 rounded-md px-1.5 py-1 text-right focus:outline-none focus:ring-1 focus:ring-primary-500"
                                    />
                                </div>

                                <span class="text-sm font-semibold text-gray-800 dark:text-gray-200">
                                    @if ($item->item_venda_cortesia)
                                        <span class="mr-1 text-xs font-normal text-gray-400 line-through">R$ {{ number_format((float) $item->item_venda_valor_tabela, 2, ',', '.') }}</span>
                                    @endif
                                    R$ {{ number_format((float) $item->item_venda_valor, 2, ',', '.') }}
                                </span>
                            </div>
                        </div>
                    @empty
                        <div class="px-4 py-10 text-center text-sm text-gray-400 dark:text-gray-500">
                            Nenhum item lançado ainda.
                        </div>
                    @endforelse
                </div>
            </div>

            <div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-white/10 p-4 flex items-center justify-between gap-3">
                @if ($this->venda?->cliente)
                    <div class="min-w-0">
                        <p class="text-xs text-gray-400 dark:text-gray-500">Cliente</p>
                        <p class="text-sm font-semibold text-gray-800 dark:text-gray-200 truncate">{{ $this->venda->cliente->cliente_nome }}</p>
                        @if ($this->saldoDevedorDoCliente > 0)
                            <button wire:click="verDebitosDoCliente" type="button" title="Total a receber do cliente, inclusive títulos lançados no Financeiro (a aba Pendentes mostra só os de vendas)" class="text-xs font-medium text-danger-600 dark:text-danger-400 hover:underline">
                                Deve R$ {{ number_format($this->saldoDevedorDoCliente, 2, ',', '.') }} · ver pedidos
                            </button>
                        @endif
                        @php $haverCard = $this->haverDoCliente; @endphp
                        <div class="flex flex-wrap items-center gap-x-2 text-xs">
                            @if (($haverCard['saldo'] ?? 0) > 0)
                                <span class="font-medium text-success-700 dark:text-success-400">Em haver R$ {{ number_format($haverCard['saldo'], 2, ',', '.') }}</span>
                            @endif
                            @can('lancar:haver_cliente')
                                <button wire:click="abrirModalAdiantamentoHaver" type="button" class="text-primary-700 dark:text-primary-400 hover:underline">+ Adiantamento em haver</button>
                            @endcan
                        </div>
                    </div>
                    <div class="flex gap-2 shrink-0">
                        <button wire:click="abrirModalCliente" type="button" class="text-xs text-primary-700 dark:text-primary-400 hover:underline">Trocar</button>
                        <button wire:click="removerClienteDaVenda" type="button" class="text-xs text-red-600 dark:text-red-400 hover:underline">Remover</button>
                    </div>
                @else
                    <span class="text-sm text-gray-400 dark:text-gray-500">Nenhum cliente vinculado</span>
                    <button wire:click="abrirModalCliente" type="button" class="text-xs font-semibold text-primary-700 dark:text-primary-400 hover:underline shrink-0">Selecionar cliente</button>
                @endif
            </div>

            <div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-white/10 p-4 space-y-3">
                <div class="flex items-center justify-between gap-3">
                    <span class="text-xs font-medium text-gray-500 dark:text-gray-400">Desconto percentual</span>
                    @if ($this->venda?->venda_desconto_percentual)
                        <div class="flex items-center gap-2">
                            <span class="text-sm font-semibold text-gray-800 dark:text-gray-200">{{ rtrim(rtrim(number_format((float) $this->venda->venda_desconto_percentual, 2, ',', '.'), '0'), ',') }}%</span>
                            <button wire:click="desfazerDescontoPercentual" type="button" class="text-xs text-red-600 dark:text-red-400 hover:underline">Desfazer</button>
                        </div>
                    @else
                        <form wire:submit="aplicarDescontoPercentual($refs.percentual.value)" class="flex items-center gap-2">
                            <input x-ref="percentual" type="number" step="0.01" min="0" max="100" placeholder="%" class="w-16 text-xs border border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100 rounded-md px-1.5 py-1 text-right focus:outline-none focus:ring-1 focus:ring-primary-500" />
                            <button type="submit" class="text-xs font-semibold text-primary-700 dark:text-primary-400 hover:underline">Aplicar</button>
                        </form>
                    @endif
                </div>

                <div class="flex items-center justify-between gap-3">
                    <span class="text-xs font-medium text-gray-500 dark:text-gray-400">Frete</span>
                    <div class="flex items-center gap-1">
                        <span class="text-xs text-gray-400 dark:text-gray-500">R$</span>
                        <input
                            type="text"
                            inputmode="decimal"
                            value="{{ number_format((float) $this->venda?->venda_valor_frete, 2, ',', '.') }}"
                            x-on:input="$el.value = Currency.masking($el.value, {locales:'pt-BR'})"
                            x-on:change="$wire.atualizarFrete(Number($el.value.replace(/\D/g, '')) / 100)"
                            class="w-20 text-xs border border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100 rounded-md px-1.5 py-1 text-right focus:outline-none focus:ring-1 focus:ring-primary-500"
                        />
                    </div>
                </div>

                @if ($this->taxaServicoDasMesas > 0)
                    @php
                        $taxaRemovida = (bool) $this->venda?->venda_taxa_servico_removida;
                    @endphp
                    <div class="flex items-center justify-between gap-3">
                        <span class="flex items-center gap-2 text-xs font-medium text-gray-500 dark:text-gray-400">
                            Taxa de serviço (mesa)
                            @if ($taxaRemovida)
                                <button type="button" wire:click="restaurarTaxaServico" class="font-semibold text-primary-600 hover:underline dark:text-primary-400">
                                    Incluir taxa
                                </button>
                            @else
                                <button type="button" wire:click="mountAction('removerTaxaServico')" class="font-semibold text-danger-600 hover:underline dark:text-danger-400">
                                    Tirar taxa
                                </button>
                            @endif
                        </span>
                        <span @class([
                            'text-xs font-semibold',
                            'text-gray-400 line-through dark:text-gray-500' => $taxaRemovida,
                            'text-gray-800 dark:text-gray-200' => ! $taxaRemovida,
                        ])>R$ {{ number_format($taxaRemovida ? $this->taxaServicoDasMesas : (float) $this->venda->venda_valor_taxa_servico, 2, ',', '.') }}</span>
                    </div>
                @endif

                @if ($descontoPedidoVenda = $this->descontoPedidoDaVenda)
                    <div class="flex items-center justify-between gap-3 text-xs text-green-700 dark:text-green-400">
                        <span class="min-w-0">{{ $descontoPedidoVenda['nome'] }} <span class="text-gray-400 dark:text-gray-500">(já nos itens)</span></span>
                        <span class="shrink-0">− R$ {{ number_format($descontoPedidoVenda['valor'], 2, ',', '.') }}</span>
                    </div>
                @endif

                @php $cortesiasDaVenda = (float) $this->itensCarrinho->where('item_venda_cortesia', true)->sum('item_venda_valor_tabela'); @endphp
                @if ($cortesiasDaVenda > 0)
                    <div class="flex items-center justify-between text-xs text-amber-700 dark:text-amber-400">
                        <span>Cortesias (a preço de tabela)</span>
                        <span>R$ {{ number_format($cortesiasDaVenda, 2, ',', '.') }}</span>
                    </div>
                @endif

                <div class="border-t border-gray-100 dark:border-white/10 pt-3 flex items-center justify-between">
                    <span class="text-sm font-semibold text-gray-700 dark:text-gray-200">Total</span>
                    <span class="text-lg font-bold text-gray-900 dark:text-white">R$ {{ number_format((float) $this->venda?->venda_valor_total, 2, ',', '.') }}</span>
                </div>
                <div class="flex items-center justify-between text-xs text-gray-500 dark:text-gray-400">
                    <span>Pago</span>
                    <span>R$ {{ number_format((float) $this->venda?->venda_valor_pago, 2, ',', '.') }}</span>
                </div>
                <div class="flex items-center justify-between text-xs text-gray-500 dark:text-gray-400">
                    <span>Troco</span>
                    <span>R$ {{ number_format((float) $this->venda?->venda_valor_troco, 2, ',', '.') }}</span>
                </div>
                @if ($this->valorAguardandoMaquininha > 0)
                    <div class="flex items-center justify-between text-xs text-amber-700 dark:text-amber-400">
                        <span>Aguardando na maquininha</span>
                        <span>R$ {{ number_format($this->valorAguardandoMaquininha, 2, ',', '.') }}</span>
                    </div>
                @endif
                @if ($this->venda)
                    <div class="flex items-center justify-between text-sm font-semibold text-gray-700 dark:text-gray-200">
                        <span>Restante a receber</span>
                        <span>R$ {{ number_format($this->valorRestante, 2, ',', '.') }}</span>
                    </div>
                @endif
            </div>

            @if ($this->excedenteVenda > 0)
                <div class="space-y-2 rounded-xl border border-danger-200 bg-danger-50 px-4 py-3 text-sm text-danger-800 dark:border-danger-500/30 dark:bg-danger-500/10 dark:text-danger-300">
                    <p class="font-semibold">Recebido R$ {{ number_format($this->excedenteVenda, 2, ',', '.') }} a mais que o total.</p>
                    <p class="text-xs">Antes de finalizar, dê destino ao excedente: gere crédito em haver para o cliente ou estorne o valor na maquininha (o estorno volta sozinho para o sistema).</p>
                    @can('lancar:haver_cliente')
                        <button wire:click="abrirModalGerarHaver" type="button" class="rounded-lg bg-danger-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-danger-700">Gerar haver para o cliente</button>
                    @endcan
                </div>
            @endif

            <div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-white/10 overflow-hidden">
                <div class="px-4 py-3 border-b border-gray-100 dark:border-white/10 flex items-center justify-between">
                    <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-200">Pagamentos</h3>
                    <div class="flex items-center gap-3">
                        @if ($this->temFormaStone && $this->maquininhasStone->isNotEmpty() && $this->valorDevidoStone > 0)
                            <button wire:click="abrirModalStoneTotal" type="button" class="text-xs font-semibold text-primary-700 dark:text-primary-400 hover:underline">Lançar total na maquininha</button>
                        @endif
                        <button wire:click="abrirModalDividirConta" type="button" class="text-xs font-semibold text-gray-500 dark:text-gray-400 hover:underline">Dividir conta</button>
                        <button wire:click="abrirModalPagamento" type="button" class="text-xs font-semibold text-primary-700 dark:text-primary-400 hover:underline">Adicionar</button>
                    </div>
                </div>
                @if ($this->cobrancasStoneAbertas->isNotEmpty())
                    {{-- Pagamento na maquininha chega pelo webhook: recarrega pagamentos e saldo sozinho. --}}
                    <div wire:poll.5s class="hidden"></div>
                @endif
                @foreach ($this->cobrancasStoneAbertas as $cobrancaAberta)
                    @php $pagoNaCobranca = (float) $cobrancaAberta->stp_valor_pago; @endphp
                    <div wire:key="cobranca-stone-{{ $cobrancaAberta->id }}" class="flex items-center justify-between gap-3 border-b border-amber-200 bg-amber-50 px-4 py-2 text-xs text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-300">
                        <span class="min-w-0">
                            Cobrança aberta na maquininha {{ $cobrancaAberta->maquininha?->nome }}:
                            R$ {{ number_format((float) $cobrancaAberta->stp_valor_solicitado, 2, ',', '.') }}
                            @if ($pagoNaCobranca > 0)
                                (já pago R$ {{ number_format($pagoNaCobranca, 2, ',', '.') }})
                            @endif
                        </span>
                        <button wire:click="abrirCobrancaStone({{ $cobrancaAberta->id }})" type="button" class="shrink-0 font-semibold underline">Acompanhar</button>
                    </div>
                @endforeach
                <div class="divide-y divide-gray-100 dark:divide-white/10">
                    @forelse ($this->pagamentosLancados as $pagamento)
                        <div wire:key="pagamento-{{ $pagamento->id }}" class="px-4 py-2 flex items-center justify-between gap-2">
                            <span class="min-w-0 text-sm text-gray-700 dark:text-gray-300">
                                {{ $pagamento->opcaoPagamento?->opcaopag_nome }}
                                @if ($pagamento->pagamentoPedido)
                                    <span class="ml-1 inline-flex rounded bg-gray-100 px-1.5 py-0.5 text-[10px] font-medium text-gray-600 dark:bg-white/10 dark:text-gray-300">pedido #{{ $pagamento->pagamentoPedido->pg_pedido_pedido_id }}</span>
                                    @if ($pagamento->pagamentoPedido->pg_pedido_pago)
                                        <span class="ml-1 inline-flex rounded bg-success-50 px-1.5 py-0.5 text-[10px] font-medium text-success-700 dark:bg-success-500/10 dark:text-success-400">pago no pedido</span>
                                    @endif
                                @endif
                            </span>
                            <div class="flex items-center gap-3">
                                <span class="text-sm font-semibold text-gray-800 dark:text-gray-200">R$ {{ number_format((float) $pagamento->pg_venda_valor_pagamento, 2, ',', '.') }}</span>
                                @if ($pagamento->pg_venda_tipo_integracao === 'integrated')
                                    <span title="Recebido na maquininha Stone. Para desfazer, estorne na Stone." class="inline-flex rounded bg-success-50 px-1.5 py-0.5 text-[10px] font-medium text-success-700 dark:bg-success-500/10 dark:text-success-400">Stone · confirmado</span>
                                @else
                                    <button wire:click="editarPagamento({{ $pagamento->id }})" type="button" class="text-gray-400 dark:text-gray-500 hover:text-primary-600 dark:hover:text-primary-400">
                                        <x-filament::icon icon="heroicon-o-pencil" class="h-4 w-4" />
                                    </button>
                                    <button wire:click="removerPagamento({{ $pagamento->id }})" type="button" class="text-gray-400 dark:text-gray-500 hover:text-red-600 dark:hover:text-red-400">
                                        <x-filament::icon icon="heroicon-o-trash" class="h-4 w-4" />
                                    </button>
                                @endif
                            </div>
                        </div>
                    @empty
                        <div class="px-4 py-6 text-center text-sm text-gray-400 dark:text-gray-500">Nenhum pagamento lançado.</div>
                    @endforelse
                </div>
            </div>

            @error('finalizar')
                <div class="bg-red-50 dark:bg-red-500/10 border border-red-200 dark:border-red-500/30 text-red-700 dark:text-red-400 text-sm rounded-lg px-4 py-3">{{ $message }}</div>
            @enderror

            @if ($this->venda?->venda_cliente_id)
                <div class="space-y-2">
                    <label class="flex items-center gap-2 text-xs text-gray-600 dark:text-gray-300 cursor-pointer select-none">
                        <input type="checkbox" wire:model.live="vendaFiado" class="h-4 w-4 rounded border-gray-300 dark:border-white/20 dark:bg-gray-900 text-primary-600 focus:ring-primary-500" />
                        Vender fiado / a prazo (saldo em aberto vira título a receber)
                    </label>

                    @if ($vendaFiado)
                        <div class="pl-6 space-y-1">
                            <label class="text-xs font-medium text-gray-500 dark:text-gray-400">Vencimento do saldo</label>
                            <input wire:model="fiadoVencimento" type="date" class="w-full text-sm border border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100 rounded-lg px-3 py-2 focus:outline-none focus:ring-2 focus:ring-primary-500" />

                            @php $limiteDisponivel = $this->limiteCreditoDisponivel; @endphp
                            <p class="text-xs {{ $limiteDisponivel === null ? 'text-red-600 dark:text-red-400' : 'text-gray-400 dark:text-gray-500' }}">
                                @if ($limiteDisponivel === null)
                                    Cliente sem limite de crédito configurado — cadastre um limite antes de vender fiado.
                                @else
                                    Crédito disponível do cliente: R$ {{ number_format($limiteDisponivel, 2, ',', '.') }}
                                @endif
                            </p>
                            <p class="text-xs text-gray-400 dark:text-gray-500">
                                Pagamentos combinados no pedido não entram na venda fiado (ficam salvos no pedido e voltam se desmarcar). Só o que foi marcado como já efetuado permanece.
                            </p>
                        </div>
                    @endif
                </div>
            @endif

            <div class="flex gap-2">
                <button wire:click="finalizarVenda" wire:loading.attr="disabled" type="button" class="flex-1 py-3 rounded-lg text-sm font-semibold bg-primary-600 text-white hover:bg-primary-700 disabled:opacity-50">
                    Finalizar venda
                </button>
                <button wire:click="abrirModalCancelar" type="button" class="px-4 py-3 rounded-lg text-sm font-semibold border border-red-300 dark:border-red-500/30 text-red-600 dark:text-red-400 hover:bg-red-50 dark:hover:bg-red-500/10">
                    Cancelar
                </button>
            </div>
        </div>
    </div>

    {{-- Modal Cancelar --}}
    @if ($modalCancelarAberta)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" wire:click.self="fecharModalCancelar">
            <div class="bg-white dark:bg-gray-800 rounded-xl shadow-xl w-full max-w-sm">
                <div class="px-4 py-3 border-b border-gray-100 dark:border-white/10 flex items-center justify-between">
                    <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-200">Cancelar venda</h3>
                    <button wire:click="fecharModalCancelar" type="button" class="text-gray-400 dark:text-gray-500 hover:text-gray-600 dark:hover:text-gray-300">
                        <x-filament::icon icon="heroicon-o-x-mark" class="h-5 w-5" />
                    </button>
                </div>
                <div class="p-4 space-y-3">
                    <label class="text-xs font-medium text-gray-500 dark:text-gray-400">Motivo do cancelamento</label>
                    <select wire:model="motivoCancelamento" class="w-full text-sm border border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100 rounded-lg px-3 py-2 focus:outline-none focus:ring-2 focus:ring-primary-500">
                        <option value="">Selecione...</option>
                        @foreach (\App\Enums\MotivoCancelamentoEnum::paraSelect() as $valor => $label)
                            <option value="{{ $valor }}">{{ $label }}</option>
                        @endforeach
                    </select>
                    <button wire:click="confirmarCancelamento" type="button" class="w-full py-2 rounded-lg text-sm font-semibold bg-red-600 text-white hover:bg-red-700">
                        Confirmar cancelamento
                    </button>
                </div>
            </div>
        </div>
    @endif

    {{-- Modal Emissão de NFC-e --}}
    @if ($modalNfeAberta)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
            <div class="bg-white dark:bg-gray-800 rounded-xl shadow-xl w-full max-w-sm">
                <div class="px-4 py-3 border-b border-gray-100 dark:border-white/10">
                    <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-200">Emissão de NFC-e</h3>
                </div>
                <div class="p-4 space-y-3">
                    @if ($nfeAvisoModal)
                        <div class="bg-amber-50 dark:bg-amber-500/10 border border-amber-200 dark:border-amber-500/30 text-amber-700 dark:text-amber-400 text-xs rounded-lg px-3 py-2">
                            {{ $nfeAvisoModal }}
                        </div>
                    @endif
                    @if ($nfeStatusModal === 'processando')
                        <div wire:poll.3s="verificarStatusNfe" class="flex flex-col items-center gap-3 py-4 text-center">
                            <svg class="animate-spin h-6 w-6 text-primary-600" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
                            </svg>
                            <p class="text-sm text-gray-600 dark:text-gray-300">Emitindo NFC-e, aguarde...</p>
                            <p class="text-xs text-gray-400 dark:text-gray-500">A emissão é processada de forma assíncrona pela NFe.io — isso pode levar alguns segundos.</p>
                        </div>
                        <button wire:click="fecharModalNfe" type="button" class="w-full py-2 rounded-lg text-sm font-semibold border border-gray-300 dark:border-white/10 text-gray-600 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-white/5">
                            Continuar mesmo assim
                        </button>
                    @elseif ($nfeStatusModal === 'erro')
                        <div class="bg-red-50 dark:bg-red-500/10 border border-red-200 dark:border-red-500/30 text-red-700 dark:text-red-400 text-sm rounded-lg px-3 py-2">
                            {{ $nfeErroModal }}
                        </div>
                        <div class="flex gap-2">
                            <button wire:click="iniciarEmissaoNfe" type="button" class="flex-1 py-2 rounded-lg text-sm font-semibold bg-primary-600 text-white hover:bg-primary-700">
                                Tentar novamente
                            </button>
                            <button wire:click="fecharModalNfe" type="button" class="flex-1 py-2 rounded-lg text-sm font-semibold border border-gray-300 dark:border-white/10 text-gray-600 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-white/5">
                                Continuar sem NFC-e
                            </button>
                        </div>
                    @elseif ($nfeStatusModal === 'emitido')
                        <div class="flex flex-col items-center gap-2 py-2 text-center">
                            <x-filament::icon icon="heroicon-o-check-circle" class="h-8 w-8 text-emerald-500" />
                            <p class="text-sm font-medium text-gray-700 dark:text-gray-200">NFC-e emitida com sucesso!</p>
                        </div>
                        <div class="flex gap-2">
                            <button type="button"
                                onclick="window.open('{{ route('venda.imprimir_NFE', ['id_nfe' => $nfeInvoiceId]) }}', '_blank')"
                                class="flex-1 py-2 rounded-lg text-sm font-semibold border border-gray-300 dark:border-white/10 text-gray-600 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-white/5">
                                Ver DANFE
                            </button>
                            <button wire:click="fecharModalNfe" type="button" class="flex-1 py-2 rounded-lg text-sm font-semibold bg-primary-600 text-white hover:bg-primary-700">
                                Concluir
                            </button>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    @endif

    {{-- Modal Cobrança na maquininha Stone --}}
    @if ($modalStoneAberta)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
            <div class="bg-white dark:bg-gray-800 rounded-xl shadow-xl w-full max-w-sm">
                <div class="px-4 py-3 border-b border-gray-100 dark:border-white/10">
                    <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-200">Cobrança na maquininha</h3>
                </div>
                <div class="p-4 space-y-3">
                    @if ($stoneStatusModal === 'aguardando')
                        @php
                            $cobrancaAtual = $this->cobrancaStoneAtual();
                            $pagoAtual = (float) ($cobrancaAtual?->stp_valor_pago ?? 0);
                        @endphp
                        <div wire:poll.3s="verificarStatusStone" class="flex flex-col items-center gap-3 py-2 text-center">
                            <svg class="animate-spin h-6 w-6 text-primary-600" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
                            </svg>
                            <p class="text-sm text-gray-600 dark:text-gray-300">Aguardando o pagamento na maquininha…</p>
                            <p class="text-xs text-gray-400 dark:text-gray-500">No Pedido Direto a maquininha já abriu a tela de pagamento. No Listado, selecione o pedido na lista do POS.</p>
                        </div>
                        @if ($cobrancaAtual)
                            <dl class="space-y-1 text-sm">
                                <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">Enviado</dt><dd class="font-medium text-gray-700 dark:text-gray-200">R$ {{ number_format((float) $cobrancaAtual->stp_valor_solicitado, 2, ',', '.') }}</dd></div>
                                <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">Já pago na maquininha</dt><dd class="font-medium text-gray-700 dark:text-gray-200">R$ {{ number_format($pagoAtual, 2, ',', '.') }}</dd></div>
                                <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">Em aberto no POS</dt><dd class="font-semibold text-amber-700 dark:text-amber-400">R$ {{ number_format(max(0, (float) $cobrancaAtual->stp_valor_solicitado - $pagoAtual), 2, ',', '.') }}</dd></div>
                            </dl>
                        @endif
                        <div class="flex flex-col gap-2">
                            @if ($pagoAtual > 0)
                                <button wire:click="encerrarRestanteStone" wire:confirm="Encerrar a cobrança na maquininha? O que falta deve ser recebido em outra forma de pagamento." wire:loading.attr="disabled" type="button" class="w-full py-2 rounded-lg text-sm font-semibold bg-primary-600 text-white hover:bg-primary-700 disabled:opacity-50">
                                    Encerrar: o restante foi pago em outra forma
                                </button>
                            @else
                                <button wire:click="cancelarCobrancaStone" wire:confirm="Cancelar a cobrança na maquininha?" wire:loading.attr="disabled" type="button" class="w-full py-2 rounded-lg text-sm font-semibold border border-red-300 dark:border-red-500/30 text-red-600 dark:text-red-400 hover:bg-red-50 dark:hover:bg-red-500/10 disabled:opacity-50">
                                    Cancelar cobrança
                                </button>
                            @endif
                            <button wire:click="fecharModalStone" type="button" class="w-full py-2 rounded-lg text-sm font-semibold border border-gray-300 dark:border-white/10 text-gray-600 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-white/5">
                                Fechar
                            </button>
                        </div>
                    @elseif ($stoneStatusModal === 'encerrado')
                        <div class="flex flex-col items-center gap-2 py-2 text-center">
                            <x-filament::icon icon="heroicon-o-check-circle" class="h-8 w-8 text-emerald-500" />
                            <p class="text-sm font-medium text-gray-700 dark:text-gray-200">Cobrança encerrada na maquininha.</p>
                            @if ($this->valorRestante > 0)
                                <p class="text-xs text-gray-500 dark:text-gray-400">Faltam R$ {{ number_format($this->valorRestante, 2, ',', '.') }}: lance o pagamento em outra forma para finalizar a venda.</p>
                            @endif
                        </div>
                        <button wire:click="fecharModalStone" type="button" class="w-full py-2 rounded-lg text-sm font-semibold bg-primary-600 text-white hover:bg-primary-700">
                            Concluir
                        </button>
                    @elseif ($stoneStatusModal === 'pago')
                        <div class="flex flex-col items-center gap-2 py-2 text-center">
                            <x-filament::icon icon="heroicon-o-check-circle" class="h-8 w-8 text-emerald-500" />
                            <p class="text-sm font-medium text-gray-700 dark:text-gray-200">Pagamento confirmado!</p>
                        </div>
                        <button wire:click="fecharModalStone" type="button" class="w-full py-2 rounded-lg text-sm font-semibold bg-primary-600 text-white hover:bg-primary-700">
                            Concluir
                        </button>
                    @elseif ($stoneStatusModal === 'erro')
                        <div class="bg-red-50 dark:bg-red-500/10 border border-red-200 dark:border-red-500/30 text-red-700 dark:text-red-400 text-sm rounded-lg px-3 py-2">
                            {{ $stoneErroModal }}
                        </div>
                        <div class="flex gap-2">
                            <button wire:click="fecharModalStone" type="button" class="flex-1 py-2 rounded-lg text-sm font-semibold border border-gray-300 dark:border-white/10 text-gray-600 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-white/5">
                                Fechar
                            </button>
                        </div>
                    @elseif ($stoneStatusModal === 'indeterminado')
                        <div class="bg-amber-50 dark:bg-amber-500/10 border border-amber-200 dark:border-amber-500/30 text-amber-800 dark:text-amber-300 text-sm rounded-lg px-3 py-2">
                            {{ $stoneErroModal ?: 'Não foi possível confirmar se a cobrança chegou à maquininha. Não envie de novo: reconsulte na Stone.' }}
                        </div>
                        <div class="flex gap-2">
                            <button wire:click="reconsultarCobrancaStone" wire:loading.attr="disabled" type="button" class="flex-1 py-2 rounded-lg text-sm font-semibold bg-primary-600 text-white hover:bg-primary-700 disabled:opacity-50">
                                Reconsultar na Stone
                            </button>
                            <button wire:click="fecharModalStone" type="button" class="flex-1 py-2 rounded-lg text-sm font-semibold border border-gray-300 dark:border-white/10 text-gray-600 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-white/5">
                                Fechar
                            </button>
                        </div>
                    @elseif ($stoneStatusModal === 'cancelado')
                        <div class="flex flex-col items-center gap-2 py-2 text-center">
                            <x-filament::icon icon="heroicon-o-x-circle" class="h-8 w-8 text-gray-400" />
                            <p class="text-sm text-gray-600 dark:text-gray-300">Cobrança cancelada.</p>
                        </div>
                        <button wire:click="fecharModalStone" type="button" class="w-full py-2 rounded-lg text-sm font-semibold border border-gray-300 dark:border-white/10 text-gray-600 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-white/5">
                            Fechar
                        </button>
                    @endif
                </div>
            </div>
        </div>
    @endif

    {{-- Modal "Lançar pedido total na maquininha" (modelo Listado) --}}
    @if ($modalStoneTotalAberta)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" wire:click.self="fecharModalStoneTotal">
            <div class="bg-white dark:bg-gray-800 rounded-xl shadow-xl w-full max-w-sm">
                <div class="px-4 py-3 border-b border-gray-100 dark:border-white/10 flex items-center justify-between">
                    <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-200">Lançar pedido na maquininha</h3>
                    <button wire:click="fecharModalStoneTotal" type="button" class="text-gray-400 dark:text-gray-500 hover:text-gray-600 dark:hover:text-gray-300">
                        <x-filament::icon icon="heroicon-o-x-mark" class="h-5 w-5" />
                    </button>
                </div>
                <div class="p-4 space-y-3">
                    <div>
                        <label class="text-xs font-medium text-gray-500 dark:text-gray-400">Maquininha Stone</label>
                        <select wire:model="stoneTotalMaquininhaId" class="w-full text-sm border border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100 rounded-lg px-3 py-2 mt-1 focus:outline-none focus:ring-2 focus:ring-primary-500">
                            <option value="">Selecione...</option>
                            @foreach ($this->maquininhasStone as $id => $nome)
                                <option value="{{ $id }}">{{ $nome }}</option>
                            @endforeach
                        </select>
                    </div>

                    <p class="text-xs text-gray-500 dark:text-gray-400">
                        O pedido vai para a lista do POS com o valor restante
                        (<strong class="text-gray-700 dark:text-gray-200">R$ {{ number_format($this->valorDevidoStone, 2, ',', '.') }}</strong>{{ $this->valorAguardandoMaquininha > 0 ? ', descontado o que já aguarda na maquininha' : '' }}).
                        Se a mesa pagar em partes, a cada pagamento a maquininha recebe um novo pedido só com o que falta.
                        A forma (crédito, débito ou PIX) é escolhida na maquininha.
                    </p>

                    @error('stoneTotal')
                        <p class="text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror

                    <div class="flex gap-2">
                        <button wire:click="lancarPedidoTotalStone" wire:loading.attr="disabled" type="button" class="flex-1 py-2 rounded-lg text-sm font-semibold bg-primary-600 text-white hover:bg-primary-700 disabled:opacity-50">
                            Lançar pedido
                        </button>
                        <button wire:click="fecharModalStoneTotal" type="button" class="px-4 py-2 rounded-lg text-sm font-semibold border border-gray-300 dark:border-white/10 text-gray-600 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-white/5">
                            Cancelar
                        </button>
                    </div>
                </div>
            </div>
        </div>
    @endif

    {{-- Modal Cliente --}}
    @if ($modalClienteAberta)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" wire:click.self="fecharModalCliente">
            <div class="bg-white dark:bg-gray-800 rounded-xl shadow-xl w-full max-w-lg max-h-[85vh] overflow-y-auto">
                <div class="px-4 py-3 border-b border-gray-100 dark:border-white/10 flex items-center justify-between">
                    <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-200">Selecionar cliente</h3>
                    <button wire:click="fecharModalCliente" type="button" class="text-gray-400 dark:text-gray-500 hover:text-gray-600 dark:hover:text-gray-300">
                        <x-filament::icon icon="heroicon-o-x-mark" class="h-5 w-5" />
                    </button>
                </div>

                <div class="p-4 space-y-4">
                    <div>
                        <input
                            wire:model.live.debounce.300ms="buscaCliente"
                            type="text"
                            placeholder="Buscar por nome, CPF, CNPJ ou telefone..."
                            class="w-full text-sm border border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100 rounded-lg px-3 py-2 focus:outline-none focus:ring-2 focus:ring-primary-500"
                        />

                        @if ($this->clientesEncontrados->isNotEmpty())
                            <div class="mt-2 border border-gray-100 dark:border-white/10 rounded-lg divide-y divide-gray-100 dark:divide-white/10 max-h-48 overflow-y-auto">
                                @foreach ($this->clientesEncontrados as $cliente)
                                    <button
                                        wire:click="selecionarCliente({{ $cliente->id }})"
                                        type="button"
                                        class="w-full text-left px-3 py-2 text-sm hover:bg-gray-50 dark:hover:bg-white/5"
                                    >
                                        <span class="font-medium text-gray-800 dark:text-gray-200">{{ $cliente->cliente_nome }}</span>
                                        <span class="text-xs text-gray-400 dark:text-gray-500">{{ $cliente->cliente_cpf ?? $cliente->cliente_cnpj ?? \App\Support\Telefone::formatar($cliente->cliente_celular) }}</span>
                                    </button>
                                @endforeach
                            </div>
                        @elseif (trim($buscaCliente) !== '')
                            <p class="mt-2 text-xs text-gray-400 dark:text-gray-500">Nenhum cliente encontrado.</p>
                        @endif
                    </div>

                    <div class="border-t border-gray-100 dark:border-white/10 pt-4 space-y-3">
                        <p class="text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wide">Ou cadastre rápido por CPF/CNPJ</p>

                        <div class="grid grid-cols-2 gap-3">
                            <div class="col-span-2">
                                <input wire:model="clienteAdHocNome" type="text" placeholder="Nome" class="w-full text-sm border border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100 rounded-lg px-3 py-2 focus:outline-none focus:ring-2 focus:ring-primary-500" />
                                @error('cliente_nome') <span class="text-xs text-red-600 dark:text-red-400">{{ $message }}</span> @enderror
                            </div>
                            <div>
                                <input wire:model="clienteAdHocCpf" type="text" placeholder="CPF" class="w-full text-sm border border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100 rounded-lg px-3 py-2 focus:outline-none focus:ring-2 focus:ring-primary-500" />
                            </div>
                            <div>
                                <input wire:model="clienteAdHocCnpj" type="text" placeholder="CNPJ" class="w-full text-sm border border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100 rounded-lg px-3 py-2 focus:outline-none focus:ring-2 focus:ring-primary-500" />
                            </div>
                            <div>
                                <input wire:model="clienteAdHocTelefone" type="tel" inputmode="tel" placeholder="Celular (62) 99999-9999" x-mask:dynamic="{{ \App\Support\Telefone::MASCARA_ALPINE }}" class="w-full text-sm border border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100 rounded-lg px-3 py-2 focus:outline-none focus:ring-2 focus:ring-primary-500" />
                                @error('cliente_celular') <span class="text-xs text-red-600 dark:text-red-400">{{ $message }}</span> @enderror
                            </div>
                            <div>
                                <input wire:model="clienteAdHocEmail" type="email" placeholder="E-mail" class="w-full text-sm border border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100 rounded-lg px-3 py-2 focus:outline-none focus:ring-2 focus:ring-primary-500" />
                                @error('cliente_email') <span class="text-xs text-red-600 dark:text-red-400">{{ $message }}</span> @enderror
                            </div>
                        </div>

                        <button wire:click="salvarClienteAdHoc" type="button" class="w-full py-2 rounded-lg text-sm font-semibold bg-primary-600 text-white hover:bg-primary-700">
                            Cadastrar e vincular
                        </button>
                    </div>
                </div>
            </div>
        </div>
    @endif

    {{-- Modal Pagamento --}}
    @if ($modalPagamentoAberta)
        @php
            $opcaoSelecionada = $this->opcoesPagamento->firstWhere('id', $opcaoPagamentoSelecionadaId);
            $emEdicaoPagamento = (bool) $pagamentoEmEdicaoId;
            $escolhaModo = $this->escolhaModoRecebimentoVisivel;
            $ehStone = $escolhaModo && $modoRecebimento === 'stone';
            $ehCarteira = (bool) $opcaoSelecionada?->opcaopag_carteira_influenciador;
            $ehHaver = (bool) $opcaoSelecionada?->opcaopag_haver_cliente;
            $semTroco = $ehStone || $ehCarteira || $ehHaver;
        @endphp
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" wire:click.self="fecharModalPagamento">
            <div class="bg-white dark:bg-gray-800 rounded-xl shadow-xl w-full max-w-md max-h-[85vh] overflow-y-auto">
                <div class="px-4 py-3 border-b border-gray-100 dark:border-white/10 flex items-center justify-between">
                    <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-200">{{ $emEdicaoPagamento ? 'Editar pagamento' : 'Registrar pagamento' }}</h3>
                    <button wire:click="fecharModalPagamento" type="button" class="text-gray-400 dark:text-gray-500 hover:text-gray-600 dark:hover:text-gray-300">
                        <x-filament::icon icon="heroicon-o-x-mark" class="h-5 w-5" />
                    </button>
                </div>

                <div class="p-4 space-y-3">
                    @php $sugestaoPagamento = $this->sugestaoPagamentoPedido; @endphp
                    @if ($sugestaoPagamento)
                        <div class="flex items-start gap-2 bg-amber-50 dark:bg-amber-500/10 border border-amber-200 dark:border-amber-500/20 text-amber-800 dark:text-amber-300 text-xs rounded-lg p-2">
                            <x-filament::icon icon="heroicon-o-information-circle" class="h-4 w-4 shrink-0 mt-0.5" />
                            <div class="space-y-0.5">
                                @if ($sugestaoPagamento['descricao'])
                                    <p>Forma de pagamento indicada no pedido: <span class="font-semibold">{{ $sugestaoPagamento['descricao'] }}</span></p>
                                @endif
                                @foreach ($sugestaoPagamento['observacoes'] as $observacao)
                                    <p>Obs.: {{ $observacao }}</p>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    <div>
                        <label class="text-xs font-medium text-gray-500 dark:text-gray-400">Forma de pagamento</label>
                        <div class="grid grid-cols-2 gap-2 mt-1">
                            @foreach ($this->opcoesPagamento as $opcao)
                                <label class="relative flex items-center justify-center px-3 py-2 rounded-lg border text-sm font-medium text-center cursor-pointer transition-colors
                                    border-gray-300 dark:border-white/10 text-gray-600 dark:text-gray-300
                                    has-[:checked]:border-primary-500 has-[:checked]:bg-primary-50 has-[:checked]:text-primary-700
                                    dark:has-[:checked]:bg-primary-500/10 dark:has-[:checked]:text-primary-400">
                                    <input type="radio" wire:model.live="opcaoPagamentoSelecionadaId" value="{{ $opcao->id }}" class="sr-only" />
                                    {{ $opcao->opcaopag_nome }}
                                </label>
                            @endforeach
                        </div>
                    </div>

                    @if ($escolhaModo)
                        <div>
                            <label class="text-xs font-medium text-gray-500 dark:text-gray-400">Como receber</label>
                            <div class="grid grid-cols-2 gap-2 mt-1">
                                @foreach (['manual' => 'Lançar manual', 'stone' => 'Cobrar na Stone'] as $valorModo => $rotuloModo)
                                    <label class="relative flex items-center justify-center px-3 py-2 rounded-lg border text-sm font-medium text-center cursor-pointer transition-colors
                                        border-gray-300 dark:border-white/10 text-gray-600 dark:text-gray-300
                                        has-[:checked]:border-primary-500 has-[:checked]:bg-primary-50 has-[:checked]:text-primary-700
                                        dark:has-[:checked]:bg-primary-500/10 dark:has-[:checked]:text-primary-400">
                                        <input type="radio" wire:model.live="modoRecebimento" value="{{ $valorModo }}" class="sr-only" />
                                        {{ $rotuloModo }}
                                    </label>
                                @endforeach
                            </div>
                            <p class="text-xs text-gray-400 dark:text-gray-500 mt-1">
                                {{ $ehStone ? 'A cobrança vai para a maquininha Connect e o pagamento é lançado quando ela confirmar.' : 'Registra o pagamento já feito em qualquer maquininha, com bandeira e autorização.' }}
                            </p>
                        </div>
                    @endif

                    @if ($ehCarteira)
                        <div class="space-y-2">
                            <label class="text-xs font-medium text-gray-500 dark:text-gray-400">Código de resgate do influenciador</label>
                            <div class="flex gap-2">
                                <input wire:model="codigoCarteira" type="text" inputmode="numeric" maxlength="6" placeholder="6 dígitos"
                                    wire:keydown.enter.prevent="verificarCodigoCarteira"
                                    class="flex-1 min-w-0 text-sm tracking-widest border border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100 rounded-lg px-3 py-2 focus:outline-none focus:ring-2 focus:ring-primary-500" />
                                <button type="button" wire:click="verificarCodigoCarteira"
                                    class="px-3 rounded-lg border border-gray-300 dark:border-white/10 text-sm font-semibold text-gray-700 dark:text-gray-200 hover:bg-gray-50 dark:hover:bg-white/5">
                                    Verificar
                                </button>
                            </div>
                            @error('codigoCarteira')
                                <p class="text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                            @enderror
                            @if ($carteiraInfo)
                                <div class="text-xs bg-green-50 dark:bg-green-500/10 border border-green-200 dark:border-green-500/20 text-green-800 dark:text-green-300 rounded-lg p-2 space-y-0.5">
                                    <p><strong>{{ $carteiraInfo['nome'] }}</strong></p>
                                    <p>Saldo: R$ {{ number_format($carteiraInfo['saldo'], 2, ',', '.') }}</p>
                                    <p>Máximo neste pagamento: R$ {{ number_format($carteiraInfo['limite'], 2, ',', '.') }}</p>
                                </div>
                            @endif
                        </div>
                    @endif

                    @if ($ehHaver)
                        @php $haverInfo = $this->haverDoCliente; @endphp
                        @if ($haverInfo === null)
                            <p class="text-xs bg-amber-50 dark:bg-amber-500/10 border border-amber-200 dark:border-amber-500/20 text-amber-800 dark:text-amber-300 rounded-lg p-2">Vincule o cliente à venda para pagar com o saldo em haver dele.</p>
                        @else
                            <div class="text-xs bg-green-50 dark:bg-green-500/10 border border-green-200 dark:border-green-500/20 text-green-800 dark:text-green-300 rounded-lg p-2 space-y-0.5">
                                <p><strong>{{ $this->venda->cliente?->cliente_nome }}</strong></p>
                                <p>Saldo em haver: R$ {{ number_format($haverInfo['saldo'], 2, ',', '.') }}</p>
                                <p>Máximo neste pagamento: R$ {{ number_format($haverInfo['limite'], 2, ',', '.') }}</p>
                            </div>
                        @endif
                    @endif

                    @if ($ehStone)
                        <div>
                            <label class="text-xs font-medium text-gray-500 dark:text-gray-400">Maquininha Stone</label>
                            <select wire:model="stoneMaquininhaId" class="w-full text-sm border border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100 rounded-lg px-3 py-2 mt-1 focus:outline-none focus:ring-2 focus:ring-primary-500">
                                <option value="">Selecione...</option>
                                @foreach ($this->maquininhasStone as $id => $nome)
                                    <option value="{{ $id }}">{{ $nome }}</option>
                                @endforeach
                            </select>
                            @if ($this->maquininhasStone->isEmpty())
                                <p class="text-xs text-amber-600 dark:text-amber-400 mt-1">Nenhuma maquininha com Stone Connect ativo e número de série cadastrada.</p>
                            @endif
                        </div>
                    @endif

                    @if ($opcaoSelecionada?->tipoMaquininha() && ! $ehStone && $this->maquininhas->isNotEmpty())
                        <div>
                            <label class="text-xs font-medium text-gray-500 dark:text-gray-400">Maquininha</label>
                            <select wire:model="maquininhaPagamentoId" class="w-full text-sm border border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100 rounded-lg px-3 py-2 mt-1 focus:outline-none focus:ring-2 focus:ring-primary-500">
                                <option value="">Selecione...</option>
                                @foreach ($this->maquininhas as $id => $nome)
                                    <option value="{{ $id }}">{{ $nome }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif

                    @if ($opcaoSelecionada?->opcaopag_requer_bandeira && ! $ehStone)
                        <div>
                            <label class="text-xs font-medium text-gray-500 dark:text-gray-400">Cartão / bandeira</label>
                            <select wire:model="cartaoId" class="w-full text-sm border border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100 rounded-lg px-3 py-2 mt-1 focus:outline-none focus:ring-2 focus:ring-primary-500">
                                <option value="">Selecione...</option>
                                @foreach ($this->cartoes as $cartao)
                                    <option value="{{ $cartao->id }}">{{ $cartao->cartao_bandeira }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif

                    @if ($opcaoSelecionada?->opcaopag_requer_autorizacao && ! $ehStone)
                        <div>
                            <label class="text-xs font-medium text-gray-500 dark:text-gray-400">Número de autorização</label>
                            <input
                                wire:model="numeroAutorizacaoCartao"
                                type="text"
                                x-on:keydown.enter.prevent="$wire.registrarPagamento()"
                                class="w-full text-sm border border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100 rounded-lg px-3 py-2 mt-1 focus:outline-none focus:ring-2 focus:ring-primary-500"
                            />
                        </div>
                    @endif

                    <div
                        class="grid grid-cols-2 gap-3"
                        wire:key="pg-valores-{{ $codigoCarteiraId ?? 'x' }}-{{ $ehHaver ? 'h' : 'n' }}"
                        x-data="{
                            recebido: @js(number_format($this->valorPagamento, 2, ',', '.')),
                            pagoCliente: @js($this->valorPagoPeloCliente > 0 ? number_format($this->valorPagoPeloCliente, 2, ',', '.') : ''),
                            parseValor(v) { return parseFloat(String(v).replace(/\./g, '').replace(',', '.')) || 0; },
                            get troco() { return Math.max(0, this.parseValor(this.pagoCliente) - this.parseValor(this.recebido)); },
                        }"
                    >
                        <div @class(['col-span-2' => $semTroco])>
                            <label class="text-xs font-medium text-gray-500 dark:text-gray-400">{{ $ehStone ? 'Valor a cobrar (R$)' : 'Valor recebido (R$)' }}</label>
                            <input
                                type="text"
                                inputmode="decimal"
                                x-bind:value="recebido"
                                x-on:input="$el.value = Currency.masking($el.value, {locales:'pt-BR'}); recebido = $el.value"
                                x-on:blur="$wire.set('valorPagamento', parseValor(recebido))"
                                class="w-full text-sm border border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100 rounded-lg px-3 py-2 mt-1 text-right focus:outline-none focus:ring-2 focus:ring-primary-500"
                            />
                        </div>
                        @unless ($semTroco)
                            <div>
                                <label class="text-xs font-medium text-gray-500 dark:text-gray-400">Pago pelo cliente (R$)</label>
                                <input
                                    type="text"
                                    inputmode="decimal"
                                    x-bind:value="pagoCliente"
                                    x-on:input="$el.value = Currency.masking($el.value, {locales:'pt-BR'}); pagoCliente = $el.value"
                                    x-on:blur="$wire.set('valorPagoPeloCliente', parseValor(pagoCliente))"
                                    x-on:keydown.enter.prevent="$wire.set('valorPagoPeloCliente', parseValor(pagoCliente)).then(() => $wire.registrarPagamento())"
                                    class="w-full text-sm border border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100 rounded-lg px-3 py-2 mt-1 text-right focus:outline-none focus:ring-2 focus:ring-primary-500"
                                />
                            </div>
                        @endunless
                        <div class="col-span-2 flex items-center justify-between text-xs px-1">
                            <span class="text-gray-500 dark:text-gray-400">Restante: <strong class="text-gray-700 dark:text-gray-200">R$ {{ number_format($this->valorRestante, 2, ',', '.') }}</strong></span>
                            @unless ($semTroco)
                                <span class="text-gray-500 dark:text-gray-400">Troco: <strong class="text-green-600 dark:text-green-400" x-text="'R$ ' + troco.toLocaleString('pt-BR', {minimumFractionDigits:2, maximumFractionDigits:2})"></strong></span>
                            @endunless
                        </div>
                        @unless ($semTroco)
                            <div class="col-span-2 flex items-center gap-2 text-xs px-1" x-show="troco > 0" x-cloak>
                                <span class="text-gray-500 dark:text-gray-400">Troco em:</span>
                                @foreach (\App\Enums\FormaTrocoEnum::cases() as $formaTrocoOpcao)
                                    <button
                                        type="button"
                                        wire:click="$set('formaTroco', '{{ $formaTrocoOpcao->value }}')"
                                        @class([
                                            'px-2 py-1 rounded-md border font-medium',
                                            'bg-primary-600 border-primary-600 text-white' => $this->formaTroco === $formaTrocoOpcao->value,
                                            'border-gray-300 dark:border-white/10 text-gray-600 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-white/5' => $this->formaTroco !== $formaTrocoOpcao->value,
                                        ])
                                    >{{ $formaTrocoOpcao->getLabel() }}</button>
                                @endforeach
                            </div>
                        @endunless
                    </div>

                    @error('valorPagamento')
                        <p class="text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror

                    @if ($avisoDesconto = $this->avisoDescontoPedidoPagamento)
                        <p class="text-xs rounded-lg border border-amber-200 dark:border-amber-500/20 bg-amber-50 dark:bg-amber-500/10 text-amber-800 dark:text-amber-300 p-2">
                            O desconto "{{ $avisoDesconto['nome'] }}" vale só para pagamento em {{ $avisoDesconto['formas'] }}.
                            Ao registrar esta forma, ele sai e o total sobe R$ {{ number_format($avisoDesconto['valor'], 2, ',', '.') }}.
                        </p>
                    @endif

                    @if ($opcaoSelecionada && (float) $opcaoSelecionada->opcaopag_valor_percentual_taxa > 0)
                        <p class="text-xs text-gray-400 dark:text-gray-500">
                            {{ $opcaoSelecionada->opcaopag_tipo_taxa === 'ACRESCENTAR' ? 'Acréscimo' : 'Desconto' }}
                            de {{ rtrim(rtrim(number_format((float) $opcaoSelecionada->opcaopag_valor_percentual_taxa, 2, ',', '.'), '0'), ',') }}%
                            aplicado automaticamente sobre o valor recebido.
                        </p>
                    @endif

                    <button wire:click="registrarPagamento" wire:loading.attr="disabled" type="button" class="w-full py-2 rounded-lg text-sm font-semibold bg-primary-600 text-white hover:bg-primary-700 disabled:opacity-50">
                        {{ $ehStone ? 'Enviar cobrança para a maquininha' : ($emEdicaoPagamento ? 'Salvar alterações' : 'Confirmar pagamento') }}
                    </button>
                </div>
            </div>
        </div>
    @endif

    {{-- Modal Dividir conta --}}
    @if ($modalDividirContaAberta)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" wire:click.self="fecharModalDividirConta">
            <div class="bg-white dark:bg-gray-800 rounded-xl shadow-xl w-full max-w-sm">
                <div class="px-4 py-3 border-b border-gray-100 dark:border-white/10 flex items-center justify-between">
                    <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-200">Dividir conta</h3>
                    <button wire:click="fecharModalDividirConta" type="button" class="text-gray-400 dark:text-gray-500 hover:text-gray-600 dark:hover:text-gray-300">
                        <x-filament::icon icon="heroicon-o-x-mark" class="h-5 w-5" />
                    </button>
                </div>
                <div class="p-4 space-y-3">
                    <p class="text-xs text-gray-500 dark:text-gray-400">
                        Restante a pagar: <strong class="text-gray-700 dark:text-gray-200">R$ {{ number_format($this->valorRestante, 2, ',', '.') }}</strong>
                    </p>
                    <div>
                        <label class="text-xs font-medium text-gray-500 dark:text-gray-400">Quantidade de pessoas</label>
                        <input wire:model.live="dividirContaQtdPessoas" type="number" min="1" step="1" class="w-full text-sm border border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100 rounded-lg px-3 py-2 mt-1 focus:outline-none focus:ring-2 focus:ring-primary-500" />
                    </div>
                    <div>
                        <label class="text-xs font-medium text-gray-500 dark:text-gray-400">Forma de pagamento padrão</label>
                        <select wire:model="dividirContaOpcaoPagamentoId" class="w-full text-sm border border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100 rounded-lg px-3 py-2 mt-1 focus:outline-none focus:ring-2 focus:ring-primary-500">
                            <option value="">Selecione...</option>
                            @foreach ($this->opcoesPagamento as $opcao)
                                <option value="{{ $opcao->id }}">{{ $opcao->opcaopag_nome }}</option>
                            @endforeach
                        </select>
                    </div>
                    @if ($dividirContaQtdPessoas > 0)
                        <p class="text-xs text-gray-400 dark:text-gray-500">
                            {{ $dividirContaQtdPessoas }}x de aproximadamente R$ {{ number_format($this->valorRestante / max(1, $dividirContaQtdPessoas), 2, ',', '.') }}
                        </p>
                    @endif
                    @error('dividirConta')
                        <p class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>
                    @enderror
                    <button wire:click="dividirConta($wire.dividirContaQtdPessoas, $wire.dividirContaOpcaoPagamentoId)" type="button" class="w-full py-2 rounded-lg text-sm font-semibold bg-primary-600 text-white hover:bg-primary-700">
                        Confirmar divisão
                    </button>
                </div>
            </div>
        </div>
    @endif

    {{-- Modal Registrar recebimento (aba Pendentes) --}}
    @if ($modalGerarHaverAberto)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" wire:click.self="fecharModalGerarHaver">
            <div class="bg-white dark:bg-gray-800 rounded-xl shadow-xl w-full max-w-sm">
                <div class="px-4 py-3 border-b border-gray-100 dark:border-white/10 flex items-center justify-between">
                    <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-200">Gerar haver com o excedente</h3>
                    <button wire:click="fecharModalGerarHaver" type="button" class="text-gray-400 dark:text-gray-500 hover:text-gray-600 dark:hover:text-gray-300">
                        <x-filament::icon icon="heroicon-o-x-mark" class="h-5 w-5" />
                    </button>
                </div>
                <div class="p-4 space-y-3">
                    @if ($this->venda?->cliente)
                        <p class="text-xs text-gray-500 dark:text-gray-400">
                            O crédito fica com <strong>{{ $this->venda->cliente->cliente_nome }}</strong>. Se for outra pessoa, troque o cliente da venda antes.
                        </p>
                    @else
                        <p class="text-xs bg-amber-50 dark:bg-amber-500/10 border border-amber-200 dark:border-amber-500/20 text-amber-800 dark:text-amber-300 rounded-lg p-2">
                            Vincule à venda o cliente que pagou a mais (card Cliente › Selecionar cliente).
                        </p>
                    @endif
                    <div>
                        <label class="text-xs font-medium text-gray-500 dark:text-gray-400">Valor (R$) — excedente R$ {{ number_format($this->excedenteVenda, 2, ',', '.') }}</label>
                        <input
                            type="text"
                            inputmode="decimal"
                            value="{{ number_format($valorGerarHaver, 2, ',', '.') }}"
                            x-on:input="$el.value = Currency.masking($el.value, {locales:'pt-BR'})"
                            x-on:blur="$wire.set('valorGerarHaver', Currency.unmaskedValue)"
                            class="w-full text-sm border border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100 rounded-lg px-3 py-2 mt-1 text-right focus:outline-none focus:ring-2 focus:ring-primary-500"
                        />
                    </div>
                    <div>
                        <label class="text-xs font-medium text-gray-500 dark:text-gray-400">Observação (opcional)</label>
                        <input wire:model="observacaoGerarHaver" type="text" maxlength="255" class="w-full text-sm border border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100 rounded-lg px-3 py-2 mt-1 focus:outline-none focus:ring-2 focus:ring-primary-500" />
                    </div>
                    @error('gerarHaver')
                        <p class="text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                    <button wire:click="confirmarGerarHaver" type="button" @disabled(! $this->venda?->cliente) class="w-full py-2 rounded-lg text-sm font-semibold bg-primary-600 text-white hover:bg-primary-700 disabled:opacity-50">
                        Gerar crédito em haver
                    </button>
                </div>
            </div>
        </div>
    @endif

    @if ($modalRecebimentoAberto)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" wire:click.self="fecharModalRecebimento">
            <div class="bg-white dark:bg-gray-800 rounded-xl shadow-xl w-full max-w-sm">
                <div class="px-4 py-3 border-b border-gray-100 dark:border-white/10 flex items-center justify-between">
                    <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-200">{{ $recebimentoEhAdiantamentoHaver ? 'Adiantamento em haver' : 'Registrar recebimento' }}</h3>
                    <button wire:click="fecharModalRecebimento" type="button" class="text-gray-400 dark:text-gray-500 hover:text-gray-600 dark:hover:text-gray-300">
                        <x-filament::icon icon="heroicon-o-x-mark" class="h-5 w-5" />
                    </button>
                </div>
                <div class="p-4 space-y-3">
                    @if ($recebimentoEhAdiantamentoHaver)
                        <p class="text-xs text-gray-500 dark:text-gray-400">
                            O valor entra no caixa agora e fica como crédito de <strong>{{ $this->venda?->cliente?->cliente_nome }}</strong> para usar em compras futuras (forma "Em haver").
                        </p>
                    @endif
                    @if ($this->pagamentosDoLancamentoEmRecebimento->isNotEmpty())
                        <div class="border border-gray-100 dark:border-white/10 rounded-lg divide-y divide-gray-100 dark:divide-white/10">
                            <p class="px-3 py-1.5 text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wide">Pagamentos já registrados</p>
                            @foreach ($this->pagamentosDoLancamentoEmRecebimento as $pagamento)
                                <div class="px-3 py-1.5 flex items-center justify-between text-xs">
                                    <span class="text-gray-500 dark:text-gray-400">
                                        {{ $pagamento->data_pagamento?->format('d/m/Y') }}
                                        @if ($pagamento->forma_pagamento)
                                            · {{ $pagamento->forma_pagamento->getLabel() }}
                                        @endif
                                        @if ($pagamento->cartao)
                                            · {{ $pagamento->cartao->cartao_bandeira }}
                                        @endif
                                        @if ($pagamento->numero_autorizacao_cartao)
                                            · Aut. {{ $pagamento->numero_autorizacao_cartao }}
                                        @endif
                                    </span>
                                    <span class="font-semibold text-gray-700 dark:text-gray-200">R$ {{ number_format((float) $pagamento->valor, 2, ',', '.') }}</span>
                                </div>
                            @endforeach
                        </div>
                    @endif
                    <div>
                        <label class="text-xs font-medium text-gray-500 dark:text-gray-400">Valor recebido (R$)</label>
                        <input
                            type="text"
                            inputmode="decimal"
                            value="{{ number_format($valorRecebimento, 2, ',', '.') }}"
                            x-on:input="$el.value = Currency.masking($el.value, {locales:'pt-BR'})"
                            x-on:blur="$wire.set('valorRecebimento', Currency.unmaskedValue)"
                            class="w-full text-sm border border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100 rounded-lg px-3 py-2 mt-1 text-right focus:outline-none focus:ring-2 focus:ring-primary-500"
                        />
                    </div>
                    <div>
                        <label class="text-xs font-medium text-gray-500 dark:text-gray-400">Forma de recebimento</label>
                        <select wire:model.live="formaRecebimento" class="w-full text-sm border border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100 rounded-lg px-3 py-2 mt-1 focus:outline-none focus:ring-2 focus:ring-primary-500">
                            <option value="">Selecione...</option>
                            @foreach (\App\Enums\FormaPagamento::cases() as $forma)
                                @continue($recebimentoEhAdiantamentoHaver && ! $forma->entraNoCaixa())
                                <option value="{{ $forma->value }}">{{ $forma === \App\Enums\FormaPagamento::Pix ? 'Pix (maquininha)' : $forma->getLabel() }}</option>
                            @endforeach
                        </select>
                        @if (\App\Enums\FormaPagamento::tryFrom((string) $formaRecebimento)?->entraNoCaixa() === false)
                            <p class="text-xs text-amber-600 dark:text-amber-400 mt-1">Quita o título sem entrar no caixa — não conta no esperado do fechamento.</p>
                        @endif
                    </div>

                    @if (\App\Enums\FormaPagamento::tryFrom((string) $formaRecebimento)?->tipoMaquininha() && $this->maquininhas->isNotEmpty())
                        <div>
                            <label class="text-xs font-medium text-gray-500 dark:text-gray-400">Maquininha</label>
                            <select wire:model="maquininhaRecebimentoId" class="w-full text-sm border border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100 rounded-lg px-3 py-2 mt-1 focus:outline-none focus:ring-2 focus:ring-primary-500">
                                <option value="">Selecione...</option>
                                @foreach ($this->maquininhas as $id => $nome)
                                    <option value="{{ $id }}">{{ $nome }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif

                    @if (in_array($formaRecebimento, [\App\Enums\FormaPagamento::CartaoCredito->value, \App\Enums\FormaPagamento::CartaoDebito->value], true))
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label class="text-xs font-medium text-gray-500 dark:text-gray-400">Bandeira (opcional)</label>
                                <select wire:model="cartaoRecebimentoId" class="w-full text-sm border border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100 rounded-lg px-3 py-2 mt-1 focus:outline-none focus:ring-2 focus:ring-primary-500">
                                    <option value="">Selecione...</option>
                                    @foreach ($this->cartoes as $cartao)
                                        <option value="{{ $cartao->id }}">{{ $cartao->cartao_bandeira }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label class="text-xs font-medium text-gray-500 dark:text-gray-400">Nº autorização (opcional)</label>
                                <input wire:model="numeroAutorizacaoRecebimento" type="text" class="w-full text-sm border border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100 rounded-lg px-3 py-2 mt-1 focus:outline-none focus:ring-2 focus:ring-primary-500" />
                            </div>
                        </div>
                        <p class="text-xs text-gray-400 dark:text-gray-500">A bandeira define a taxa da maquininha — a nota fiscal desta venda, se emitida, já foi declarada sem depender desse recebimento.</p>
                    @endif

                    <div>
                        <label class="text-xs font-medium text-gray-500 dark:text-gray-400">Observação (opcional)</label>
                        <input wire:model="observacaoRecebimento" type="text" maxlength="255" placeholder="{{ $formaRecebimento === \App\Enums\FormaPagamento::Compensacao->value ? 'Ex.: compensado com serviço de março' : '' }}" class="w-full text-sm border border-gray-300 dark:border-white/10 dark:bg-gray-900 dark:text-gray-100 rounded-lg px-3 py-2 mt-1 focus:outline-none focus:ring-2 focus:ring-primary-500" />
                    </div>

                    <button wire:click="confirmarRecebimento" type="button" class="w-full py-2 rounded-lg text-sm font-semibold bg-primary-600 text-white hover:bg-primary-700">
                        {{ $recebimentoEhAdiantamentoHaver ? 'Confirmar adiantamento' : 'Confirmar recebimento' }}
                    </button>
                </div>
            </div>
        </div>
    @endif
    </div>
</x-filament-panels::page>

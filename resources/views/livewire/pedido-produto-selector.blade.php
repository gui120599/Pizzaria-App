<div x-data="{ drawerOpen: false }" class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-white/10 overflow-hidden">

    {{-- Erro de promoção relâmpago (saldo esgotou / limite excedido) --}}
    @if ($erroPromocao)
        <div class="flex items-start gap-2 px-4 py-3 bg-red-50 dark:bg-red-500/10 border-b border-red-200 dark:border-red-500/20 text-red-700 dark:text-red-400 text-sm">
            <i class='bx bx-error-circle text-base mt-0.5 shrink-0'></i>
            <span class="flex-1">{{ $erroPromocao }}</span>
            <button wire:click="$set('erroPromocao', null)" type="button" class="text-red-400 hover:text-red-600 dark:text-red-500 dark:hover:text-red-400 shrink-0">
                <i class='bx bx-x text-lg'></i>
            </button>
        </div>
    @endif

    {{-- Aviso de promoção (ex.: falta a Pizza Grande para ganhar o brotinho) --}}
    @if ($avisoPromocao)
        <div class="flex items-start gap-2 px-4 py-3 bg-pink-50 dark:bg-pink-500/10 border-b border-pink-300 dark:border-pink-500/30 text-pink-600 dark:text-pink-400 text-sm">
            <i class='bx bxs-gift text-base mt-0.5 shrink-0'></i>
            <span class="flex-1">{{ $avisoPromocao }}</span>
            <button wire:click="$set('avisoPromocao', null)" type="button" class="shrink-0 opacity-60 hover:opacity-100">
                <i class='bx bx-x text-lg'></i>
            </button>
        </div>
    @endif

    {{-- Erro de estoque insuficiente (modo Bloquear) --}}
    @if ($erroEstoque)
        <div class="flex items-start gap-2 px-4 py-3 bg-red-50 dark:bg-red-500/10 border-b border-red-200 dark:border-red-500/20 text-red-700 dark:text-red-400 text-sm">
            <i class='bx bx-error-circle text-base mt-0.5 shrink-0'></i>
            <span class="flex-1">{{ $erroEstoque }}</span>
            <button wire:click="$set('erroEstoque', null)" type="button" class="text-red-400 hover:text-red-600 dark:text-red-500 dark:hover:text-red-400 shrink-0">
                <i class='bx bx-x text-lg'></i>
            </button>
        </div>
    @endif

    {{-- Aviso de estoque insuficiente (modo Avisar) --}}
    @if ($avisoEstoque)
        <div class="flex items-start gap-2 px-4 py-3 bg-amber-50 dark:bg-amber-500/10 border-b border-amber-200 dark:border-amber-500/20 text-amber-700 dark:text-amber-400 text-sm">
            <i class='bx bx-error text-base mt-0.5 shrink-0'></i>
            <span class="flex-1">{{ $avisoEstoque }}</span>
            <button wire:click="$set('avisoEstoque', null)" type="button" class="text-amber-400 hover:text-amber-600 dark:text-amber-500 dark:hover:text-amber-400 shrink-0">
                <i class='bx bx-x text-lg'></i>
            </button>
        </div>
    @endif

    {{-- ── Busca + categorias ─────────────────────────────────────────────── --}}
    <div class="px-4 pt-4 pb-3 border-b border-gray-100 dark:border-white/10 space-y-3">

        {{-- Busca --}}
        <div class="relative">
            <svg class="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-400 dark:text-gray-500 pointer-events-none" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
            </svg>
            <input
                wire:model.live.debounce.300ms="busca"
                type="text"
                placeholder="Buscar produto..."
                class="w-full pl-9 pr-4 py-2 text-sm border border-gray-300 dark:border-white/10 rounded-xl bg-white dark:bg-gray-900 text-gray-700 dark:text-gray-200 placeholder-gray-400 dark:placeholder-gray-500 focus:outline-none focus:ring-2 focus:ring-primary-500 focus:border-transparent"
            />
        </div>

        {{-- Categorias: ícones circulares (estilo cardápio) --}}
        @php $promocoesAba = $abaPromocoes ? $this->promocoesVigentes : []; @endphp
        <div class="flex gap-3 overflow-x-auto pb-1">

            {{-- Promoções vigentes (Atender Pedido) --}}
            @if (count($promocoesAba) > 0)
                <button wire:click="abrirPromocoes" type="button"
                        class="flex flex-col items-center gap-1 shrink-0 w-[4.5rem] focus:outline-none">
                    <div class="relative w-14 h-14 rounded-xl border-2 transition-colors duration-150 bg-orange-50 dark:bg-orange-500/10 flex items-center justify-center
                        {{ $verPromocoes ? 'border-orange-500' : 'border-orange-200 dark:border-orange-500/30 hover:border-orange-400' }}">
                        <i class='bx bxs-purchase-tag text-3xl text-orange-500'></i>
                        <span class="absolute -top-1.5 -right-1.5 min-w-5 h-5 px-1 rounded-full bg-orange-500 text-white text-[11px] font-bold flex items-center justify-center">{{ count($promocoesAba) }}</span>
                    </div>
                    <span class="text-xs text-orange-600 dark:text-orange-400 font-semibold uppercase text-center">Promoções</span>
                </button>
            @endif

            {{-- Todos --}}
            <button wire:click="$set('categoriaId', null)" type="button"
                    class="flex flex-col items-center gap-1 shrink-0 w-[4.5rem] focus:outline-none">
                <div class="w-14 h-14 rounded-xl overflow-hidden border-2 transition-colors duration-150 bg-gray-100 dark:bg-gray-900 flex items-center justify-center
                    {{ $categoriaId === null && ! $verPromocoes ? 'border-orange-500' : 'border-gray-300 dark:border-white/10 hover:border-gray-400 dark:hover:border-white/20' }}">
                    <svg class="w-7 h-7 text-gray-500 dark:text-gray-400" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6A2.25 2.25 0 0 1 6 3.75h2.25A2.25 2.25 0 0 1 10.5 6v2.25a2.25 2.25 0 0 1-2.25 2.25H6a2.25 2.25 0 0 1-2.25-2.25V6ZM3.75 15.75A2.25 2.25 0 0 1 6 13.5h2.25a2.25 2.25 0 0 1 2.25 2.25V18a2.25 2.25 0 0 1-2.25 2.25H6A2.25 2.25 0 0 1 3.75 18v-2.25ZM13.5 6a2.25 2.25 0 0 1 2.25-2.25H18A2.25 2.25 0 0 1 20.25 6v2.25A2.25 2.25 0 0 1 18 10.5h-2.25a2.25 2.25 0 0 1-2.25-2.25V6ZM13.5 15.75a2.25 2.25 0 0 1 2.25-2.25H18a2.25 2.25 0 0 1 2.25 2.25V18A2.25 2.25 0 0 1 18 20.25h-2.25A2.25 2.25 0 0 1 13.5 18v-2.25Z" />
                    </svg>
                </div>
                <span class="text-xs text-gray-500 dark:text-gray-400 font-semibold uppercase text-center">TODOS</span>
            </button>

            @foreach ($this->categorias as $categoria)
                @php
                    $imgCat = $categoria->produtos->first(fn($p) => $p->produto_foto)?->getMiniaturaUrl(56)
                        ?? asset('img/logo Pizzaria Branco Colorido.png');
                @endphp
                <button wire:click="$set('categoriaId', {{ $categoria->id }})" type="button"
                        class="flex flex-col items-center gap-1 shrink-0 w-[4.5rem] focus:outline-none">
                    <div class="w-14 h-14 rounded-xl overflow-hidden border-2 transition-colors duration-150 shadow-sm
                        {{ $categoriaId === $categoria->id ? 'border-orange-500' : 'border-gray-300 dark:border-white/10 hover:border-gray-400 dark:hover:border-white/20' }}">
                        <img src="{{ $imgCat }}" alt="{{ $categoria->categoria_nome }}" width="56" height="56" loading="lazy" decoding="async" class="w-full h-full object-cover">
                    </div>
                    <span class="text-xs text-gray-500 dark:text-gray-400 font-semibold uppercase leading-tight text-center line-clamp-2 w-full">{{ $categoria->categoria_nome }}</span>
                </button>
            @endforeach
        </div>
    </div>

    {{-- ── Aba Promoções: cartões das promoções vigentes ──────────────────────
         Só consulta e atalho: tocar no produto segue o fluxo normal
         (selecionarProduto), que mostra o preço, o brinde e o combo. --}}
    @if ($verPromocoes)
        <div class="overflow-y-auto p-3 space-y-3" style="max-height: clamp(18rem, 60vh, 48rem)">
            @forelse ($promocoesAba as $promo)
                @php
                    $selo = match ($promo['tipo']) {
                        'desconto' => ['Desconto', 'bxs-discount', 'bg-green-600'],
                        'relampago' => ['Relâmpago', 'bxs-bolt', 'bg-red-600'],
                        'adicional' => ['Leve +', 'bxs-gift', 'bg-pink-600'],
                        default => ['Combo', 'bxs-layer', 'bg-emerald-600'],
                    };
                @endphp
                <div wire:key="promo-{{ $promo['chave'] }}" class="rounded-xl border border-gray-200 dark:border-white/10 bg-white dark:bg-gray-800 overflow-hidden">
                    <div class="px-3 pt-3 pb-2 space-y-1">
                        <div class="flex items-start gap-2">
                            <span class="inline-flex items-center gap-0.5 text-[11px] font-bold text-white {{ $selo[2] }} rounded px-1.5 py-0.5 shrink-0 uppercase">
                                <i class='bx {{ $selo[1] }} text-xs'></i> {{ $selo[0] }}
                            </span>
                            <p class="flex-1 text-sm font-bold text-gray-800 dark:text-gray-100 leading-tight">{{ $promo['nome'] }}</p>
                            @if ($promo['vigencia'] !== '')
                                <span class="text-[11px] text-gray-500 dark:text-gray-400 shrink-0 flex items-center gap-0.5"><i class='bx bx-time-five'></i>{{ $promo['vigencia'] }}</span>
                            @endif
                        </div>
                        @if ($promo['destaque'])
                            <p class="text-sm font-semibold text-emerald-700 dark:text-emerald-400">{{ $promo['destaque'] }}</p>
                        @endif
                        @if (filled($promo['descricao']))
                            <p class="text-xs text-gray-500 dark:text-gray-400">{{ $promo['descricao'] }}</p>
                        @endif
                        @if ($promo['brindes'] !== [])
                            <p class="text-xs text-pink-700 dark:text-pink-400">
                                <i class='bx bxs-gift'></i> Ganha:
                                {{ collect($promo['brindes'])->map(fn ($b) => $b['nome'].' '.($b['valor'] > 0 ? '+R$ '.number_format($b['valor'], 2, ',', '.') : '(grátis)'))->implode(' · ') }}
                            </p>
                        @endif
                        @if ($promo['restricoes'] !== [])
                            <div class="flex flex-wrap gap-1 pt-0.5">
                                @foreach ($promo['restricoes'] as $restricao)
                                    <span class="text-[11px] font-medium text-amber-800 dark:text-amber-300 bg-amber-50 dark:bg-amber-500/10 border border-amber-200 dark:border-amber-500/20 rounded-full px-2 py-0.5">{{ $restricao }}</span>
                                @endforeach
                            </div>
                        @endif
                    </div>
                    <div @class(['grid grid-cols-1 sm:grid-cols-2 border-t border-gray-100 dark:border-white/10 divide-y sm:divide-y-0 divide-gray-100 dark:divide-white/10', 'hidden' => $promo['produtos'] === []])>
                        @foreach ($promo['produtos'] as $produtoPromo)
                            <button type="button" wire:key="promo-{{ $promo['chave'] }}-{{ $produtoPromo['id'] }}"
                                    wire:click="selecionarProduto({{ $produtoPromo['id'] }})"
                                    class="flex items-center gap-2 px-3 py-2 text-left hover:bg-orange-50 dark:hover:bg-white/5 transition-colors">
                                @if ($produtoPromo['foto'])
                                    <img src="{{ $produtoPromo['foto'] }}" alt="" width="36" height="36" loading="lazy" class="w-9 h-9 rounded-lg object-cover shrink-0">
                                @else
                                    <div class="w-9 h-9 rounded-lg bg-gray-100 dark:bg-gray-900 shrink-0"></div>
                                @endif
                                <span class="flex-1 min-w-0 leading-tight">
                                    <span class="block text-sm text-gray-800 dark:text-gray-200 line-clamp-2">{{ $produtoPromo['nome'] }}</span>
                                    @if (filled($produtoPromo['categoria'] ?? null))
                                        <span class="block text-[11px] font-semibold uppercase text-gray-500 dark:text-gray-400 truncate">{{ $produtoPromo['categoria'] }}</span>
                                    @endif
                                </span>
                                <span class="text-right shrink-0">
                                    @if ($produtoPromo['preco'] < $produtoPromo['preco_original'])
                                        <span class="block text-[11px] text-gray-400 line-through">R$ {{ number_format($produtoPromo['preco_original'], 2, ',', '.') }}</span>
                                        <span class="block text-sm font-bold text-green-600 dark:text-green-400">R$ {{ number_format($produtoPromo['preco'], 2, ',', '.') }}</span>
                                    @else
                                        <span class="block text-sm font-bold text-gray-700 dark:text-gray-300">R$ {{ number_format($produtoPromo['preco'], 2, ',', '.') }}</span>
                                    @endif
                                </span>
                                <i class='bx bx-plus-circle text-xl text-primary-600 shrink-0'></i>
                            </button>
                        @endforeach
                    </div>
                </div>
            @empty
                <div class="flex flex-col items-center justify-center py-12 text-gray-400 dark:text-gray-500">
                    <i class='bx bx-purchase-tag text-4xl mb-2'></i>
                    <p class="text-sm">Nenhuma promoção vigente agora</p>
                </div>
            @endforelse
        </div>
    @else
    {{-- ── Grid de produtos ────────────────────────────────────────────────── --}}
    {{-- layoutDesktop (Painel do Garçom, tema próprio): altura e grade por
         classe para o lg poder sobrescrever; as demais telas mantêm o estilo
         inline de sempre (o CSS delas não gera estas classes). --}}
    <div @class([
            'divide-y divide-gray-100 dark:divide-white/10 overflow-y-auto',
            'max-h-[clamp(18rem,60vh,48rem)] lg:grid lg:grid-cols-2 lg:content-start lg:gap-3 lg:divide-y-0 lg:p-3 lg:max-h-[calc(100vh-17rem)] 2xl:grid-cols-3' => $layoutDesktop,
        ])
        @unless ($layoutDesktop) style="max-height: clamp(18rem, 60vh, 48rem)" @endunless>
        @forelse ($this->produtos as $produto)
            @php
                // Mesma resolução de preço do cardápio — inclui promoção relâmpago
                // vigente com saldo (ver Produto::precoResolvido()). O balcão vende
                // pelo mesmo preço exibido: confirmarItem()/confirmarSabores() debitam
                // o contador da promoção ao gravar o item. Sem pedido gravado (prévia
                // do Atender Pedido), o save consome e revalida.
                $preco        = $produto->precoResolvido();
                $precoVenda   = $preco->valorUnitario;
                $precoExibido = $preco->precoFinal();
                $temDesconto  = $preco->descontoUnitario > 0;
                $temPromo     = $temDesconto;
                $temRelampago = $preco->temPromocaoRelampago();
            @endphp
            <div wire:key="produto-{{ $produto->id }}"
                 @class([
                     'relative p-2 flex items-start gap-2 bg-white dark:bg-gray-800 hover:bg-gray-50 dark:hover:bg-white/5 transition-colors',
                     'lg:rounded-xl lg:ring-1 lg:ring-gray-200 lg:dark:ring-white/10 lg:p-3' => $layoutDesktop,
                 ])>

                {{-- Imagem --}}
                <div class="relative shrink-0">
                    <img src="{{ $produto->getMiniaturaUrl(80) }}"
                         alt="{{ $produto->produto_descricao }}"
                         width="80" height="64" loading="lazy" decoding="async"
                         class="w-20 h-16 object-cover rounded-lg bg-gray-100 dark:bg-gray-900"
                         onerror="this.src=''">
                    @if ($temRelampago)
                        <span class="absolute top-1 left-1 bg-red-600 text-white text-xs font-bold px-1 py-0.5 rounded flex items-center gap-0.5">
                            <i class='bx bxs-bolt text-xs'></i> RELÂMPAGO
                        </span>
                    @elseif ($temPromo)
                        <span class="absolute top-1 left-1 bg-orange-500 text-white text-xs font-bold px-1 py-0.5 rounded flex items-center gap-0.5">
                            <i class='bx bxs-purchase-tag text-xs'></i> PROMO
                        </span>
                    @endif
                </div>

                {{-- Info --}}
                <div class="flex-1 min-w-0 flex flex-col justify-between pr-12 min-h-[4rem]">
                    <div>
                        @if ($produto->categoria)
                            <span class="inline-block text-xs font-semibold uppercase tracking-wide text-orange-600 dark:text-orange-400 bg-orange-50 dark:bg-orange-500/10 rounded px-1 mb-0.5">{{ $produto->categoria->categoria_nome }}</span>
                        @endif
                        <p class="text-gray-800 dark:text-gray-200 text-sm font-semibold leading-snug line-clamp-2">{{ $produto->produto_descricao }}</p>
                    </div>
                    <div>
                        @if ($temDesconto)
                            <span class="text-gray-400 dark:text-gray-500 text-xs line-through block leading-tight">R$ {{ number_format($precoVenda, 2, ',', '.') }}</span>
                            <span class="text-green-600 dark:text-green-400 text-base font-bold">R$ {{ number_format($precoExibido, 2, ',', '.') }}</span>
                        @else
                            <span class="text-gray-800 dark:text-gray-200 text-base font-bold">R$ {{ number_format($precoExibido, 2, ',', '.') }}</span>
                        @endif
                        @if ($produto->produto_codimentacao)
                            <span class="block text-xs text-gray-400 dark:text-gray-500 leading-tight mt-0.5">{{ $produto->produto_codimentacao }}</span>
                        @endif
                        @if ($produto->produto_controla_estoque)
                            @php $saldo = (float) $produto->produto_saldo_estoque; @endphp
                            <span class="inline-flex items-center gap-0.5 text-xs font-semibold mt-0.5 {{ $saldo > 0 ? 'text-gray-400 dark:text-gray-500' : 'text-red-500 dark:text-red-400' }}">
                                <i class='bx bxs-package'></i>
                                {{ $saldo == floor($saldo) ? (int) $saldo : number_format($saldo, 2, ',', '.') }} {{ $produto->produto_unidade_estoque }} em estoque
                            </span>
                        @endif
                    </div>
                </div>

                {{-- Botão + --}}
                <button
                    wire:click="selecionarProduto({{ $produto->id }})"
                    wire:loading.attr="disabled"
                    wire:target="selecionarProduto({{ $produto->id }})"
                    type="button"
                    class="absolute bottom-1.5 right-1.5 w-11 h-11 rounded-full bg-primary-600 hover:bg-primary-500 active:scale-90 text-white text-2xl font-bold flex items-center justify-center shadow transition-all z-10"
                >+</button>
            </div>
        @empty
            <div class="flex flex-col items-center justify-center py-12 text-gray-400 dark:text-gray-500">
                <svg class="w-10 h-10 mb-2" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-5.197-5.197m0 0A7.5 7.5 0 105.196 5.196a7.5 7.5 0 0010.607 10.607z" /></svg>
                <p class="text-sm">Nenhum produto encontrado</p>
            </div>
        @endforelse
    </div>
    @endif


    @unless ($carrinhoTopo)
        {{-- ── FAB: Salvar + Ver itens ─────────────────────────────────────── --}}
        @php $totalFab = collect($itens)->sum('valor'); @endphp
        <div @class(['fixed bottom-5 inset-x-0 px-4 z-40 flex justify-center pointer-events-none', 'lg:hidden' => $layoutDesktop])>
            <div class="flex flex-col sm:flex-row items-center gap-2 pointer-events-none">

                {{-- Botão salvar (sempre visível) --}}
                <button @click="document.getElementById('pedido-form').requestSubmit()" type="button"
                        class="pointer-events-auto py-3 px-5 bg-gray-800 hover:bg-gray-700 active:bg-gray-900 dark:bg-gray-700 dark:hover:bg-gray-600 dark:active:bg-gray-800 rounded-2xl text-white font-bold flex items-center gap-2 shadow-xl transition-colors whitespace-nowrap">
                    <i class='bx bx-save text-lg'></i>
                    <span class="text-sm uppercase tracking-widest">{{ $saveButtonLabel }}</span>
                </button>

                {{-- Botão itens (somente quando há itens) --}}
                @if (count($itens) > 0)
                    <button @click="drawerOpen = true" type="button"
                            class="pointer-events-auto py-3 px-4 bg-primary-600 hover:bg-primary-500 active:bg-primary-700 rounded-2xl text-white font-bold flex items-center gap-3 shadow-xl transition-colors">
                        <span class="bg-primary-800 rounded-full w-7 h-7 flex items-center justify-center text-sm font-bold">{{ count($itens) }}</span>
                        <span class="text-sm uppercase tracking-widest flex items-center gap-1.5">
                            <i class='bx bx-cart'></i> Itens
                        </span>
                        <span class="font-bold text-sm">R$ {{ number_format($totalFab, 2, ',', '.') }}</span>
                    </button>
                @endif

            </div>
        </div>


        {{-- ── Drawer: lista de itens (bottom sheet) ──────────────────────── --}}
        <div x-show="drawerOpen"
             @class(['fixed inset-0 z-50 flex flex-col justify-end', 'lg:hidden' => $layoutDesktop])
             style="display:none">

            {{-- Backdrop --}}
            <div @click="drawerOpen = false"
                 x-transition:enter="transition ease-out duration-300" x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100"
                 x-transition:leave="transition ease-in duration-200" x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0"
                 class="absolute inset-0 bg-black/50 backdrop-blur-sm"></div>

            {{-- Sheet --}}
            <div x-transition:enter="transition ease-out duration-300" x-transition:enter-start="translate-y-full" x-transition:enter-end="translate-y-0"
                 x-transition:leave="transition ease-in duration-200" x-transition:leave-start="translate-y-0" x-transition:leave-end="translate-y-full"
                 class="relative bg-white dark:bg-gray-800 rounded-t-3xl max-h-[85vh] flex flex-col z-10 w-full md:max-w-2xl md:mx-auto shadow-2xl">

                {{-- Handle --}}
                <div class="flex justify-center pt-3 pb-1 shrink-0">
                    <div class="w-10 h-1 bg-gray-300 dark:bg-gray-600 rounded-full"></div>
                </div>

                {{-- Header --}}
                <div class="flex items-center justify-between px-4 pb-3 border-b border-gray-100 dark:border-white/10 shrink-0">
                    <h3 class="font-bold text-gray-800 dark:text-gray-200 text-lg flex items-center gap-2">
                        <i class='bx bx-cart text-primary-600'></i> Itens do Pedido
                        <span class="text-sm font-normal text-gray-400 dark:text-gray-500">({{ count($itens) }})</span>
                    </h3>
                    <button @click="drawerOpen = false" type="button" class="text-gray-400 hover:text-gray-600 dark:text-gray-500 dark:hover:text-gray-300 transition-colors">
                        <i class='bx bx-x text-2xl'></i>
                    </button>
                </div>

                {{-- Body: lista --}}
                <div class="overflow-y-auto flex-1 divide-y divide-gray-100 dark:divide-white/10">
                    @foreach ($itens as $item)
                        @include('livewire.partials.pedido-item-linha', ['item' => $item])
                    @endforeach
                </div>

                {{-- Footer: totais --}}
                @php
                    $totalDesconto = collect($itens)->sum('desconto');
                    $totalLiquido  = collect($itens)->sum('valor');
                    $totalValor    = $totalLiquido + $totalDesconto;
                @endphp
                <div class="px-4 py-4 border-t border-gray-100 dark:border-white/10 bg-gray-50 dark:bg-gray-900/50 shrink-0">
                    <div class="flex items-center justify-between">
                        @if ($totalDesconto > 0)
                            <span class="text-xs text-green-600 dark:text-green-400 font-medium">Desconto: −R$ {{ number_format($totalDesconto, 2, ',', '.') }}</span>
                        @else
                            <span class="text-sm text-gray-500 dark:text-gray-400">{{ count($itens) }} {{ count($itens) === 1 ? 'item' : 'itens' }}</span>
                        @endif
                        <span class="text-xl font-bold text-gray-800 dark:text-gray-200">R$ {{ number_format($totalLiquido, 2, ',', '.') }}</span>
                    </div>
                </div>
            </div>
        </div>
    @endunless


    {{-- ══ MODAL: adicionar produto ══════════════════════════════════════════ --}}
    @if ($modalAberta && $produtoSelecionado)
        <div class="fixed inset-0 z-[60] flex items-center justify-center p-4" wire:keydown.escape="fecharModal">
            <div class="absolute inset-0 bg-black/50 backdrop-blur-sm" wire:click="fecharModal"></div>

            <div class="relative bg-white dark:bg-gray-800 rounded-2xl shadow-2xl w-full max-w-md z-10 max-h-[90vh] overflow-y-auto">

                {{-- Toast temporário: erro/aviso de estoque (fica por cima do modal, senão o
                     garçom não vê sem fechar o próprio modal que está tentando confirmar) --}}
                @if ($erroEstoque || $avisoEstoque)
                    <div wire:key="toast-estoque-modal-{{ md5(($erroEstoque ?? '').($avisoEstoque ?? '')) }}"
                         x-data
                         x-init="setTimeout(() => $wire.fecharToastEstoque(), 5000)"
                         class="absolute top-3 inset-x-3 z-20 flex items-start gap-2 px-3 py-2.5 rounded-xl border shadow-lg text-sm {{ $erroEstoque ? 'bg-red-50 dark:bg-red-500/10 border-red-200 dark:border-red-500/20 text-red-700 dark:text-red-400' : 'bg-amber-50 dark:bg-amber-500/10 border-amber-200 dark:border-amber-500/20 text-amber-700 dark:text-amber-400' }}">
                        <i class='bx {{ $erroEstoque ? "bx-error-circle" : "bx-error" }} text-base mt-0.5 shrink-0'></i>
                        <span class="flex-1">{{ $erroEstoque ?? $avisoEstoque }}</span>
                        <button type="button" wire:click="fecharToastEstoque" class="shrink-0 opacity-60 hover:opacity-100">
                            <i class='bx bx-x text-lg'></i>
                        </button>
                    </div>
                @endif

                {{-- Header --}}
                <div class="flex items-start justify-between gap-3 px-5 pt-5 pb-4 border-b border-gray-100 dark:border-white/10">
                    <div>
                        <h3 class="text-base font-bold text-gray-800 dark:text-gray-200 leading-snug flex items-center gap-1.5">
                            {{ $produtoSelecionado['nome'] }}
                            @if (!empty($produtoSelecionado['promocao_id']))
                                <span class="inline-flex items-center gap-0.5 text-xs font-bold text-white bg-red-600 rounded px-1 py-0.5 shrink-0">
                                    <i class='bx bxs-bolt text-xs'></i> RELÂMPAGO
                                </span>
                            @endif
                        </h3>
                        <div class="flex items-baseline gap-2 mt-1">
                            @if ($produtoSelecionado['desconto_unit'] > 0)
                                <span class="text-xs text-gray-400 dark:text-gray-500 line-through">R$ {{ number_format($produtoSelecionado['preco_venda'], 2, ',', '.') }}</span>
                                <span class="text-sm font-bold text-green-600 dark:text-green-400">R$ {{ number_format($produtoSelecionado['preco_venda'] - $produtoSelecionado['desconto_unit'], 2, ',', '.') }}</span>
                            @else
                                <span class="text-sm font-bold text-gray-700 dark:text-gray-300">R$ {{ number_format($produtoSelecionado['preco_base'], 2, ',', '.') }}</span>
                            @endif
                        </div>
                        @if (!empty($produtoSelecionado['controla_estoque']))
                            @php $saldoModal = (float) $produtoSelecionado['saldo_estoque']; @endphp
                            <p class="inline-flex items-center gap-1 text-xs font-semibold mt-1 {{ $saldoModal > 0 ? 'text-gray-500 dark:text-gray-400' : 'text-red-500 dark:text-red-400' }}">
                                <i class='bx bxs-package'></i>
                                Estoque: {{ $saldoModal == floor($saldoModal) ? (int) $saldoModal : number_format($saldoModal, 2, ',', '.') }} {{ $produtoSelecionado['unidade_estoque'] }}
                            </p>
                        @endif
                    </div>
                    <button wire:click="fecharModal" type="button" class="text-gray-400 hover:text-gray-600 dark:text-gray-500 dark:hover:text-gray-300 shrink-0 mt-0.5 transition-colors">
                        <svg class="w-5 h-5" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor"><path d="M6.28 5.22a.75.75 0 00-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 101.06 1.06L10 11.06l3.72 3.72a.75.75 0 101.06-1.06L11.06 10l3.72-3.72a.75.75 0 00-1.06-1.06L10 8.94 6.28 5.22z" /></svg>
                    </button>
                </div>

                <div class="px-5 py-4 space-y-5">

                    {{-- Quantidade --}}
                    <div>
                        <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">Quantidade</label>
                        <div class="flex items-center gap-3">
                            <button wire:click="decrementarQuantidadeModal" type="button"
                                class="w-11 h-11 rounded-full bg-gray-100 hover:bg-red-50 dark:bg-white/5 dark:hover:bg-red-500/10 text-gray-700 dark:text-gray-300 font-bold text-xl flex items-center justify-center transition-colors">−</button>
                            <span class="min-w-[3.5rem] text-center text-2xl font-bold text-gray-800 dark:text-gray-200 tabular-nums">
                                {{ $quantidade == floor($quantidade) ? (int)$quantidade : number_format($quantidade, 2, ',', '') }}
                            </span>
                            <button wire:click="incrementarQuantidadeModal" type="button"
                                class="w-11 h-11 rounded-full bg-gray-100 hover:bg-green-50 dark:bg-white/5 dark:hover:bg-green-500/10 text-gray-700 dark:text-gray-300 font-bold text-xl flex items-center justify-center transition-colors">+</button>
                            <div class="flex gap-1.5 ml-1">
                                <button wire:click="setQuantidadeModal(0.3333)" type="button" class="px-2.5 py-1 bg-gray-100 hover:bg-primary-50 dark:bg-white/5 dark:hover:bg-primary-500/10 rounded-lg text-xs font-semibold text-gray-600 dark:text-gray-300 transition-colors">⅓</button>
                                <button wire:click="setQuantidadeModal(0.5)"  type="button" class="px-2.5 py-1 bg-gray-100 hover:bg-primary-50 dark:bg-white/5 dark:hover:bg-primary-500/10 rounded-lg text-xs font-semibold text-gray-600 dark:text-gray-300 transition-colors">½</button>
                            </div>
                        </div>
                    </div>

                    {{-- Cliente (apenas sessão de mesa) --}}
                    @if (count($sessaoMesaClientes) > 0)
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">
                                <i class='bx bx-user text-primary-600'></i> Para qual cliente?
                            </label>
                            <div class="flex flex-wrap gap-2">
                                <button wire:click="$set('clienteSelecionadoId', null)" type="button"
                                        class="px-3 py-1.5 text-xs font-semibold rounded-full border-2 transition-colors
                                            {{ $clienteSelecionadoId === null ? 'bg-gray-800 text-white border-gray-800' : 'bg-white dark:bg-gray-900 text-gray-600 dark:text-gray-300 border-gray-300 dark:border-white/10 hover:border-gray-500 dark:hover:border-white/20' }}">
                                    Sem cliente
                                </button>
                                @foreach ($sessaoMesaClientes as $mc)
                                    <button wire:click="$set('clienteSelecionadoId', {{ $mc['id'] }})" type="button"
                                            class="px-3 py-1.5 text-xs font-semibold rounded-full border-2 transition-colors
                                                {{ $clienteSelecionadoId == $mc['id'] ? 'bg-primary-600 text-white border-primary-600' : 'bg-white dark:bg-gray-900 text-gray-600 dark:text-gray-300 border-gray-300 dark:border-white/10 hover:border-primary-400 dark:hover:border-primary-500/50' }}">
                                        {{ $mc['nome'] }}
                                    </button>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    @include('livewire.partials.perguntas-item')

                    {{-- Adicionais --}}
                    @if (count($adicionaisDisponiveis) > 0)
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">Quer adicionar algo?</label>
                            <div class="space-y-1.5 max-h-40 overflow-y-auto">
                                @foreach ($adicionaisDisponiveis as $adicional)
                                    @php $sel = in_array($adicional['id'], $adicionaisSelecionados); @endphp
                                    <label class="flex items-center justify-between p-2.5 rounded-xl border cursor-pointer transition-colors
                                        {{ $sel ? 'border-primary-400 dark:border-primary-500/50 bg-primary-50 dark:bg-primary-500/10' : 'border-gray-200 dark:border-white/10 bg-white dark:bg-gray-900 hover:border-primary-300 dark:hover:border-primary-500/30' }}">
                                        <div class="flex items-center gap-2.5">
                                            <input type="checkbox"
                                                wire:click="toggleAdicional({{ $adicional['id'] }})"
                                                @checked($sel)
                                                class="w-4 h-4 rounded border-gray-300 dark:border-white/20 dark:bg-gray-900 text-primary-600 focus:ring-primary-500" />
                                            <span class="text-sm text-gray-700 dark:text-gray-300">{{ $adicional['nome'] }}</span>
                                        </div>
                                        <span class="text-sm font-semibold text-green-600 dark:text-green-400">+ R$ {{ number_format($adicional['valor'], 2, ',', '.') }}</span>
                                    </label>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    {{-- Oferta de promoção adicional ("leve outro produto por +R$X") --}}
                    @if (count($ofertasDisponiveis) > 0)
                        <div class="space-y-1.5">
                            <p class="text-xs font-semibold text-pink-600 dark:text-pink-400 flex items-center gap-1">
                                <i class='bx bxs-gift'></i> Oferta especial — escolha 1 (opcional)
                            </p>
                            <div class="max-h-64 overflow-y-auto pr-1 space-y-1.5">
                            @foreach ($ofertasDisponiveis as $opcao)
                                <button type="button" wire:click="selecionarOferta({{ $opcao['oferta_id'] }})"
                                    class="w-full flex items-center justify-between gap-3 p-3 rounded-xl border-2 text-left transition-colors
                                    {{ $ofertaEscolhidaId === $opcao['oferta_id'] ? 'border-pink-400 dark:border-pink-500/50 bg-pink-50 dark:bg-pink-500/10' : 'border-dashed border-pink-300 dark:border-pink-500/30 bg-white dark:bg-gray-900' }}">
                                    <p class="text-sm font-semibold text-gray-800 dark:text-gray-200 truncate min-w-0">
                                        Leve também {{ $opcao['categoria_nome'] ? $opcao['categoria_nome'].': ' : '' }}{{ $opcao['nome'] }}
                                    </p>
                                    <span class="text-sm font-bold text-pink-600 dark:text-pink-400 shrink-0">{{ $opcao['valor_adicional'] > 0 ? '+ R$ '.number_format($opcao['valor_adicional'], 2, ',', '.') : 'Grátis' }}</span>
                                </button>
                            @endforeach
                            </div>
                        </div>
                    @endif

                    {{-- Observação --}}
                    <div>
                        <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Observação</label>
                        <textarea wire:model="observacao" rows="2"
                            placeholder="Ex: sem cebola, bem passado..."
                            class="w-full border border-gray-300 dark:border-white/10 rounded-xl p-2.5 text-sm text-gray-700 dark:text-gray-200 bg-white dark:bg-gray-900 placeholder-gray-400 dark:placeholder-gray-500 focus:outline-none focus:ring-2 focus:ring-primary-500 focus:border-transparent resize-none"
                        ></textarea>
                    </div>

                    {{-- Preview total --}}
                    @php
                        // Adicionais e respostas são cobrados por unidade (ItensPedido::quantidadeDosAdicionais()).
                        $adicionaisTotal = (collect($adicionaisDisponiveis)->filter(fn($a) => in_array($a['id'], $adicionaisSelecionados))->sum('valor')
                            + $this->valorUnitarioRespostas()) * \App\Models\ItensPedido::quantidadeDosAdicionais((float) $quantidade);
                        $precoEfetivo    = $produtoSelecionado['preco_base'] - $produtoSelecionado['desconto_unit'];
                        $ofertaEscolhida = collect($ofertasDisponiveis)->firstWhere('oferta_id', $ofertaEscolhidaId);
                        $ofertaTotal     = $ofertaEscolhida['valor_adicional'] ?? 0;
                        $totalPreview    = round(($precoEfetivo * $quantidade) + $adicionaisTotal + $ofertaTotal, 2);
                    @endphp
                    <div class="flex items-center justify-between bg-gray-50 dark:bg-gray-900/50 rounded-xl px-4 py-3">
                        <span class="text-sm text-gray-500 dark:text-gray-400">Total do item</span>
                        <span class="text-xl font-bold text-gray-800 dark:text-gray-200">R$ {{ number_format($totalPreview, 2, ',', '.') }}</span>
                    </div>

                    {{-- Botões --}}
                    <div class="flex gap-3">
                        <button wire:click="fecharModal" type="button"
                            class="flex-1 py-2.5 border border-gray-300 dark:border-white/10 rounded-xl text-sm font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-white/5 transition-colors">
                            Cancelar
                        </button>
                        <button wire:click="confirmarItem" type="button"
                            class="flex-1 py-2.5 bg-primary-600 hover:bg-primary-700 text-white rounded-xl text-sm font-bold transition-colors shadow-sm">
                            Adicionar ao Pedido
                        </button>
                    </div>
                </div>
            </div>
        </div>
    @endif


    {{-- ══ MODAL: promoção com categoria exigida (sugestão de gatilho / oferta pendente) ══ --}}
    @if ($promoModal)
        <div class="fixed inset-0 z-[60] flex items-center justify-center p-4" wire:keydown.escape="fecharPromoModal">
            <div class="absolute inset-0 bg-black/50 backdrop-blur-sm" wire:click="fecharPromoModal"></div>

            <div class="relative bg-white dark:bg-gray-800 rounded-2xl shadow-2xl w-full max-w-md z-10 max-h-[90vh] overflow-y-auto p-5 space-y-3">
                <p class="text-xs font-semibold text-pink-600 dark:text-pink-400 flex items-center gap-1">
                    <i class='bx bxs-gift'></i> {{ $promoModal['tipo'] === 'oferta' ? 'Oferta especial' : 'Promoção' }}
                </p>
                <h3 class="text-lg font-bold text-gray-900 dark:text-white">
                    {{ $promoModal['tipo'] === 'oferta' ? 'Ganhou com '.$promoModal['gatilho_nome'].'!' : $promoModal['promocao'] }}
                </h3>
                @if ($promoModal['descricao'])
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ $promoModal['descricao'] }}</p>
                @endif

                <div class="max-h-64 overflow-y-auto pr-1 space-y-1.5">
                    @if ($promoModal['tipo'] === 'sugestao')
                        <p class="text-xs font-semibold text-gray-700 dark:text-gray-300">Escolha para ganhar:</p>
                        @foreach ($promoModal['gatilhos'] as $gatilho)
                            <button type="button" wire:click="escolherGatilhoSugerido({{ $gatilho['id'] }})"
                                class="w-full flex items-center justify-between gap-3 p-3 rounded-xl border-2 border-dashed border-pink-300 dark:border-pink-500/30 bg-white dark:bg-gray-900 text-left transition-colors">
                                <p class="text-sm font-semibold text-gray-800 dark:text-gray-200 truncate min-w-0">{{ $gatilho['nome'] }}</p>
                                <span class="text-sm font-bold text-pink-600 dark:text-pink-400 shrink-0">R$ {{ number_format($gatilho['preco'], 2, ',', '.') }}</span>
                            </button>
                        @endforeach
                    @else
                        <p class="text-xs font-semibold text-gray-700 dark:text-gray-300">Escolha 1:</p>
                        @foreach ($promoModal['ofertas'] as $opcao)
                            <button type="button" wire:click="aceitarOfertaPendente({{ $opcao['oferta_id'] }})"
                                class="w-full flex items-center justify-between gap-3 p-3 rounded-xl border-2 border-dashed border-pink-300 dark:border-pink-500/30 bg-white dark:bg-gray-900 text-left transition-colors">
                                <p class="text-sm font-semibold text-gray-800 dark:text-gray-200 truncate min-w-0">
                                    {{ $opcao['categoria_nome'] ? $opcao['categoria_nome'].': ' : '' }}{{ $opcao['nome'] }}
                                </p>
                                <span class="text-sm font-bold text-pink-600 dark:text-pink-400 shrink-0">{{ $opcao['valor_adicional'] > 0 ? '+ R$ '.number_format($opcao['valor_adicional'], 2, ',', '.') : 'Grátis' }}</span>
                            </button>
                        @endforeach
                    @endif
                </div>

                <button type="button" wire:click="fecharPromoModal"
                    class="w-full py-2.5 border border-gray-300 dark:border-white/10 text-gray-700 dark:text-gray-300 rounded-xl text-sm font-medium hover:bg-gray-50 dark:hover:bg-white/5 transition-colors">
                    Não, obrigado
                </button>
            </div>
        </div>
    @endif


    {{-- ══ MODAL: Promoção Combo (combo fechado / convite para completar) ═════ --}}
    {{-- Espera o modal da Promoção Adicional fechar para não empilhar dois. --}}
    @if ($comboModal && ! $promoModal)
        <div class="fixed inset-0 z-[60] flex items-center justify-center p-4" wire:keydown.escape="recusarCombo">
            <div class="absolute inset-0 bg-black/50 backdrop-blur-sm" wire:click="recusarCombo"></div>

            @if ($comboModal['tipo'] === 'conquista')
                <style>
                    @keyframes combo-confete { 0% { transform: translate3d(0, -10vh, 0) rotate(0deg); opacity: 1; } 100% { transform: translate3d(var(--deriva), 100vh, 0) rotate(540deg); opacity: .9; } }
                    .combo-confete { position: absolute; top: 0; width: 8px; height: 14px; border-radius: 2px; animation: combo-confete var(--duracao) cubic-bezier(.25,.6,.45,1) var(--atraso) both; }
                    @media (prefers-reduced-motion: reduce) { .combo-confete { display: none; } }
                </style>
                <div class="pointer-events-none absolute inset-0 overflow-hidden" aria-hidden="true">
                    @for ($n = 1; $n <= 36; $n++)
                        <span class="combo-confete" style="left: {{ ($n * 37) % 100 }}%; background: {{ ['#F2B33D', '#E8673A', '#10B981', '#EC4899', '#C2410C', '#3B82F6'][$n % 6] }}; --atraso: {{ ($n % 7) * 0.12 }}s; --duracao: {{ 2.2 + ($n % 5) * 0.35 }}s; --deriva: {{ (($n * 53) % 120) - 60 }}px;"></span>
                    @endfor
                </div>

                <div class="relative bg-white dark:bg-gray-800 rounded-2xl shadow-2xl w-full {{ isset($comboModal['mensagem']) ? 'max-w-md' : 'max-w-sm' }} z-10 max-h-[92vh] overflow-y-auto p-6 text-center space-y-3">
                    <div class="text-4xl" aria-hidden="true">🎉</div>
                    <h3 class="text-lg font-extrabold uppercase text-gray-900 dark:text-white leading-tight">Promoção aplicada!</h3>
                    <p class="text-sm font-bold uppercase text-emerald-600 dark:text-emerald-400">{{ $comboModal['nome'] }}</p>
                    <ul class="text-sm text-gray-700 dark:text-gray-300 space-y-0.5">
                        @foreach ($comboModal['itens'] as $nomeItem)
                            <li>🍕 {{ $nomeItem }}</li>
                        @endforeach
                    </ul>
                    <div class="rounded-xl bg-gray-50 dark:bg-gray-900 border border-gray-200 dark:border-white/10 px-4 py-3">
                        <p class="text-sm text-gray-500 dark:text-gray-400">
                            De <span class="line-through">R$ {{ number_format($comboModal['valor_cheio'], 2, ',', '.') }}</span>
                            por <span class="text-base font-bold text-gray-900 dark:text-white">R$ {{ number_format($comboModal['preco'], 2, ',', '.') }}</span>
                        </p>
                        <p class="mt-1 text-sm font-extrabold uppercase text-emerald-600 dark:text-emerald-400">Economia de R$ {{ number_format($comboModal['desconto'], 2, ',', '.') }}</p>
                    </div>
                    <p class="text-xs text-gray-400">Bordas e adicionais são cobrados à parte.</p>

                    @isset($comboModal['mensagem'])
                        <x-pedido.mensagem-whatsapp id="mensagem-combo" :texto="$comboModal['mensagem']" linhas="8" />
                    @endisset

                    <button type="button" wire:click="recusarCombo"
                        class="w-full py-2.5 bg-primary-600 hover:bg-primary-500 text-white rounded-xl text-sm font-bold transition-colors">
                        Continuar
                    </button>
                </div>
            @else
                <div class="relative bg-white dark:bg-gray-800 rounded-2xl shadow-2xl w-full max-w-md z-10 max-h-[90vh] overflow-y-auto p-5 space-y-3">
                    <p class="text-xs font-semibold text-emerald-600 dark:text-emerald-400 flex items-center gap-1">
                        <i class='bx bxs-offer'></i> Promoção combo
                    </p>
                    <h3 class="text-lg font-bold text-gray-900 dark:text-white">{{ $comboModal['nome'] }}</h3>
                    <p class="text-sm text-gray-600 dark:text-gray-300">
                        {{ $comboModal['combos_fechados'] > 0 ? 'Mais um combo à vista!' : 'Item participante da promoção!' }}
                        Mais <b>{{ $comboModal['faltam_texto'] }}</b> e o cliente leva <b>{{ $comboModal['composicao'] }}</b>
                        por <b class="text-emerald-600 dark:text-emerald-400">R$ {{ number_format($comboModal['preco'], 2, ',', '.') }}</b>.
                    </p>

                    <div class="max-h-72 overflow-y-auto pr-1 space-y-1.5">
                        @foreach ($comboModal['produtos'] as $produtoCombo)
                            <button type="button" wire:click="escolherDoCombo({{ $produtoCombo['id'] }})"
                                class="w-full flex items-center gap-3 p-2.5 rounded-xl border-2 border-dashed border-emerald-300 dark:border-emerald-500/30 bg-white dark:bg-gray-900 text-left transition-colors hover:border-emerald-500">
                                @if ($produtoCombo['foto'])
                                    <img src="{{ $produtoCombo['foto'] }}" alt="" class="w-10 h-10 rounded-lg object-cover shrink-0">
                                @endif
                                <p class="flex-1 text-sm font-semibold text-gray-800 dark:text-gray-200 truncate min-w-0">{{ $produtoCombo['nome'] }}</p>
                                <span class="text-sm font-bold text-gray-700 dark:text-gray-300 shrink-0">R$ {{ number_format($produtoCombo['preco'], 2, ',', '.') }}</span>
                            </button>
                        @endforeach
                    </div>

                    <button type="button" wire:click="recusarCombo"
                        class="w-full py-2.5 border border-gray-300 dark:border-white/10 text-gray-700 dark:text-gray-300 rounded-xl text-sm font-medium hover:bg-gray-50 dark:hover:bg-white/5 transition-colors">
                        Continuar sem a promoção
                    </button>
                </div>
            @endif
        </div>
    @endif


    {{-- ══ MODAL: Leve também (sugestões do produto lançado) ═══════════════════
         Espera os modais de promoção, combo e do próprio produto fecharem. --}}
    @if ($leveTambemModal && ! $promoModal && ! $comboModal && ! $modalAberta && ! $saboresModalAberta)
        <div class="fixed inset-0 z-[60] flex items-center justify-center p-4" wire:keydown.escape="fecharLeveTambem">
            <div class="absolute inset-0 bg-black/50 backdrop-blur-sm" wire:click="fecharLeveTambem"></div>

            <div class="relative bg-white dark:bg-gray-800 rounded-2xl shadow-2xl w-full max-w-md z-10 max-h-[90vh] overflow-y-auto p-5 space-y-3">
                <p class="text-xs font-semibold text-primary-600 dark:text-primary-400 flex items-center gap-1">
                    <i class='bx bxs-shopping-bag'></i> Leve também
                </p>
                <h3 class="text-lg font-bold text-gray-900 dark:text-white">Ofereça junto com {{ $leveTambemModal['origem'] }}</h3>

                <div class="max-h-72 overflow-y-auto pr-1 space-y-1.5">
                    @foreach ($leveTambemModal['produtos'] as $sugerido)
                        <button type="button" wire:key="leve-tambem-{{ $sugerido['id'] }}" wire:click="escolherLeveTambem({{ $sugerido['id'] }})"
                            class="w-full flex items-center gap-3 p-2.5 rounded-xl border border-gray-200 dark:border-white/10 bg-white dark:bg-gray-900 text-left transition-colors hover:border-primary-500">
                            @if ($sugerido['foto'])
                                <img src="{{ $sugerido['foto'] }}" alt="" width="40" height="40" class="w-10 h-10 rounded-lg object-cover shrink-0">
                            @endif
                            <span class="flex-1 min-w-0">
                                <span class="block text-sm font-semibold text-gray-800 dark:text-gray-200 truncate">{{ $sugerido['nome'] }}</span>
                                @if ($sugerido['categoria'])
                                    <span class="block text-[11px] font-semibold uppercase text-gray-500 dark:text-gray-400 truncate">{{ $sugerido['categoria'] }}</span>
                                @endif
                                @php $noPedido = (float) collect($itens)->where('produto_id', $sugerido['id'])->sum('quantidade'); @endphp
                                @if ($noPedido > 0)
                                    <span class="block text-[11px] font-semibold text-emerald-600 dark:text-emerald-400">No pedido: {{ rtrim(rtrim(number_format($noPedido, 3, ',', ''), '0'), ',') }}</span>
                                @endif
                            </span>
                            <span class="text-sm font-bold text-gray-700 dark:text-gray-300 shrink-0">R$ {{ number_format($sugerido['preco'], 2, ',', '.') }}</span>
                            <i class='bx bx-plus-circle text-xl text-primary-600 shrink-0'></i>
                        </button>
                    @endforeach
                </div>

                <button type="button" wire:click="fecharLeveTambem"
                    class="w-full py-2.5 border border-gray-300 dark:border-white/10 text-gray-700 dark:text-gray-300 rounded-xl text-sm font-medium hover:bg-gray-50 dark:hover:bg-white/5 transition-colors">
                    Agora não
                </button>
            </div>
        </div>
    @endif


    {{-- ══ MODAL: editar item existente ══════════════════════════════════════ --}}
    @if ($editModalAberta && $editItemId)
        @php $editItem = collect($itens)->firstWhere('id', $editItemId); @endphp
        <div class="fixed inset-0 z-[60] flex items-center justify-center p-4" wire:keydown.escape="fecharEditModal">
            <div class="absolute inset-0 bg-black/50 backdrop-blur-sm" wire:click="fecharEditModal"></div>

            <div class="relative bg-white dark:bg-gray-800 rounded-2xl shadow-2xl w-full max-w-md z-10 max-h-[90vh] overflow-y-auto">

                {{-- Header --}}
                <div class="flex items-center justify-between px-5 pt-5 pb-4 border-b border-gray-100 dark:border-white/10">
                    <div>
                        <h3 class="text-base font-bold text-gray-800 dark:text-gray-200">{{ $editItem['produto_nome'] ?? 'Editar item' }}</h3>
                        <p class="text-xs text-gray-400 dark:text-gray-500 mt-0.5">Alterar observação e adicionais</p>
                    </div>
                    <button wire:click="fecharEditModal" type="button" class="text-gray-400 hover:text-gray-600 dark:text-gray-500 dark:hover:text-gray-300 transition-colors">
                        <svg class="w-5 h-5" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor"><path d="M6.28 5.22a.75.75 0 00-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 101.06 1.06L10 11.06l3.72 3.72a.75.75 0 101.06-1.06L11.06 10l3.72-3.72a.75.75 0 00-1.06-1.06L10 8.94 6.28 5.22z" /></svg>
                    </button>
                </div>

                <div class="px-5 py-4 space-y-5">

                    {{-- Cliente (apenas sessão de mesa) --}}
                    @if (count($sessaoMesaClientes) > 0)
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">
                                <i class='bx bx-user text-primary-600'></i> Para qual cliente?
                            </label>
                            <div class="flex flex-wrap gap-2">
                                <button wire:click="$set('editClienteId', null)" type="button"
                                        class="px-3 py-1.5 text-xs font-semibold rounded-full border-2 transition-colors
                                            {{ $editClienteId === null ? 'bg-gray-800 text-white border-gray-800' : 'bg-white dark:bg-gray-900 text-gray-600 dark:text-gray-300 border-gray-300 dark:border-white/10 hover:border-gray-500 dark:hover:border-white/20' }}">
                                    Sem cliente
                                </button>
                                @foreach ($sessaoMesaClientes as $mc)
                                    <button wire:click="$set('editClienteId', {{ $mc['id'] }})" type="button"
                                            class="px-3 py-1.5 text-xs font-semibold rounded-full border-2 transition-colors
                                                {{ $editClienteId == $mc['id'] ? 'bg-primary-600 text-white border-primary-600' : 'bg-white dark:bg-gray-900 text-gray-600 dark:text-gray-300 border-gray-300 dark:border-white/10 hover:border-primary-400 dark:hover:border-primary-500/50' }}">
                                        {{ $mc['nome'] }}
                                    </button>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    {{-- Adicionais --}}
                    @if (count($editAdicionaisDisponiveis) > 0)
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">Adicionais</label>
                            <div class="space-y-1.5 max-h-48 overflow-y-auto">
                                @foreach ($editAdicionaisDisponiveis as $adicional)
                                    @php $sel = in_array($adicional['id'], $editAdicionaisSelecionados); @endphp
                                    <label class="flex items-center justify-between p-2.5 rounded-xl border cursor-pointer transition-colors
                                        {{ $sel ? 'border-primary-400 dark:border-primary-500/50 bg-primary-50 dark:bg-primary-500/10' : 'border-gray-200 dark:border-white/10 bg-white dark:bg-gray-900 hover:border-primary-300 dark:hover:border-primary-500/30' }}">
                                        <div class="flex items-center gap-2.5">
                                            <input type="checkbox"
                                                wire:click="toggleEditAdicional({{ $adicional['id'] }})"
                                                @checked($sel)
                                                class="w-4 h-4 rounded border-gray-300 dark:border-white/20 dark:bg-gray-900 text-primary-600 focus:ring-primary-500" />
                                            <span class="text-sm text-gray-700 dark:text-gray-300">{{ $adicional['nome'] }}</span>
                                        </div>
                                        <span class="text-sm font-semibold text-green-600 dark:text-green-400">+ R$ {{ number_format($adicional['valor'], 2, ',', '.') }}</span>
                                    </label>
                                @endforeach
                            </div>
                        </div>
                    @else
                        <p class="text-sm text-gray-400 dark:text-gray-500 text-center py-2">Nenhum adicional disponível para este produto</p>
                    @endif

                    {{-- Observação --}}
                    <div>
                        <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Observação</label>
                        <textarea wire:model="editObservacao" rows="3"
                            placeholder="Ex: sem cebola, bem passado..."
                            class="w-full border border-gray-300 dark:border-white/10 rounded-xl p-2.5 text-sm text-gray-700 dark:text-gray-200 bg-white dark:bg-gray-900 placeholder-gray-400 dark:placeholder-gray-500 focus:outline-none focus:ring-2 focus:ring-primary-500 focus:border-transparent resize-none"
                        ></textarea>
                    </div>

                    {{-- Botões --}}
                    <div class="flex gap-3">
                        <button wire:click="fecharEditModal" type="button"
                            class="flex-1 py-2.5 border border-gray-300 dark:border-white/10 rounded-xl text-sm font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-white/5 transition-colors">
                            Cancelar
                        </button>
                        <button wire:click="salvarEdicaoItem" type="button"
                            class="flex-1 py-2.5 bg-primary-600 hover:bg-primary-700 text-white rounded-xl text-sm font-bold transition-colors shadow-sm">
                            Salvar Alterações
                        </button>
                    </div>
                </div>
            </div>
        </div>
    @endif


    {{-- ══ MODAL: sabores ════════════════════════════════════════════════════
         A seleção (ids), o desenho da pizza, o contador e a prévia do preço vivem
         no Alpine: tocar num sabor não vai ao servidor (modo "inteira" avisa o
         servidor, porque perguntas e ofertas dependem do produto). O preço lançado
         é sempre o do servidor (confirmarSabores recebe só os ids).
         O atributo x-data NÃO pode mudar entre renders (modo e ids vêm do $wire no
         init): se mudar, o morph do Livewire reinicia só a raiz e as linhas ficam
         presas ao escopo antigo. --}}
    @if ($saboresModalAberta && count($saboresProdutos) > 0)
        <div class="fixed inset-0 z-[60] flex items-end sm:items-center justify-center" wire:keydown.escape="fecharSaboresModal"
             x-data="{
                modo: 1,
                ids: [],
                adicionaisMarcados: [],
                etapaAdicionais: false,
                sabores: @js(array_map(fn ($s) => ['id' => (int) $s['id'], 'nome' => $s['nome'], 'foto' => $s['fotoPizza'] ?? $s['foto'], 'preco' => (float) $s['preco'], 'precoInteira' => (float) ($s['precoInteira'] ?? $s['preco']), 'adicionais' => $s['adicionais'] ?? []], $saboresProdutos)),
                regra: @js($saboresRegraPreco),
                formato: @js($saboresFormato),
                init() {
                    this.modo = this.$wire.saboresModo;
                    this.ids = this.$wire.saboresSelecionados.map(s => Number(s.id));
                },
                marcado(id) { return this.ids.includes(id); },
                posicao(id) { return this.ids.indexOf(id) + 1; },
                get escolhidos() { return this.ids.map(id => this.sabores.find(s => s.id === id)).filter(Boolean); },
                get pronto() { return this.ids.length === this.modo; },
                get nomes() { return this.escolhidos.map(s => s.nome).join(' / '); },
                /** Adicionais vinculados a TODOS os sabores escolhidos (a regra do servidor). */
                get adicionaisComuns() {
                    const escolhidos = this.escolhidos;
                    if (! escolhidos.length) { return []; }
                    return escolhidos
                        .map(s => s.adicionais)
                        .reduce((comuns, doSabor) => comuns.filter(a => doSabor.some(b => b.id === a.id)));
                },
                get adicionaisValidos() {
                    const comuns = this.adicionaisComuns.map(a => a.id);
                    return this.adicionaisMarcados.filter(id => comuns.includes(id));
                },
                get valorAdicionais() {
                    return this.adicionaisComuns.filter(a => this.adicionaisValidos.includes(a.id)).reduce((t, a) => t + a.valor, 0);
                },
                /** Pizza sem adicional comum confirma direto; com adicional, abre a pergunta em um segundo modal. */
                continuar() {
                    if (! this.pronto) { return; }
                    if (this.adicionaisComuns.length > 0) { this.etapaAdicionais = true; return; }
                    this.$wire.confirmarSabores(this.ids, []);
                },
                async confirmarComAdicionais(comAdicionais) {
                    const lista = comAdicionais ? this.adicionaisValidos : [];
                    this.etapaAdicionais = false;
                    await this.$wire.confirmarSabores(this.ids, lista);
                },
                alternarAdicional(id) {
                    this.adicionaisMarcados = this.adicionaisMarcados.includes(id)
                        ? this.adicionaisMarcados.filter(i => i !== id)
                        : [...this.adicionaisMarcados, id];
                },
                get previa() {
                    if (! this.escolhidos.length) { return null; }
                    const centavos = this.escolhidos.map(s => Math.round((this.modo === 1 ? s.precoInteira : s.preco) * 100));
                    return ((this.regra === 'MAIOR' ? Math.max(...centavos) : Math.round(centavos.reduce((a, b) => a + b, 0) / this.escolhidos.length)) + Math.round(this.valorAdicionais * 100)) / 100;
                },
                get regraTexto() {
                    if (this.modo < 2) { return ''; }
                    return (this.modo === 2 ? 'Meia a meia' : this.modo + ' sabores') + (this.regra === 'MAIOR' ? ': vale o valor do sabor mais caro' : ': valor pela média dos sabores');
                },
                get desenho() {
                    if (! window.desenharPizza) { return ''; }
                    return window.desenharPizza({ formato: this.formato, quantidade: this.modo, sabores: this.escolhidos });
                },
                dinheiro(v) { return 'R$ ' + Number(v || 0).toFixed(2).replace('.', ',').replace(/\B(?=(\d{3})+(?!\d))/g, '.'); },
                trocarModo(n) {
                    if (n === this.modo) { return; }
                    this.modo = n;
                    this.ids = [];
                    this.$wire.setModoSabores(n);
                },
                tocar(id) {
                    if (this.marcado(id)) {
                        this.ids = this.ids.filter(i => i !== id);
                    } else if (this.modo === 1) {
                        this.ids = [id];
                    } else if (this.ids.length < this.modo) {
                        this.ids = [...this.ids, id];
                    } else {
                        return;
                    }
                    if (this.modo === 1) { this.$wire.toggleSabor(id); return; }
                    // Meia a meia: só completa (ou deixando de estar) vai ao
                    // servidor, para mostrar as ofertas da promoção adicional.
                    if (this.ids.length === this.modo || this.ids.length === this.modo - 1) { this.$wire.sincronizarSabores(this.ids); }
                },
             }">
            <div class="absolute inset-0 bg-black/50 backdrop-blur-sm" wire:click="fecharSaboresModal"></div>

            <div class="relative w-full max-w-lg bg-white dark:bg-gray-800 rounded-t-2xl sm:rounded-2xl shadow-2xl flex flex-col max-h-[92vh] z-10">

                {{-- Toast temporário: erro/aviso de estoque (mesmo motivo do modal de item único) --}}
                @if ($erroEstoque || $avisoEstoque)
                    <div wire:key="toast-estoque-sabores-{{ md5(($erroEstoque ?? '').($avisoEstoque ?? '')) }}"
                         x-data
                         x-init="setTimeout(() => $wire.fecharToastEstoque(), 5000)"
                         class="absolute top-3 inset-x-3 z-20 flex items-start gap-2 px-3 py-2.5 rounded-xl border shadow-lg text-sm {{ $erroEstoque ? 'bg-red-50 dark:bg-red-500/10 border-red-200 dark:border-red-500/20 text-red-700 dark:text-red-400' : 'bg-amber-50 dark:bg-amber-500/10 border-amber-200 dark:border-amber-500/20 text-amber-700 dark:text-amber-400' }}">
                        <i class='bx {{ $erroEstoque ? "bx-error-circle" : "bx-error" }} text-base mt-0.5 shrink-0'></i>
                        <span class="flex-1">{{ $erroEstoque ?? $avisoEstoque }}</span>
                        <button type="button" wire:click="fecharToastEstoque" class="shrink-0 opacity-60 hover:opacity-100">
                            <i class='bx bx-x text-lg'></i>
                        </button>
                    </div>
                @endif

                {{-- Header --}}
                <div class="flex items-center justify-between px-5 py-4 border-b border-gray-100 dark:border-white/10 shrink-0">
                    <div>
                        <h3 class="text-gray-800 dark:text-gray-200 font-bold text-base">{{ $saboresCategoriaNome }}</h3>
                        <p class="text-gray-500 dark:text-gray-400 text-sm mt-0.5">
                            <span class="font-semibold" :class="pronto ? 'text-green-600 dark:text-green-400' : 'text-primary-600 dark:text-primary-400'" x-text="ids.length + ' de ' + modo"></span>
                            <span x-text="modo > 1 ? 'sabores escolhidos' : 'sabor escolhido'"></span>
                        </p>
                    </div>
                    <button wire:click="fecharSaboresModal" type="button" class="w-11 h-11 -mr-2 flex items-center justify-center rounded-full text-gray-400 hover:text-gray-600 dark:text-gray-500 dark:hover:text-gray-300 transition-colors" aria-label="Fechar">
                        <svg class="w-5 h-5" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor"><path d="M6.28 5.22a.75.75 0 00-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 101.06 1.06L10 11.06l3.72 3.72a.75.75 0 101.06-1.06L11.06 10l3.72-3.72a.75.75 0 00-1.06-1.06L10 8.94 6.28 5.22z" /></svg>
                    </button>
                </div>

                {{-- Seletor de modo --}}
                <div class="px-5 py-3 border-b border-gray-100 dark:border-white/10 shrink-0">
                    <p class="text-gray-500 dark:text-gray-400 text-xs uppercase font-semibold tracking-wide mb-2">Como deseja?</p>
                    <div class="flex gap-2">
                        <button @click="trocarModo(1)" type="button"
                            :class="modo === 1 ? 'bg-primary-600 text-white border-primary-600' : 'bg-white dark:bg-gray-900 text-gray-600 dark:text-gray-300 border-gray-300 dark:border-white/10 hover:border-primary-400'"
                            class="flex-1 min-h-11 border rounded-lg py-2 text-sm font-semibold transition-colors">
                            <i class='bx bxs-circle text-xs mr-1'></i> Inteiro
                        </button>
                        @foreach ($saboresOpcoes as $opcaoSabor)
                            <button @click="trocarModo({{ (int) $opcaoSabor['quantidade'] }})" type="button"
                                :class="modo === {{ (int) $opcaoSabor['quantidade'] }} ? 'bg-primary-600 text-white border-primary-600' : 'bg-white dark:bg-gray-900 text-gray-600 dark:text-gray-300 border-gray-300 dark:border-white/10 hover:border-primary-400'"
                                class="flex-1 min-h-11 border rounded-lg py-2 text-sm font-semibold transition-colors">
                                <i class='bx {{ $opcaoSabor['quantidade'] === 2 ? 'bxs-pie-chart-alt-2' : 'bxs-pie-chart' }} text-xs mr-1'></i> {{ $opcaoSabor['descricao'] }}
                            </button>
                        @endforeach
                    </div>
                </div>

                {{-- Cliente (apenas sessão de mesa) --}}
                @if (count($sessaoMesaClientes) > 0)
                    <div class="px-5 py-3 border-b border-gray-100 dark:border-white/10 shrink-0">
                        <p class="text-gray-500 dark:text-gray-400 text-xs uppercase font-semibold tracking-wide mb-2">
                            <i class='bx bx-user text-primary-600'></i> Para qual cliente?
                        </p>
                        <div class="flex flex-wrap gap-2">
                            <button wire:click="$set('clienteSelecionadoId', null)" type="button"
                                    class="px-3 py-2 min-h-11 text-sm font-semibold rounded-full border-2 transition-colors
                                        {{ $clienteSelecionadoId === null ? 'bg-gray-800 text-white border-gray-800' : 'bg-white dark:bg-gray-900 text-gray-600 dark:text-gray-300 border-gray-300 dark:border-white/10 hover:border-gray-500 dark:hover:border-white/20' }}">
                                Sem cliente
                            </button>
                            @foreach ($sessaoMesaClientes as $mc)
                                <button wire:click="$set('clienteSelecionadoId', {{ $mc['id'] }})" type="button"
                                        class="px-3 py-2 min-h-11 text-sm font-semibold rounded-full border-2 transition-colors
                                            {{ $clienteSelecionadoId == $mc['id'] ? 'bg-primary-600 text-white border-primary-600' : 'bg-white dark:bg-gray-900 text-gray-600 dark:text-gray-300 border-gray-300 dark:border-white/10 hover:border-primary-400' }}">
                                    {{ $mc['nome'] }}
                                </button>
                            @endforeach
                        </div>
                    </div>
                @endif

                {{-- Desenho da pizza (só nas de vários sabores) e a regra de preço --}}
                <div class="flex items-center gap-4 px-5 py-3 border-b border-gray-100 dark:border-white/10 shrink-0">
                    <div class="w-24 h-24 shrink-0" x-html="desenho"></div>
                    <div class="min-w-0 text-sm">
                        <p class="text-gray-500 dark:text-gray-400" x-show="modo > 1" x-text="regraTexto"></p>
                        <p class="mt-1 text-gray-800 dark:text-gray-200" x-show="previa !== null">
                            Prévia: <span class="font-bold tabular-nums" x-text="dinheiro(previa)"></span>
                            <span class="block text-xs text-gray-400 dark:text-gray-500">O valor final é calculado ao confirmar.</span>
                        </p>
                    </div>
                </div>

                {{-- Lista de sabores --}}
                <div class="overflow-y-auto flex-1 px-4 py-2">
                    @foreach ($saboresProdutos as $sabor)
                        <div wire:key="sabor-{{ $sabor['id'] }}"
                             @click="tocar({{ (int) $sabor['id'] }})"
                             id="sabor-item-{{ $sabor['id'] }}"
                             :class="marcado({{ (int) $sabor['id'] }}) ? 'border-primary-500 bg-primary-50 dark:border-primary-500/60 dark:bg-primary-500/10' : 'border-gray-200 dark:border-white/10 bg-white dark:bg-gray-900 hover:border-primary-300'"
                             class="flex items-center gap-3 p-3 mb-2 rounded-xl border-2 cursor-pointer transition-colors select-none">
                            @if (!empty($sabor['foto']))
                                <img src="{{ $sabor['foto'] }}" alt="{{ $sabor['nome'] }}" width="56" height="56" loading="lazy" class="w-14 h-14 object-cover rounded-lg shrink-0 bg-gray-100 dark:bg-gray-900"
                                     onerror="this.style.display='none'">
                            @else
                                <div class="w-14 h-14 rounded-lg bg-gray-100 dark:bg-gray-900 flex items-center justify-center shrink-0">
                                    <svg class="w-6 h-6 text-gray-400 dark:text-gray-500" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M2.25 15.75l5.159-5.159a2.25 2.25 0 013.182 0l5.159 5.159m-1.5-1.5l1.409-1.409a2.25 2.25 0 013.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 001.5-1.5V6a1.5 1.5 0 00-1.5-1.5H3.75A1.5 1.5 0 002.25 6v12a1.5 1.5 0 001.5 1.5zm10.5-11.25h.008v.008h-.008V8.25zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0z" /></svg>
                                </div>
                            @endif
                            <div class="flex-1 min-w-0">
                                <p class="text-gray-800 dark:text-gray-200 text-sm font-semibold leading-tight flex items-center gap-1">
                                    {{ $sabor['nome'] }}
                                    @if (!empty($sabor['temRelampago']))
                                        <span class="inline-flex items-center gap-0.5 text-xs font-bold text-white bg-red-600 rounded px-1 py-0.5 shrink-0">
                                            <i class='bx bxs-bolt text-xs'></i> RELÂMPAGO
                                        </span>
                                    @endif
                                </p>
                                @if (!empty($sabor['codimentacao']))
                                    <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">{{ $sabor['codimentacao'] }}</p>
                                @endif
                                {{-- Pizza inteira: preço com o do gatilho da promoção adicional; sabores: o da fração. --}}
                                @php $precoSabor = $saboresModo === 1 ? (float) ($sabor['precoInteira'] ?? $sabor['preco']) : (float) $sabor['preco']; @endphp
                                <div class="flex items-baseline gap-1.5 mt-0.5">
                                    @if ($precoSabor < $sabor['precoOriginal'])
                                        <span class="text-gray-400 dark:text-gray-500 text-xs line-through">R$ {{ number_format($sabor['precoOriginal'], 2, ',', '.') }}</span>
                                        <span class="text-green-600 dark:text-green-400 text-sm font-bold">R$ {{ number_format($precoSabor, 2, ',', '.') }}</span>
                                    @else
                                        <span class="text-gray-700 dark:text-gray-300 text-sm font-bold">R$ {{ number_format($precoSabor, 2, ',', '.') }}</span>
                                    @endif
                                </div>
                                @if (!empty($sabor['controlaEstoque']))
                                    @php $saldoSabor = (float) $sabor['saldoEstoque']; @endphp
                                    <span class="inline-flex items-center gap-0.5 text-xs font-semibold mt-0.5 {{ $saldoSabor > 0 ? 'text-gray-500 dark:text-gray-400' : 'text-red-500 dark:text-red-400' }}">
                                        <i class='bx bxs-package'></i>
                                        {{ $saldoSabor == floor($saldoSabor) ? (int) $saldoSabor : number_format($saldoSabor, 2, ',', '.') }} {{ $sabor['unidadeEstoque'] }}
                                    </span>
                                @endif
                            </div>
                            <div class="w-8 h-8 rounded-full flex items-center justify-center shrink-0 transition-colors text-white text-sm font-bold"
                                 :class="marcado({{ (int) $sabor['id'] }}) ? 'bg-primary-600' : 'bg-gray-200 dark:bg-gray-700'"
                                 x-text="marcado({{ (int) $sabor['id'] }}) ? (modo > 1 ? posicao({{ (int) $sabor['id'] }}) + 'º' : '✓') : ''"></div>
                        </div>
                    @endforeach
                </div>

                {{-- Rodapé --}}
                <div class="px-5 py-4 border-t border-gray-100 dark:border-white/10 shrink-0 space-y-3">
                    <p x-show="ids.length > 0" x-cloak class="text-gray-500 dark:text-gray-400 text-xs">
                        <span class="font-semibold text-gray-700 dark:text-gray-300">Selecionados:</span>
                        <span x-text="nomes"></span>
                    </p>

                    @include('livewire.partials.perguntas-item')

                    {{-- Oferta de promoção adicional (pizza inteira, ou de sabores quando a campanha vale para meia a meia) --}}
                    @if (count($ofertasDisponiveis) > 0)
                        <div class="space-y-1.5">
                            <p class="text-xs font-semibold text-pink-600 dark:text-pink-400 flex items-center gap-1">
                                <i class='bx bxs-gift'></i> Oferta especial — escolha 1 (opcional)
                            </p>
                            <div class="max-h-64 overflow-y-auto pr-1 space-y-1.5">
                            @foreach ($ofertasDisponiveis as $opcao)
                                <button type="button" wire:click="selecionarOferta({{ $opcao['oferta_id'] }})"
                                    class="w-full flex items-center justify-between gap-3 p-3 rounded-xl border-2 text-left transition-colors
                                    {{ $ofertaEscolhidaId === $opcao['oferta_id'] ? 'border-pink-400 dark:border-pink-500/50 bg-pink-50 dark:bg-pink-500/10' : 'border-dashed border-pink-300 dark:border-pink-500/30 bg-white dark:bg-gray-900' }}">
                                    <p class="text-sm font-semibold text-gray-800 dark:text-gray-200 truncate min-w-0">
                                        Leve também {{ $opcao['categoria_nome'] ? $opcao['categoria_nome'].': ' : '' }}{{ $opcao['nome'] }}
                                    </p>
                                    <span class="text-sm font-bold text-pink-600 dark:text-pink-400 shrink-0">{{ $opcao['valor_adicional'] > 0 ? '+ R$ '.number_format($opcao['valor_adicional'], 2, ',', '.') : 'Grátis' }}</span>
                                </button>
                            @endforeach
                            </div>
                        </div>
                    @endif

                    <input type="text" wire:model="saboresObservacao" maxlength="255"
                        placeholder="Observação (ex.: sem cebola, bem assada)"
                        class="w-full px-3 py-2 text-sm border border-gray-300 dark:border-white/10 rounded-xl bg-white dark:bg-gray-900 text-gray-700 dark:text-gray-200 placeholder-gray-400 focus:outline-none focus:ring-2 focus:ring-primary-500 focus:border-transparent" />

                    @if ($erroPromocao)
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $erroPromocao }}</p>
                    @endif

                    <div class="flex gap-3">
                        <button wire:click="fecharSaboresModal" type="button"
                            class="flex-1 min-h-11 py-2.5 border border-gray-300 dark:border-white/10 rounded-xl text-sm font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-white/5 transition-colors">
                            Cancelar
                        </button>
                        <button @click="continuar()" type="button"
                            :disabled="! pronto"
                            :class="pronto ? 'bg-primary-600 hover:bg-primary-700 text-white' : 'bg-gray-100 dark:bg-white/5 text-gray-400 dark:text-gray-500 cursor-not-allowed'"
                            class="flex-1 min-h-11 py-2.5 rounded-xl text-sm font-bold transition-colors shadow-sm"
                            x-text="pronto ? (adicionaisComuns.length > 0 ? 'Continuar' : 'Confirmar') : 'Selecione ' + (modo - ids.length) + ' mais'">
                        </button>
                    </div>
                </div>
            </div>

            {{-- Segundo modal: pergunta de adicionais, só quando os sabores escolhidos têm adicional em comum --}}
            <div x-show="etapaAdicionais" x-cloak x-transition.opacity class="fixed inset-0 z-[70] flex items-end sm:items-center justify-center"
                 @keydown.escape.window="etapaAdicionais = false">
                <div class="absolute inset-0 bg-black/60" @click="etapaAdicionais = false"></div>
                <div class="relative w-full max-w-md bg-white dark:bg-gray-800 rounded-t-2xl sm:rounded-2xl shadow-2xl flex flex-col max-h-[85vh]" role="dialog" aria-modal="true" aria-labelledby="titulo-adicionais-sabores">
                    <div class="px-5 py-4 border-b border-gray-100 dark:border-white/10 shrink-0">
                        <h3 id="titulo-adicionais-sabores" class="text-gray-800 dark:text-gray-200 font-bold text-base">Quer adicionar algo?</h3>
                        <p class="text-gray-500 dark:text-gray-400 text-sm mt-0.5" x-text="nomes"></p>
                    </div>
                    <div class="overflow-y-auto flex-1 px-5 py-3 space-y-2">
                        <template x-for="adicional in adicionaisComuns" :key="adicional.id">
                            <button type="button" @click="alternarAdicional(adicional.id)"
                                :aria-pressed="adicionaisValidos.includes(adicional.id)"
                                :class="adicionaisValidos.includes(adicional.id) ? 'border-primary-400 dark:border-primary-500/50 bg-primary-50 dark:bg-primary-500/10' : 'border-gray-200 dark:border-white/10 bg-white dark:bg-gray-900 hover:border-primary-300'"
                                class="w-full min-h-12 flex items-center justify-between gap-3 p-3 rounded-xl border text-left transition-colors">
                                <span class="flex items-center gap-3 min-w-0">
                                    <span class="w-5 h-5 shrink-0 rounded border flex items-center justify-center text-xs text-white"
                                          :class="adicionaisValidos.includes(adicional.id) ? 'border-primary-600 bg-primary-600' : 'border-gray-300 dark:border-white/20'"
                                          x-text="adicionaisValidos.includes(adicional.id) ? '✓' : ''"></span>
                                    <span class="text-sm text-gray-700 dark:text-gray-300 truncate" x-text="adicional.nome"></span>
                                </span>
                                <span class="text-sm font-semibold text-green-600 dark:text-green-400 shrink-0" x-text="adicional.valor > 0 ? '+ ' + dinheiro(adicional.valor) : ''"></span>
                            </button>
                        </template>
                    </div>
                    <div class="px-5 py-4 border-t border-gray-100 dark:border-white/10 shrink-0 space-y-3">
                        <p class="text-sm text-gray-800 dark:text-gray-200">
                            Prévia: <span class="font-bold tabular-nums" x-text="dinheiro(previa)"></span>
                            <span class="block text-xs text-gray-400 dark:text-gray-500">O valor final é calculado ao confirmar.</span>
                        </p>
                        <div class="flex gap-3">
                            <button type="button" @click="etapaAdicionais = false"
                                class="min-h-11 px-4 border border-gray-300 dark:border-white/10 rounded-xl text-sm font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-white/5 transition-colors">
                                Voltar
                            </button>
                            <button type="button" @click="confirmarComAdicionais(false)"
                                class="flex-1 min-h-11 border border-gray-300 dark:border-white/10 rounded-xl text-sm font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-white/5 transition-colors">
                                Sem adicionais
                            </button>
                            <button type="button" @click="confirmarComAdicionais(true)" :disabled="adicionaisValidos.length === 0"
                                :class="adicionaisValidos.length > 0 ? 'bg-primary-600 hover:bg-primary-700 text-white' : 'bg-gray-100 dark:bg-white/5 text-gray-400 dark:text-gray-500 cursor-not-allowed'"
                                class="flex-1 min-h-11 rounded-xl text-sm font-bold transition-colors shadow-sm">
                                Adicionar
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    @endif

</div>

{{--
    Card de pedido do Painel de Pedidos.

    UM card para todas as colunas. Na tela legada este markup estava duplicado
    quatro vezes (~200 linhas de template literal em JavaScript cada), com as
    variações espalhadas por ifs aninhados.

    O que varia por coluna:
    - endereço aparece quando o pedido exige entrega (flag da opção de entrega,
      não o `opcao_entrega.id === 3` hardcoded da tela antiga);
    - entregador aparece quando há um atribuído;
    - o aviso "já pago" aparece quando o pedido tem venda finalizada;
    - o botão primário vem de $acaoPrimaria;
    - pedido de app de delivery (D22) troca o selo do tipo de atendimento pela
      etiqueta do canal e mostra "Pago no app", TESTE (canal em modo teste),
      os alertas do pedido externo e o tempo estimado depois do aceite.

    Relações do Pedido usam withDefault() (cliente, opcaoEntrega, sessaoMesa.mesa),
    então NUNCA vêm null: checar a FK, não o objeto.
--}}
@php
    use App\Enums\UrgenciaPedidoEnum;
    use App\Filament\Support\PedidoStatusActions;
    use App\Services\Integracao\Pedidos\CancelamentoPedidoExterno;
    use App\Support\FormatoDuracao;
    use App\Support\FormatoQuantidade;

    $urgencia = UrgenciaPedidoEnum::paraPedido($pedido, $status);
    $minutos = UrgenciaPedidoEnum::minutosNoStatus($pedido, $status);
    $itens = $pedido->item_pedido_pedido_id;
    $jaPago = $pedido->pedido_datahora_finalizado !== null;
    $tipoAtendimento = $pedido->tipoAtendimento();
    $podeLinkEntrega = PedidoStatusActions::podeLinkEntrega($pedido);
    $podeTrocarEntregador = PedidoStatusActions::podeTrocarEntregador($pedido);
    $temProducao = (int) ($pedido->producao_total ?? 0) > 0;
    $podeVerProducao = $temProducao && auth()->user()?->can('viewAny', \App\Models\ProducaoItem::class);
    $podePriorizar = $temProducao && $pedido->pedido_producao_status?->aindaNaCozinha() && auth()->user()?->can('priorizar', \App\Models\ProducaoItem::class);
    $podeLiberar = (int) ($pedido->producao_segurados ?? 0) > 0 && auth()->user()?->can('priorizar', \App\Models\ProducaoItem::class);
    $externo = $pedido->ehDeAppParceiro() ? $pedido->pedidoExterno : null;
    $canal = $externo?->canal;
    $alertasApp = collect($externo?->alertas ?? []);
    $rotulosAlerta = ['divergencia_preco' => 'Preço diferente do canal', 'produto_pausado' => 'Produto pausado'];
@endphp

<div
    class="rounded-lg bg-white dark:bg-gray-900 shadow-sm ring-1 ring-gray-950/5 dark:ring-white/10 {{ $urgencia->classeBorda() }}"
>
    {{-- Área clicável: abre o modal de detalhes. Os botões de ação ficam fora
         dela, no rodapé, pra não competir por clique. --}}
    <div
        wire:click="mountAction('verDetalhes', { pedido: {{ $pedido->id }} })"
        class="cursor-pointer"
    >
    {{-- Cabeçalho: número, tempo no status, forma de entrega --}}
    <div class="flex items-start justify-between gap-2 px-3 pt-2.5">
        <div class="min-w-0">
            <span class="text-base font-bold text-gray-950 dark:text-white">#{{ $pedido->id }}</span>

            @if ($pedido->pedido_sessao_mesa_id)
                <span class="ml-1 text-sm font-semibold text-primary-600 dark:text-primary-400">
                    {{ $pedido->sessaoMesa->mesa->mesa_nome }}
                </span>
            @endif

            @if ($externo)
                <span class="ml-1 inline-block rounded-full bg-violet-600 px-1.5 py-0.5 text-[10px] font-bold uppercase text-white" title="Pedido do app de delivery">
                    {{ $canal?->nome ?? 'App de delivery' }}
                </span>

                @if ($canal?->modo_teste)
                    <span class="ml-1 inline-block rounded-full bg-amber-100 px-1.5 py-0.5 text-[10px] font-bold text-amber-700 dark:bg-amber-500/15 dark:text-amber-400" title="Canal em modo teste">
                        TESTE
                    </span>
                @endif
            @else
                <span class="ml-1 inline-block rounded-full bg-gray-100 px-1.5 py-0.5 text-[10px] font-semibold uppercase text-gray-600 dark:bg-white/10 dark:text-gray-300">
                    {{ $tipoAtendimento->label() }}
                </span>
            @endif

            <div class="truncate text-xs text-gray-500 dark:text-gray-400">
                {{ $pedido->rotuloEntrega() }}
                @if ($pedido->pedido_cliente_id)
                    &middot; {{ $pedido->cliente->cliente_nome }}
                    @if ($pedido->cliente->cliente_celular)
                        &middot; {{ $pedido->cliente->cliente_celular }}
                    @endif
                @endif
            </div>
        </div>

        {{-- Tempo no status atual. É a informação que faltava: antes o card
             mostrava só a hora de abertura e a cozinha calculava de cabeça. --}}
        <div class="shrink-0 text-right">
            @if ($minutos !== null)
                <span
                    @class([
                        'inline-flex items-center gap-1 rounded-md px-1.5 py-0.5 text-xs font-semibold tabular-nums',
                        'bg-gray-100 text-gray-700 dark:bg-white/5 dark:text-gray-300' => $urgencia->ehNormal(),
                        'bg-amber-100 text-amber-700 dark:bg-amber-500/15 dark:text-amber-400' => $urgencia === UrgenciaPedidoEnum::ATENCAO,
                        'bg-red-100 text-red-700 dark:bg-red-500/15 dark:text-red-400' => $urgencia === UrgenciaPedidoEnum::ATRASADO,
                    ])
                    title="{{ $urgencia->label() }} neste status"
                >
                    <x-heroicon-m-clock class="h-3.5 w-3.5" />
                    {{ FormatoDuracao::minutos($minutos) }}
                </span>
            @endif

            @if ($pedido->pedido_datahora_abertura)
                <div class="mt-0.5 text-[11px] text-gray-400 tabular-nums">
                    {{ $pedido->pedido_datahora_abertura->format('H:i') }}
                </div>
            @endif
        </div>
    </div>

    {{-- Pedido de app: alertas (o pedido de cancelamento em destaque) e o
         tempo estimado informado no aceite. --}}
    @if ($externo && ($alertasApp->isNotEmpty() || $externo->tempo_estimado_minutos))
        <div class="mt-2 flex flex-col gap-1 px-3">
            @foreach ($alertasApp as $alerta)
                @if (($alerta['tipo'] ?? null) === CancelamentoPedidoExterno::ALERTA_CANCELAMENTO_SOLICITADO)
                    <div class="flex items-start gap-1.5 rounded-md border border-danger-300 bg-danger-50 px-2 py-1.5 text-xs font-bold text-danger-700 dark:border-danger-500/40 dark:bg-danger-500/10 dark:text-danger-400">
                        <x-heroicon-m-exclamation-triangle class="mt-0.5 h-4 w-4 shrink-0" />
                        <div>
                            O app pediu cancelamento
                            <span class="block font-normal">{{ $alerta['mensagem'] ?? '' }}</span>
                        </div>
                    </div>
                @else
                    <div class="flex items-start gap-1.5 rounded-md bg-amber-50 px-2 py-1 text-xs text-amber-800 ring-1 ring-amber-200 dark:bg-amber-500/10 dark:text-amber-400 dark:ring-amber-500/30">
                        <x-heroicon-m-exclamation-circle class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                        <span>
                            @if (isset($rotulosAlerta[$alerta['tipo'] ?? '']))
                                <span class="font-semibold">{{ $rotulosAlerta[$alerta['tipo']] }}:</span>
                            @endif
                            {{ $alerta['mensagem'] ?? '' }}
                        </span>
                    </div>
                @endif
            @endforeach

            @if ($externo->tempo_estimado_minutos)
                <div class="flex items-center gap-1.5 text-xs font-medium text-gray-600 dark:text-gray-300">
                    <x-heroicon-m-clock class="h-3.5 w-3.5 shrink-0 text-gray-400" />
                    <span>Tempo estimado: {{ $externo->tempo_estimado_minutos }} min</span>
                </div>
            @endif
        </div>
    @endif

    {{-- Endereço, só para quem sai para entrega --}}
    @if ($pedido->exigeEntrega() && $pedido->pedido_endereco_entrega)
        <div class="mt-2 flex items-start gap-1.5 px-3 text-xs text-gray-600 dark:text-gray-300">
            <x-heroicon-m-map-pin class="mt-0.5 h-3.5 w-3.5 shrink-0 text-gray-400" />
            <span>{{ $pedido->pedido_endereco_entrega }}</span>
        </div>
    @endif

    @if ($pedido->pedido_usuario_entrega_id)
        <div class="mt-1 flex items-center gap-1.5 px-3 text-xs font-medium text-gray-600 dark:text-gray-300">
            <x-heroicon-m-truck class="h-3.5 w-3.5 shrink-0 text-gray-400" />
            <span>{{ $pedido->entregador->name_first }}</span>
        </div>
    @endif

    {{-- Andamento na cozinha (módulo de cozinha) --}}
    <x-pedido.producao :pedido="$pedido" />

    {{-- Itens --}}
    <ul class="mt-2 divide-y divide-gray-100 border-t border-gray-100 dark:divide-white/5 dark:border-white/5">
        @foreach ($itens as $item)
            <li class="flex gap-2 px-3 py-1.5">
                <span class="w-6 shrink-0 text-center text-[13px] font-bold text-gray-950 tabular-nums dark:text-white">
                    {{ FormatoQuantidade::item($item->item_pedido_quantidade) }}
                </span>

                <div class="min-w-0 flex-1">
                    <span class="text-[13px] font-semibold uppercase leading-tight text-gray-950 dark:text-white">
                        <x-item-nome :item="$item" />
                        @if ($item->item_pedido_origem_id)
                            <span title="Oferta de promoção adicional">🎁</span>
                        @endif
                    </span>

                    @if ($item->item_pedido_producao_status)
                        <x-cozinha.status-chip
                            class="ml-1 align-middle"
                            :rotulo="$item->item_pedido_producao_status->getLabel()"
                            :cor="$item->item_pedido_producao_status->getColor()"
                        />
                    @endif

                    @foreach ($item->adicionaisItemPedido as $adicional)
                        <div class="text-xs text-gray-500 dark:text-gray-400">
                            + {{ (int) $adicional->aip_quantidade }} {{ $adicional->adicional?->adicional_nome }}
                        </div>
                    @endforeach

                    @if ($item->item_pedido_observacao)
                        <div class="text-xs font-medium text-amber-700 dark:text-amber-400">
                            OBS: {{ $item->item_pedido_observacao }}
                        </div>
                    @endif
                </div>

                <span class="shrink-0 text-xs font-semibold text-gray-500 tabular-nums dark:text-gray-400">
                    {{ Number::currency((float) $item->item_pedido_valor, 'BRL', 'pt_BR') }}
                </span>
            </li>
        @endforeach
    </ul>

    @if ($jaPago)
        <div class="flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-success-700 dark:text-success-400">
            <x-heroicon-m-check-badge class="h-4 w-4 shrink-0" />
            Já pago &middot; venda #{{ $pedido->pedido_venda_id }}
        </div>
    @elseif ($externo)
        <div class="flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold text-success-700 dark:text-success-400">
            <x-heroicon-m-check-badge class="h-4 w-4 shrink-0" />
            Pago no app
            @if ($externo->metodo_pagamento)
                &middot; {{ $externo->metodo_pagamento }}
            @endif
        </div>
    @endif
    </div>{{-- fim da área clicável --}}

    {{-- Ações. Alvos de toque generosos: esta tela roda em tablet no balcão.
         Só a ação primária fica solta; o resto vai no menu ⋮ — menos risco de
         toque errado no tablet, e evita o ActionGroup nativo do Filament
         (no 4.12.6 ele não propaga ->arguments() pro wire:click de cada item:
         cada botão do grupo resolveria a Action sem o argumento `pedido`). --}}
    <div class="flex items-stretch gap-1 border-t border-gray-100 p-2 dark:border-white/5">
        <div x-data="{ open: false }" class="relative shrink-0">
            <button
                type="button"
                x-on:click="open = !open"
                x-on:click.outside="open = false"
                class="flex h-11 w-11 items-center justify-center rounded-lg text-gray-500 ring-1 ring-gray-200 transition hover:bg-gray-50 dark:text-gray-400 dark:ring-white/10 dark:hover:bg-white/5"
                title="Mais ações"
            >
                <x-heroicon-o-ellipsis-vertical class="h-5 w-5" />
            </button>

            <div
                x-show="open"
                x-cloak
                x-transition
                class="absolute left-0 bottom-full z-10 mb-1 w-48 rounded-lg border border-gray-200 bg-white py-1 shadow-lg dark:border-white/10 dark:bg-gray-800"
            >
                <button
                    type="button"
                    wire:click="mountAction('verDetalhes', { pedido: {{ $pedido->id }} })"
                    x-on:click="open = false"
                    class="block w-full px-3 py-2 text-left text-xs text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/5"
                >
                    Ver detalhes
                </button>

                <a
                    href="{{ $pedido->linkImpressao() }}"
                    target="_blank"
                    x-on:click="open = false"
                    class="block w-full px-3 py-2 text-left text-xs text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/5"
                >
                    Imprimir pedido
                </a>

                {{-- O link de acompanhamento é do cardápio: o cliente do app acompanha pelo app. --}}
                @unless ($externo)
                    <button
                        type="button"
                        x-on:click="open = false; {{ PedidoStatusActions::jsCopiarLink($pedido->linkAcompanhamento()) }}"
                        class="block w-full px-3 py-2 text-left text-xs text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/5"
                    >
                        Copiar link de acompanhamento
                    </button>
                @endunless

                <a
                    href="{{ \App\Filament\Pages\AtenderPedido::getUrl(['pedido' => $pedido->id]) }}"
                    x-on:click="open = false"
                    class="block w-full px-3 py-2 text-left text-xs text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/5"
                >
                    Abrir no atendimento
                </a>

                @if ($podeVerProducao)
                    <button
                        type="button"
                        wire:click="mountAction('verProducao', { pedido: {{ $pedido->id }} })"
                        x-on:click="open = false"
                        class="block w-full px-3 py-2 text-left text-xs text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/5"
                    >
                        Ver produção
                    </button>
                @endif

                @if ($podePriorizar)
                    <button
                        type="button"
                        wire:click="mountAction('priorizar', { pedido: {{ $pedido->id }} })"
                        x-on:click="open = false"
                        class="block w-full px-3 py-2 text-left text-xs text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/5"
                    >
                        Priorizar na cozinha
                    </button>
                @endif

                @if ($podeLiberar)
                    <button
                        type="button"
                        wire:click="mountAction('liberarProducao', { pedido: {{ $pedido->id }} })"
                        x-on:click="open = false"
                        class="block w-full px-3 py-2 text-left text-xs text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/5"
                    >
                        Liberar produção agora
                    </button>
                @endif

                @if ($podeLinkEntrega)
                    <button
                        type="button"
                        wire:click="mountAction('linkEntrega', { pedido: {{ $pedido->id }} })"
                        x-on:click="open = false"
                        class="block w-full px-3 py-2 text-left text-xs text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/5"
                    >
                        Link de entrega
                    </button>
                @endif

                @if ($podeTrocarEntregador)
                    <button
                        type="button"
                        wire:click="mountAction('trocarEntregador', { pedido: {{ $pedido->id }} })"
                        x-on:click="open = false"
                        class="block w-full px-3 py-2 text-left text-xs text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/5"
                    >
                        Trocar entregador
                    </button>
                @endif

                @if ($podeCancelar)
                    <button
                        type="button"
                        wire:click="mountAction('{{ $acaoCancelar }}', { pedido: {{ $pedido->id }} })"
                        x-on:click="open = false"
                        class="block w-full px-3 py-2 text-left text-xs text-danger-600 hover:bg-danger-50 dark:text-danger-400 dark:hover:bg-danger-500/10"
                    >
                        {{ $acaoCancelar === 'rejeitar' ? ($externo ? 'Recusar pedido' : 'Rejeitar pedido') : 'Cancelar pedido' }}
                    </button>
                @endif
            </div>
        </div>

        @if ($acaoPrimaria)
            {{--
                wire:target COM os argumentos: sem eles o spinner acenderia em
                todos os cards da coluna. É cosmético, de todo modo — a garantia
                contra transição dupla é o lockForUpdate do PedidoStatusService.
            --}}
            <button
                type="button"
                wire:click="mountAction('{{ $acaoPrimaria }}', { pedido: {{ $pedido->id }} })"
                wire:target="mountAction('{{ $acaoPrimaria }}', { pedido: {{ $pedido->id }} })"
                wire:loading.attr="disabled"
                wire:loading.class="opacity-50 cursor-wait"
                class="flex h-11 flex-1 items-center justify-center gap-1.5 rounded-lg bg-primary-600 px-3 text-sm font-semibold text-white transition hover:bg-primary-500 disabled:opacity-50"
            >
                {{ $rotuloPrimario }}
                <x-filament::icon :icon="$iconePrimario ?? 'heroicon-m-arrow-right'" class="h-4 w-4" />
            </button>
        @endif
    </div>
</div>

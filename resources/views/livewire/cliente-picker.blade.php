{{-- Espelha os campos no clienteData da página pai a cada digitação, só no
     navegador (sem requisição). O evento pedido-cliente-atualizado só chega
     depois da resposta deste componente: editar o endereço e clicar direto em
     "Salvar" mandava o save() da página com o endereço antigo. --}}
<div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-white/10 p-4 space-y-3"
    x-data="{
        campos: @js(\App\Livewire\ClientePicker::CAMPOS_DO_PEDIDO),
        ultimo: null,
        espelharNoPai(dados) {
            const json = JSON.stringify(dados);
            const mudou = this.ultimo !== null && json !== this.ultimo;
            this.ultimo = json;

            if (! mudou) {
                return;
            }

            let pai = null;
            try { pai = this.$wire.$parent; } catch (e) { return; }

            const atual = pai?.$get('clienteData', false);
            if (atual !== undefined && atual !== null) {
                pai.$set('clienteData', { ...atual, ...dados }, false);
            }
        },
    }"
    x-effect="espelharNoPai(Object.fromEntries(campos.map((campo) => [campo, $wire[campo]])))">
    <div class="flex items-center justify-between">
        <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-200">Cliente</h3>
        <button type="button" wire:click="$set('buscaModalAberta', true)"
            class="text-xs font-medium text-primary-600 hover:text-primary-700 dark:text-primary-400">
            Buscar cliente
        </button>
    </div>

    <label class="flex items-center gap-2 text-xs text-gray-600 dark:text-gray-300">
        <input type="checkbox" wire:model.live="semCliente"
            class="h-4 w-4 rounded border-gray-300 dark:border-white/20 dark:bg-gray-900 text-primary-600 focus:ring-primary-500">
        Pedido sem cliente cadastrado
    </label>

    <div class="space-y-2 {{ $semCliente ? 'opacity-40 pointer-events-none' : '' }}">
        <div class="relative">
            <input type="tel" wire:model.live.debounce.500ms="celular" placeholder="(11) 99999-9999"
                x-mask:dynamic="{{ \App\Support\Telefone::MASCARA_ALPINE }}"
                class="w-full px-3 py-2 text-sm border border-gray-300 dark:border-white/10 rounded-lg bg-white dark:bg-gray-900 text-gray-700 dark:text-gray-200 placeholder-gray-400 dark:placeholder-gray-500 focus:outline-none focus:ring-2 focus:ring-primary-500">
            @if ($clienteEncontrado)
                <span class="absolute right-2 top-1/2 -translate-y-1/2 text-emerald-500" title="Cliente encontrado">
                    <x-heroicon-o-check-circle class="h-5 w-5" />
                </span>
            @endif
        </div>

        <input type="text" wire:model.blur="nome" placeholder="Nome do cliente"
            class="w-full px-3 py-2 text-sm border border-gray-300 dark:border-white/10 rounded-lg bg-white dark:bg-gray-900 text-gray-700 dark:text-gray-200 placeholder-gray-400 dark:placeholder-gray-500 focus:outline-none focus:ring-2 focus:ring-primary-500">

        {{-- Abre sozinho quando a opção de entrega escolhida exige endereço
             (evento do EntregaPagamentoPicker); nunca fecha sozinho, para não
             esconder o que o atendente já digitou. --}}
        {{-- Invólucro com x-data constante (as props nunca mudam depois do mount): decide se o bloco
             aparece. Só o Atender Pedido o esconde sem entrega; o garçom (entrega) o mantém aberto. --}}
        <div x-data="{ exige: {{ $requerEndereco ? 'true' : 'false' }} }"
            x-on:pedido-entrega-pagamento-atualizado.window="exige = !! $event.detail.dados?.requerEndereco"
            x-show="{{ $enderecoSomenteComEntrega ? 'exige' : 'true' }}" x-cloak>
        <div x-data="{ open: {{ $enderecoRua || $enderecoBairro || $enderecoEntrega || $requerEndereco ? 'true' : 'false' }} }"
            x-on:pedido-entrega-pagamento-atualizado.window="if ($event.detail.dados?.requerEndereco) open = true">
            <button type="button" x-on:click="open = !open"
                class="text-xs font-medium text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-200">
                <span x-show="!open">+ Endereço de entrega</span>
                <span x-show="open">- Endereço de entrega</span>
            </button>

            @if ($enderecoEntrega !== null)
                {{-- Pedido em edição: o endereço é o gravado no pedido, não o do
                     cadastro (ver AtenderPedido::mount()). --}}
                <div x-show="open" x-cloak class="mt-2 space-y-1">
                    <textarea wire:model.blur="enderecoEntrega" rows="2" placeholder="Rua, número, bairro, referência..."
                        class="w-full px-2 py-1.5 text-xs border border-gray-300 dark:border-white/10 rounded-lg bg-white dark:bg-gray-900 text-gray-700 dark:text-gray-200 placeholder-gray-400 dark:placeholder-gray-500 focus:outline-none focus:ring-2 focus:ring-primary-500"></textarea>
                    <p class="text-[11px] text-gray-500 dark:text-gray-400">Endereço gravado neste pedido. Alterar o cadastro do cliente não muda este endereço.</p>
                    @if ($this->enderecoDoCadastro && trim($this->enderecoDoCadastro) !== trim($enderecoEntrega))
                        <div class="flex items-start justify-between gap-2 rounded-lg bg-amber-50 dark:bg-amber-500/10 px-2 py-1.5">
                            <p class="text-[11px] text-amber-700 dark:text-amber-300">Cadastro do cliente: {{ $this->enderecoDoCadastro }}</p>
                            <button type="button" wire:click="usarEnderecoDoCadastro"
                                class="shrink-0 text-[11px] font-medium text-primary-600 hover:text-primary-700 dark:text-primary-400">
                                Usar este
                            </button>
                        </div>
                    @endif
                </div>
            @else
                <div x-show="open" x-cloak class="mt-2 grid grid-cols-6 gap-2">
                    <div class="col-span-2">
                        <input type="text" wire:model.blur="enderecoCep" wire:change="buscarPorCep" placeholder="CEP"
                            x-mask="99999-999"
                            class="w-full px-2 py-1.5 text-xs border border-gray-300 dark:border-white/10 rounded-lg bg-white dark:bg-gray-900 text-gray-700 dark:text-gray-200 focus:outline-none focus:ring-2 focus:ring-primary-500">
                        @if ($cepNaoEncontrado)
                            <p class="text-[11px] text-amber-600 dark:text-amber-400 mt-0.5">CEP não encontrado — preencha manualmente.</p>
                        @endif
                    </div>
                    <div class="col-span-4">
                        <input type="text" wire:model.blur="enderecoRua" placeholder="Rua"
                            class="w-full px-2 py-1.5 text-xs border border-gray-300 dark:border-white/10 rounded-lg bg-white dark:bg-gray-900 text-gray-700 dark:text-gray-200 focus:outline-none focus:ring-2 focus:ring-primary-500">
                    </div>
                    <div class="col-span-2">
                        <input type="text" wire:model.blur="enderecoNumero" placeholder="Número"
                            class="w-full px-2 py-1.5 text-xs border border-gray-300 dark:border-white/10 rounded-lg bg-white dark:bg-gray-900 text-gray-700 dark:text-gray-200 focus:outline-none focus:ring-2 focus:ring-primary-500">
                    </div>
                    <div class="col-span-4">
                        <input type="text" wire:model.blur="enderecoBairro" placeholder="Bairro"
                            class="w-full px-2 py-1.5 text-xs border border-gray-300 dark:border-white/10 rounded-lg bg-white dark:bg-gray-900 text-gray-700 dark:text-gray-200 focus:outline-none focus:ring-2 focus:ring-primary-500">
                    </div>
                    <div class="col-span-4">
                        <input type="text" wire:model.blur="enderecoCidade" placeholder="Cidade"
                            class="w-full px-2 py-1.5 text-xs border border-gray-300 dark:border-white/10 rounded-lg bg-white dark:bg-gray-900 text-gray-700 dark:text-gray-200 focus:outline-none focus:ring-2 focus:ring-primary-500">
                    </div>
                    <div class="col-span-2">
                        <input type="text" wire:model.blur="enderecoUf" placeholder="UF" maxlength="2"
                            class="w-full px-2 py-1.5 text-xs border border-gray-300 dark:border-white/10 rounded-lg bg-white dark:bg-gray-900 text-gray-700 dark:text-gray-200 focus:outline-none focus:ring-2 focus:ring-primary-500 uppercase">
                    </div>
                </div>
            @endif
        </div>
        </div>
    </div>

    {{-- No body: dentro da coluna lateral (sticky) o modal ficava atrás dos botões "+" do cardápio. --}}
    @if ($buscaModalAberta)
        @teleport('body')
        <div class="fixed inset-0 z-50 flex items-end sm:items-center justify-center bg-black/70 backdrop-blur-sm p-4"
            x-trap.noscroll="true" wire:click.self="$set('buscaModalAberta', false)">
            <div class="w-full sm:max-w-md bg-white dark:bg-gray-800 rounded-t-2xl sm:rounded-2xl p-4 space-y-3">
                <div class="flex items-center justify-between">
                    <h4 class="text-sm font-semibold text-gray-700 dark:text-gray-200">Buscar cliente</h4>
                    <button type="button" wire:click="$set('buscaModalAberta', false)" class="text-gray-400 hover:text-gray-600 dark:hover:text-gray-200">
                        <x-heroicon-o-x-mark class="h-5 w-5" />
                    </button>
                </div>

                <input type="text" wire:model.live.debounce.300ms="buscaQuery" placeholder="Nome ou telefone..."
                    class="w-full px-3 py-2 text-sm border border-gray-300 dark:border-white/10 rounded-lg bg-white dark:bg-gray-900 text-gray-700 dark:text-gray-200 focus:outline-none focus:ring-2 focus:ring-primary-500">

                <div class="max-h-64 overflow-y-auto divide-y divide-gray-100 dark:divide-white/10">
                    @forelse ($this->resultadosBusca as $resultado)
                        <button type="button" wire:click="selecionarDaBusca({{ $resultado->id }})"
                            class="w-full text-left px-2 py-2 hover:bg-gray-50 dark:hover:bg-white/5 rounded-lg">
                            <p class="text-sm font-medium text-gray-700 dark:text-gray-200">{{ $resultado->cliente_nome }}</p>
                            <p class="text-xs text-gray-400">{{ \App\Support\Telefone::formatar($resultado->cliente_celular) ?? 'sem telefone' }}</p>
                        </button>
                    @empty
                        <p class="text-xs text-gray-400 py-4 text-center">Nenhum resultado.</p>
                    @endforelse
                </div>
            </div>
        </div>
        @endteleport
    @endif
</div>

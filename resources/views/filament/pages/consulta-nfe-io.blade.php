<x-filament-panels::page>
    @php
        $resultado = $this->resultado;
        $rotulos = \App\Filament\Resources\Vendas\Tables\VendasTable::ROTULOS_NFE;
        $brl = fn (?float $valor): string => $valor === null ? '—' : 'R$ '.number_format($valor, 2, ',', '.');
        $cor = fn (?string $status): string => match ($status) {
            'Issued' => 'success',
            'Error', 'IssueDenied', 'Failed', 'IssueFailed' => 'danger',
            'Cancelled' => 'gray',
            default => 'warning',
        };
    @endphp

    <div class="flex flex-wrap items-end gap-4">
        <label class="text-sm text-gray-700 dark:text-gray-300">
            Situação
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="situacao">
                    <option value="">Todas</option>
                    @foreach (\App\Filament\Pages\ConsultaNfeIo::SITUACOES as $valor => $nome)
                        <option value="{{ $valor }}">{{ $nome }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </label>
        <label class="text-sm text-gray-700 dark:text-gray-300">
            Número
            <x-filament::input.wrapper>
                <x-filament::input type="text" inputmode="numeric" placeholder="ex.: 32906" wire:model.live.debounce.600ms="numero" />
            </x-filament::input.wrapper>
        </label>
        <div class="ml-auto flex items-center gap-2">
            <x-filament::button color="gray" icon="heroicon-o-arrow-path" wire:click="atualizar">Atualizar</x-filament::button>
        </div>
    </div>

    @if ($resultado['erro'])
        <div class="rounded-xl bg-danger-50 p-4 text-sm text-danger-700 ring-1 ring-danger-200 dark:bg-danger-500/10 dark:text-danger-400 dark:ring-danger-500/20">
            {{ $resultado['erro'] }}
        </div>
    @endif

    <div class="overflow-x-auto rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10" wire:loading.class="opacity-60">
        <table class="w-full text-sm">
            <thead class="bg-gray-50 text-left text-xs font-medium text-gray-500 dark:bg-white/5 dark:text-gray-400">
                <tr>
                    <th class="px-3 py-2">Nº</th>
                    <th class="px-3 py-2">Situação na NFe.io</th>
                    <th class="px-3 py-2">Criada em</th>
                    <th class="px-3 py-2 text-right">Valor</th>
                    <th class="px-3 py-2">Chave de acesso</th>
                    <th class="px-3 py-2">Venda</th>
                    <th class="px-3 py-2">Registro aqui</th>
                    <th class="px-3 py-2">SEFAZ</th>
                    <th class="px-3 py-2"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                @forelse ($resultado['notas'] as $nota)
                    @php($sefaz = $nota['chave'] ? ($this->situacoesSefaz[$nota['chave']] ?? null) : null)
                    <tr wire:key="nota-{{ $nota['id'] }}">
                        <td class="px-3 py-2 font-semibold whitespace-nowrap">{{ $nota['numero'] }}<span class="text-xs font-normal text-gray-400"> / {{ $nota['serie'] }}</span></td>
                        <td class="px-3 py-2"><x-filament::badge :color="$cor($nota['status'])">{{ $rotulos[$nota['status']] ?? $nota['status'] }}</x-filament::badge></td>
                        <td class="px-3 py-2 whitespace-nowrap">{{ $nota['criada_em']?->format('d/m/Y H:i:s') ?? '—' }}</td>
                        <td class="px-3 py-2 text-right whitespace-nowrap">{{ $brl($nota['valor']) }}</td>
                        <td class="px-3 py-2 font-mono text-xs break-all">{{ $nota['chave'] ?? '—' }}</td>
                        <td class="px-3 py-2">{{ $nota['venda_id'] ? '#'.$nota['venda_id'] : '—' }}</td>
                        <td class="px-3 py-2 text-xs">
                            @if ($nota['divergencia'])
                                <span class="text-warning-600 dark:text-warning-400">{{ $nota['divergencia'] }}</span>
                            @else
                                <span class="text-gray-400">Igual</span>
                            @endif
                        </td>
                        <td class="px-3 py-2 text-xs">
                            @if ($sefaz === null)
                                @if ($nota['chave'])
                                    <x-filament::link tag="button" size="sm" wire:click="consultarSefaz('{{ $nota['chave'] }}')">Consultar</x-filament::link>
                                @else
                                    —
                                @endif
                            @elseif (isset($sefaz['erro']))
                                <span class="text-danger-600">{{ \Illuminate\Support\Str::limit($sefaz['erro'], 80) }}</span>
                            @else
                                <span @class(['font-medium', 'text-success-600' => in_array($sefaz['cstat'], ['100', '150'], true), 'text-gray-600 dark:text-gray-300' => ! in_array($sefaz['cstat'], ['100', '150'], true)])>
                                    {{ $sefaz['cstat'] }} {{ $sefaz['motivo'] }}
                                </span>
                                @if ($sefaz['protocolo'])
                                    <span class="block text-gray-400">prot. {{ $sefaz['protocolo'] }}</span>
                                @endif
                            @endif
                        </td>
                        <td class="px-3 py-2 text-right whitespace-nowrap">
                            @if ($nota['status'] === 'Issued' && $nota['id'])
                                <x-filament::link :href="route('venda.imprimir_NFE', ['id_nfe' => $nota['id']])" target="_blank" size="sm" icon="heroicon-o-document-arrow-down">DANFE</x-filament::link>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="9" class="px-3 py-6 text-center text-gray-500">Nenhuma NFC-e encontrada na NFe.io.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="flex items-center justify-between text-sm text-gray-500">
        <span>Página {{ $this->numeroDaPagina() }} · {{ count($resultado['notas']) }} nota(s), da mais recente para a mais antiga</span>
        <div class="flex gap-2">
            <x-filament::button size="sm" color="gray" icon="heroicon-o-chevron-left" wire:click="paginaAnterior" :disabled="$this->paginasAnteriores === []">Anterior</x-filament::button>
            <x-filament::button size="sm" color="gray" icon="heroicon-o-chevron-right" icon-position="after" wire:click="proximaPagina" :disabled="! $resultado['ha_mais']">Próxima</x-filament::button>
        </div>
    </div>
</x-filament-panels::page>

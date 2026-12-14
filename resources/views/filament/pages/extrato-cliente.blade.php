<x-filament-panels::page>
    @php
        $brl = fn (float $valor): string => 'R$ '.number_format($valor, 2, ',', '.');
        $extrato = $this->extrato;
    @endphp

    <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
        {{ $this->form }}
    </div>

    @if ($extrato === null)
        <div class="rounded-xl bg-white p-10 text-center text-sm text-gray-400 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:text-gray-500 dark:ring-white/10">
            Escolha um cliente para ver o extrato.
        </div>
    @else
        @php
            $totais = $extrato->totais();
            $movimentos = $extrato->movimentos();
            $temHaver = $extrato->temHaver();
            $totaisHaver = $temHaver ? $extrato->totaisHaver() : null;
        @endphp

        <div @class(['grid grid-cols-2 gap-4', 'lg:grid-cols-5' => $temHaver, 'lg:grid-cols-4' => ! $temHaver])>
            @foreach (array_filter([
                ['Saldo anterior', $brl($totais['saldo_anterior']), null],
                ['Compras a prazo', $brl($totais['debitos']), 'text-danger-600 dark:text-danger-400'],
                ['Pagamentos', $brl($totais['creditos']), 'text-success-600 dark:text-success-400'],
                ['Saldo no fim do período', $brl($totais['saldo_final']), null],
                $temHaver ? ['Crédito EM HAVER', $brl($totaisHaver['saldo_final']), 'text-success-600 dark:text-success-400'] : null,
            ]) as [$rotulo, $valor, $cor])
                <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                    <p class="text-xs font-medium text-gray-500 dark:text-gray-400">{{ $rotulo }}</p>
                    <p @class(['mt-1 text-xl font-semibold', $cor ?? 'text-gray-950 dark:text-white'])>{{ $valor }}</p>
                </div>
            @endforeach
        </div>

        <div class="overflow-x-auto rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-gray-200 text-left text-xs font-medium uppercase tracking-wide text-gray-500 dark:border-white/10 dark:text-gray-400">
                        <th class="px-4 py-2">Data</th>
                        <th class="px-4 py-2">Descrição</th>
                        <th class="px-4 py-2 text-right">Compra</th>
                        <th class="px-4 py-2 text-right">Pagamento</th>
                        <th class="px-4 py-2 text-right">Saldo</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                    <tr class="bg-gray-50 dark:bg-white/5">
                        <td class="px-4 py-2 text-gray-500 dark:text-gray-400" colspan="4">Saldo anterior</td>
                        <td class="px-4 py-2 text-right font-semibold text-gray-950 dark:text-white">{{ $brl($totais['saldo_anterior']) }}</td>
                    </tr>
                    @forelse ($movimentos as $movimento)
                        <tr wire:key="movimento-{{ $movimento['tipo'] }}-{{ $loop->index }}">
                            <td class="whitespace-nowrap px-4 py-2 text-gray-600 dark:text-gray-300">
                                {{ $movimento['tipo'] === 'debito' ? $movimento['data']->format('d/m/Y H:i') : $movimento['data']->format('d/m/Y') }}
                            </td>
                            <td class="px-4 py-2">
                                <span class="font-medium text-gray-950 dark:text-white">{{ $movimento['descricao'] }}</span>
                                @if ($movimento['detalhe'])
                                    <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $movimento['detalhe'] }}</span>
                                @endif
                            </td>
                            <td class="whitespace-nowrap px-4 py-2 text-right text-danger-600 dark:text-danger-400">
                                {{ $movimento['debito'] > 0 ? $brl($movimento['debito']) : '' }}
                            </td>
                            <td class="whitespace-nowrap px-4 py-2 text-right text-success-600 dark:text-success-400">
                                {{ $movimento['credito'] > 0 ? $brl($movimento['credito']) : '' }}
                            </td>
                            <td class="whitespace-nowrap px-4 py-2 text-right font-semibold text-gray-950 dark:text-white">{{ $brl($movimento['saldo']) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td class="px-4 py-8 text-center text-gray-400 dark:text-gray-500" colspan="5">Nenhuma compra a prazo nem pagamento no período.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($temHaver)
            <div class="overflow-x-auto rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <div class="border-b border-gray-200 px-4 py-3 dark:border-white/10">
                    <h3 class="text-sm font-semibold text-gray-950 dark:text-white">Crédito EM HAVER</h3>
                    <p class="text-xs text-gray-500 dark:text-gray-400">Dinheiro que o cliente já deixou com a casa para consumir depois. Saldo à parte: não abate o fiado.</p>
                </div>
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-gray-200 text-left text-xs font-medium uppercase tracking-wide text-gray-500 dark:border-white/10 dark:text-gray-400">
                            <th class="px-4 py-2">Data</th>
                            <th class="px-4 py-2">Movimento</th>
                            <th class="px-4 py-2 text-right">Entrada</th>
                            <th class="px-4 py-2 text-right">Uso</th>
                            <th class="px-4 py-2 text-right">Saldo</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                        <tr class="bg-gray-50 dark:bg-white/5">
                            <td class="px-4 py-2 text-gray-500 dark:text-gray-400" colspan="4">Saldo anterior</td>
                            <td class="px-4 py-2 text-right font-semibold text-gray-950 dark:text-white">{{ $brl($totaisHaver['saldo_anterior']) }}</td>
                        </tr>
                        @forelse ($extrato->movimentosHaver() as $movimento)
                            <tr wire:key="haver-{{ $loop->index }}">
                                <td class="whitespace-nowrap px-4 py-2 text-gray-600 dark:text-gray-300">{{ $movimento['data']->format('d/m/Y H:i') }}</td>
                                <td class="px-4 py-2">
                                    <span class="font-medium text-gray-950 dark:text-white">{{ $movimento['descricao'] }}</span>
                                    @if ($movimento['detalhe'])
                                        <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $movimento['detalhe'] }}</span>
                                    @endif
                                </td>
                                <td class="whitespace-nowrap px-4 py-2 text-right text-success-600 dark:text-success-400">{{ $movimento['valor'] > 0 ? $brl($movimento['valor']) : '' }}</td>
                                <td class="whitespace-nowrap px-4 py-2 text-right text-danger-600 dark:text-danger-400">{{ $movimento['valor'] < 0 ? $brl(-$movimento['valor']) : '' }}</td>
                                <td class="whitespace-nowrap px-4 py-2 text-right font-semibold text-gray-950 dark:text-white">{{ $brl($movimento['saldo']) }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td class="px-4 py-6 text-center text-gray-400 dark:text-gray-500" colspan="5">Nenhum movimento EM HAVER no período.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @endif

        <p class="text-xs text-gray-400 dark:text-gray-500">
            Compra a prazo = título a receber do cliente (venda fiado ou lançado no Financeiro), na data da venda. Pagamento = recebimento registrado no título. Títulos cancelados e pagamentos estornados não aparecem.
        </p>
    @endif
</x-filament-panels::page>

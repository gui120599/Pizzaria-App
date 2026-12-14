<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="icon" type="image/png" href="{{ asset('favicon.png') }}">
    <title>Extrato — {{ $cliente->cliente_nome }}</title>

    @vite(['resources/css/app.css'])

    <style>
        @media print {
            @page { size: A4; margin: 1.5cm; }
            .no-print { display: none !important; }
            .card, tr { break-inside: avoid; }
        }
    </style>
</head>

@php
    $brl = fn (float $valor): string => 'R$ '.number_format($valor, 2, ',', '.');
@endphp

<body class="bg-gray-100 text-gray-800 text-xs">
    <button onclick="window.print()"
        class="no-print fixed top-4 right-4 z-50 flex items-center gap-2 rounded-lg bg-gray-900 px-4 py-2 text-sm font-semibold text-white shadow-lg hover:bg-gray-700">
        Imprimir
    </button>

    <div class="mx-auto max-w-4xl bg-white p-8 shadow print:shadow-none print:p-0">
        <div class="flex items-center justify-between border-b-2 border-gray-800 pb-3 mb-6">
            <div class="flex items-center gap-4">
                <img src="{{ asset('img/Logo Pizzaria login.png') }}" alt="Logo" class="h-14">
                <div>
                    <h1 class="text-base font-bold">Extrato do Cliente</h1>
                    <p class="text-gray-600">Compras a prazo e pagamentos — {{ $extrato->periodo() }}</p>
                </div>
            </div>
            <div class="text-right text-gray-600">
                <p>Emitido em {{ $geradoEm->format('d/m/Y H:i') }}</p>
                <p>por {{ $geradoPor }}</p>
            </div>
        </div>

        <div class="mb-4">
            <h2 class="text-sm font-bold">{{ $cliente->cliente_nome }}</h2>
            <p class="text-gray-500">
                {{ collect([
                    $cliente->cliente_celular,
                    $cliente->cliente_cpf ?? $cliente->cliente_cnpj,
                    $cliente->cliente_limite_credito !== null ? 'limite '.$brl((float) $cliente->cliente_limite_credito) : null,
                ])->filter()->implode(' · ') }}
            </p>
        </div>

        <div @class(['mb-6 grid gap-3', 'grid-cols-5' => $totaisHaver, 'grid-cols-4' => ! $totaisHaver])>
            @foreach (array_filter([
                ['Saldo anterior', $totais['saldo_anterior']],
                ['Compras a prazo', $totais['debitos']],
                ['Pagamentos', $totais['creditos']],
                ['Saldo no fim do período', $totais['saldo_final']],
                $totaisHaver ? ['Crédito EM HAVER', $totaisHaver['saldo_final']] : null,
            ]) as [$rotulo, $valor])
                <div class="card border border-gray-300 rounded-md p-3">
                    <p class="text-[10px] uppercase text-gray-500">{{ $rotulo }}</p>
                    <p class="text-base font-bold">{{ $brl($valor) }}</p>
                </div>
            @endforeach
        </div>

        <table class="w-full border-collapse">
            <thead>
                <tr class="bg-gray-100">
                    <th class="border p-1 text-left w-28">Data</th>
                    <th class="border p-1 text-left">Descrição</th>
                    <th class="border p-1 text-right w-24">Compra</th>
                    <th class="border p-1 text-right w-24">Pagamento</th>
                    <th class="border p-1 text-right w-24">Saldo</th>
                </tr>
            </thead>
            <tbody>
                <tr class="bg-gray-50">
                    <td class="border p-1 text-gray-600" colspan="4">Saldo anterior</td>
                    <td class="border p-1 text-right font-semibold">{{ $brl($totais['saldo_anterior']) }}</td>
                </tr>
                @forelse ($movimentos as $movimento)
                    <tr>
                        <td class="border p-1 whitespace-nowrap">
                            {{ $movimento['tipo'] === 'debito' ? $movimento['data']->format('d/m/Y H:i') : $movimento['data']->format('d/m/Y') }}
                        </td>
                        <td class="border p-1">
                            <span class="font-semibold">{{ $movimento['descricao'] }}</span>
                            @if ($movimento['detalhe'])
                                <span class="text-gray-600">· {{ $movimento['detalhe'] }}</span>
                            @endif
                        </td>
                        <td class="border p-1 text-right">{{ $movimento['debito'] > 0 ? $brl($movimento['debito']) : '' }}</td>
                        <td class="border p-1 text-right">{{ $movimento['credito'] > 0 ? $brl($movimento['credito']) : '' }}</td>
                        <td class="border p-1 text-right font-semibold">{{ $brl($movimento['saldo']) }}</td>
                    </tr>
                @empty
                    <tr>
                        <td class="border p-4 text-center italic" colspan="5">Nenhuma compra a prazo nem pagamento no período.</td>
                    </tr>
                @endforelse
                <tr class="bg-gray-100 font-bold">
                    <td class="border p-1" colspan="2">Totais do período</td>
                    <td class="border p-1 text-right">{{ $brl($totais['debitos']) }}</td>
                    <td class="border p-1 text-right">{{ $brl($totais['creditos']) }}</td>
                    <td class="border p-1 text-right">{{ $brl($totais['saldo_final']) }}</td>
                </tr>
            </tbody>
        </table>

        @if ($totaisHaver)
            <h3 class="mt-6 mb-1 text-sm font-bold">Crédito EM HAVER</h3>
            <p class="mb-2 text-gray-500">Dinheiro que o cliente já deixou com a casa para consumir depois. Saldo à parte: não abate o fiado.</p>
            <table class="w-full border-collapse">
                <thead>
                    <tr class="bg-gray-100">
                        <th class="border p-1 text-left w-28">Data</th>
                        <th class="border p-1 text-left">Movimento</th>
                        <th class="border p-1 text-right w-24">Entrada</th>
                        <th class="border p-1 text-right w-24">Uso</th>
                        <th class="border p-1 text-right w-24">Saldo</th>
                    </tr>
                </thead>
                <tbody>
                    <tr class="bg-gray-50">
                        <td class="border p-1 text-gray-600" colspan="4">Saldo anterior</td>
                        <td class="border p-1 text-right font-semibold">{{ $brl($totaisHaver['saldo_anterior']) }}</td>
                    </tr>
                    @forelse ($movimentosHaver as $movimento)
                        <tr>
                            <td class="border p-1 whitespace-nowrap">{{ $movimento['data']->format('d/m/Y H:i') }}</td>
                            <td class="border p-1">
                                <span class="font-semibold">{{ $movimento['descricao'] }}</span>
                                @if ($movimento['detalhe'])
                                    <span class="text-gray-600">· {{ $movimento['detalhe'] }}</span>
                                @endif
                            </td>
                            <td class="border p-1 text-right">{{ $movimento['valor'] > 0 ? $brl($movimento['valor']) : '' }}</td>
                            <td class="border p-1 text-right">{{ $movimento['valor'] < 0 ? $brl(-$movimento['valor']) : '' }}</td>
                            <td class="border p-1 text-right font-semibold">{{ $brl($movimento['saldo']) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td class="border p-4 text-center italic" colspan="5">Nenhum movimento EM HAVER no período.</td>
                        </tr>
                    @endforelse
                    <tr class="bg-gray-100 font-bold">
                        <td class="border p-1" colspan="2">Totais do período</td>
                        <td class="border p-1 text-right">{{ $brl($totaisHaver['creditos']) }}</td>
                        <td class="border p-1 text-right">{{ $brl($totaisHaver['debitos']) }}</td>
                        <td class="border p-1 text-right">{{ $brl($totaisHaver['saldo_final']) }}</td>
                    </tr>
                </tbody>
            </table>
        @endif

        <p class="mt-4 text-[10px] text-gray-500">
            Compra a prazo = título a receber do cliente (venda fiado ou lançado no Financeiro), na data da venda. Pagamento = recebimento registrado no título. Títulos cancelados e pagamentos estornados não aparecem.
        </p>
    </div>
</body>

</html>

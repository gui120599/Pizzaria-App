@php
    use App\Enums\Ponto\PeriodicidadeRepasse;
    use App\Services\Ponto\EspelhoPontoService;

    $h = fn (?int $minutos): string => EspelhoPontoService::horas((int) $minutos);
    $cnpj = preg_replace('/^(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})$/', '$1.$2.$3/$4-$5', preg_replace('/\D/', '', (string) $empresa?->empresa_cnpj));
    $endereco = collect([
        $empresa?->enderecoRetirada(),
        collect([$empresa?->empresa_endereco_cidade_id_ibge, $empresa?->empresa_endereco_uf_estado])->filter()->implode(' - '),
    ])->filter()->implode(' – ');
    $competencia = $periodo->periodicidade === PeriodicidadeRepasse::Mensal
        ? $periodo->data_inicio->translatedFormat('F/Y')
        : $periodo->rotulo();
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="icon" type="image/png" href="{{ asset('favicon.png') }}">
    <title>Folha de ponto — {{ $periodo->rotulo() }}</title>

    @vite(['resources/css/app.css'])

    {{-- Estilo próprio (e não utilitários do Tailwind) para a folha sair igual na tela e no papel sem depender do build. --}}
    <style>
        .folha { background: #fff; color: #111; font-family: Arial, Helvetica, sans-serif; font-size: 11px; max-width: 21cm; margin: 0 auto 24px; padding: 1cm; box-shadow: 0 1px 4px rgba(0, 0, 0, .15); }
        .folha .cabecalho { display: flex; align-items: center; gap: 14px; }
        .folha .cabecalho img { height: 56px; width: auto; }
        .folha .cabecalho > div { flex: 1; }
        .folha .empresa { display: flex; justify-content: space-between; font-weight: 700; font-size: 12px; }
        .folha .endereco { font-weight: 700; margin-top: 2px; }
        .folha .titulo { display: flex; justify-content: space-between; margin: 14px 0 12px; font-weight: 700; font-size: 12px; }
        .folha .titulo span:first-child { flex: 1; text-align: center; }
        .folha .dados { display: grid; grid-template-columns: 90px 1fr 70px 1fr; gap: 2px 8px; font-weight: 700; }
        .folha .dados .rotulo { font-weight: 700; color: #333; }
        .folha .jornada { margin: 10px 0 10px 40px; font-weight: 700; }
        .folha .jornada div { display: flex; gap: 6px; margin-top: 2px; }
        .folha .jornada .valor { min-width: 60px; }
        .folha table { width: 100%; border-collapse: collapse; }
        .folha th, .folha td { border: 1px solid #555; height: 19px; padding: 0 4px; text-align: center; }
        .folha th { background: #d9d9d9; font-weight: 700; }
        .folha td.dia { width: 52px; white-space: nowrap; text-align: left; font-weight: 700; }
        .folha td.dia small { font-weight: 400; color: #555; }
        .folha td.faixa { font-weight: 700; letter-spacing: .02em; }
        .folha .totais { display: flex; flex-wrap: wrap; gap: 4px 18px; margin-top: 8px; font-weight: 700; }
        .folha .legenda { margin-top: 4px; color: #555; }
        .folha .declaracao { margin-top: 18px; font-size: 12px; }
        .folha .assinaturas { display: grid; grid-template-columns: 1fr 1fr; gap: 48px; margin-top: 44px; text-align: center; }
        .folha .assinaturas div { border-top: 1px solid #333; padding-top: 3px; }

        @media print {
            @page { size: A4; margin: 0.8cm; }
            body { background: #fff !important; }
            .no-print { display: none !important; }
            .folha { box-shadow: none; padding: 0; margin: 0; max-width: none; break-after: page; }
            .folha:last-child { break-after: auto; }
        }
    </style>
</head>

<body class="bg-gray-100 py-6">
    <button onclick="window.print()"
        class="no-print fixed top-4 right-4 z-50 flex items-center gap-2 rounded-lg bg-gray-900 px-4 py-2 text-sm font-semibold text-white shadow-lg hover:bg-gray-700">
        Imprimir
    </button>

    @foreach ($folhas as $folha)
        @php($colaborador = $folha['colaborador'])
        <div class="folha">
            <div class="cabecalho">
                <img src="{{ asset('img/Logo Pizzaria login.png') }}" alt="Logo">
                <div>
                    <div class="empresa">
                        <span>{{ $empresa?->empresa_razao_social }}</span>
                        <span>CNPJ: {{ $cnpj }}</span>
                    </div>
                    <div class="endereco">{{ mb_strtoupper($endereco) }}</div>
                </div>
            </div>

            <div class="titulo">
                <span>FOLHA DE PONTO INDIVIDUAL</span>
                <span>{{ $competencia }}</span>
            </div>

            <div class="dados">
                <span class="rotulo">Funcionário:</span><span>{{ mb_strtoupper($colaborador->nome) }}</span><span></span><span></span>
                <span class="rotulo">CTPS:</span><span>{{ $colaborador->ctps }}</span>
                <span class="rotulo">Admissão:</span><span>{{ $colaborador->data_admissao?->format('d/m/Y') }}</span>
                <span class="rotulo">Função:</span><span>{{ $colaborador->cargo }}</span><span></span><span></span>
            </div>

            <div class="jornada">
                Jornada de Trabalho:
                <div>
                    <span>Entrada:</span><span class="valor">{{ $folha['jornada']['entrada'] }}</span>
                    <span>Saída:</span><span class="valor">{{ $folha['jornada']['saida'] }}</span>
                    <span>Intervalo:</span><span class="valor">{{ $folha['jornada']['intervalo'] ?? '—' }}</span>
                </div>
                <div><span>Descanso Semanal:</span><span>{{ $folha['jornada']['descanso'] }}</span></div>
            </div>

            <table>
                <thead>
                    <tr>
                        <th rowspan="2">DIA</th>
                        <th rowspan="2">Entrada</th>
                        <th colspan="2">Intervalo</th>
                        <th rowspan="2">Saída</th>
                        <th rowspan="2">Hs. Extra</th>
                    </tr>
                    <tr>
                        <th>Saída</th>
                        <th>Volta</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($folha['dias'] as $dia)
                        <tr>
                            <td class="dia">{{ $dia['data']->format('d') }} <small>{{ mb_substr($dia['data']->translatedFormat('D'), 0, 3) }}</small></td>
                            @if ($dia['rotulo'] !== null)
                                <td class="faixa" colspan="5">{{ $dia['rotulo'] }}</td>
                            @else
                                <td>{{ $dia['entrada'] }}</td>
                                <td>{{ $dia['intervalo'][0] ?? '' }}</td>
                                <td>{{ implode(' ', array_slice($dia['intervalo'], 1)) }}</td>
                                <td>{{ $dia['saida'] }}</td>
                                <td>{{ $dia['extra'] > 0 ? $h($dia['extra']) : '' }}</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>

            <div class="totais">
                <span>Horas trabalhadas: {{ $h($folha['totais']['trabalhado']) }}</span>
                <span>Extras 50%: {{ $h($folha['totais']['extra_50']) }}</span>
                <span>Extras 100%: {{ $h($folha['totais']['extra_100']) }}</span>
                <span>Noturno: {{ $h($folha['totais']['noturno']) }}</span>
                <span>Atrasos: {{ $h($folha['totais']['atraso']) }}</span>
                <span>Faltas: {{ $folha['totais']['faltas'] }}</span>
            </div>
            <p class="legenda">* horário lançado ou corrigido pelo gestor (o registro original é mantido e auditado). Emitido em {{ now()->format('d/m/Y H:i') }}.</p>

            <p class="declaracao">Declaro que os horários acima correspondem à jornada efetivamente trabalhada no período de {{ $periodo->data_inicio->format('d/m/Y') }} a {{ $periodo->data_fim->format('d/m/Y') }}.</p>

            <div class="assinaturas">
                <div>{{ $colaborador->nome }}</div>
                <div>{{ $empresa?->empresa_razao_social ?? 'Empregador' }}</div>
            </div>
        </div>
    @endforeach
</body>

</html>

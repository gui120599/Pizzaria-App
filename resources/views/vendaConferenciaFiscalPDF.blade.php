@php
    use App\Filament\Resources\OpcoesPagamento\OpcoesPagamentoResource;
    use App\Filament\Resources\Produtos\ProdutoResource;

    $moeda = fn ($valor): string => 'R$ '.number_format((float) $valor, 2, ',', '.');
    $quantidade = fn ($valor): string => rtrim(rtrim(number_format((float) $valor, 4, ',', '.'), '0'), ',');
    $emissao = $venda->nfEmissaoAtual;
    $status = $venda->statusNfeExibicao();
    $classeCampo = fn (array $item, string $campo): string => in_array($campo, $item['campos_com_erro'], true)
        ? (collect($item['alertas'])->where('campo', $campo)->contains('nivel', 'erro') ? 'campo-erro' : 'campo-aviso')
        : '';
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="icon" type="image/png" href="{{ asset('favicon.png') }}">
    <title>Conferência fiscal — Venda {{ $venda->id }}</title>
    <style>
        @page { size: A4 landscape; margin: 10mm; }
        * { box-sizing: border-box; }
        body { font-family: Arial, Helvetica, sans-serif; font-size: 11px; color: #111827; margin: 0; padding: 16px; }
        h1 { font-size: 16px; margin: 0; }
        h2 { font-size: 12px; margin: 16px 0 6px; text-transform: uppercase; letter-spacing: .04em; color: #374151; }
        .topo { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; border-bottom: 2px solid #111827; padding-bottom: 8px; }
        .topo .dados { display: grid; grid-template-columns: auto auto; gap: 2px 12px; }
        .topo .dados span:nth-child(odd) { color: #6b7280; }
        .resumo { display: flex; gap: 8px; margin-top: 10px; flex-wrap: wrap; }
        .chip { padding: 4px 10px; border-radius: 999px; font-weight: bold; border: 1px solid; }
        .chip-erro { background: #fef2f2; color: #b91c1c; border-color: #fca5a5; }
        .chip-aviso { background: #fffbeb; color: #b45309; border-color: #fcd34d; }
        .chip-ok { background: #f0fdf4; color: #15803d; border-color: #86efac; }
        .caixa { border: 1px solid #d1d5db; border-radius: 6px; padding: 8px 10px; margin-top: 10px; }
        .caixa-erro { border-color: #fca5a5; background: #fef2f2; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #d1d5db; padding: 4px 5px; vertical-align: top; }
        th { background: #f3f4f6; font-size: 10px; text-transform: uppercase; text-align: left; }
        td.num, th.num { text-align: right; white-space: nowrap; }
        td.cod { font-family: "Courier New", monospace; font-size: 11px; white-space: nowrap; }
        .campo-erro { background: #fee2e2; color: #991b1b; font-weight: bold; outline: 2px solid #ef4444; outline-offset: -2px; }
        .campo-aviso { background: #fef3c7; color: #92400e; font-weight: bold; }
        tr.alertas td { border-top: none; background: #fafafa; padding-top: 2px; }
        .alerta { display: block; margin: 1px 0; }
        .alerta-erro { color: #b91c1c; }
        .alerta-aviso { color: #b45309; }
        .vazio { color: #9ca3af; font-style: italic; }
        a { color: #1d4ed8; }
        .acoes { margin-top: 12px; display: flex; gap: 8px; }
        button { padding: 6px 14px; border-radius: 6px; border: 1px solid #111827; background: #111827; color: #fff; cursor: pointer; font-weight: bold; }
        .legenda { margin-top: 12px; color: #6b7280; font-size: 10px; line-height: 1.5; }
        @media print {
            body { padding: 0; }
            .nao-imprimir { display: none !important; }
            a { color: inherit; text-decoration: none; }
            tr { page-break-inside: avoid; }
        }
    </style>
</head>

<body>
    <div class="topo">
        <div>
            <h1>Conferência fiscal da venda nº {{ $venda->id }}</h1>
            <div>Códigos de cada item e pagamento exatamente como vão para a SEFAZ na NFC-e.</div>
        </div>
        <div class="dados">
            <span>Cliente</span><strong>{{ $venda->cliente?->cliente_nome ?? 'Não informado' }}</strong>
            <span>Finalizada em</span><strong>{{ ($venda->venda_datahora_finalizada ?? $venda->created_at)?->format('d/m/Y H:i') ?? '—' }}</strong>
            <span>Operador</span><strong>{{ $venda->sessaoCaixa?->user?->name_first ?? '—' }}</strong>
            <span>Status NFC-e</span><strong>{{ $status ?: 'Nunca enviada' }}</strong>
            @if ($emissao)
                <span>Série / nº</span><strong>{{ $emissao->serie }} / {{ $emissao->numero }}</strong>
            @endif
        </div>
    </div>

    <div class="resumo">
        @if ($conferencia['qtd_erros'] > 0)
            <span class="chip chip-erro">{{ $conferencia['qtd_erros'] }} erro(s) para corrigir</span>
        @endif
        @if ($conferencia['qtd_avisos'] > 0)
            <span class="chip chip-aviso">{{ $conferencia['qtd_avisos'] }} aviso(s) para conferir</span>
        @endif
        @if ($conferencia['qtd_erros'] === 0 && $conferencia['qtd_avisos'] === 0)
            <span class="chip chip-ok">Nenhum problema encontrado nos códigos</span>
        @endif
    </div>

    @if ($retornoSefaz || $emissao?->erro_envio)
        <div class="caixa caixa-erro">
            @if ($retornoSefaz)
                <div><strong>Retorno da SEFAZ / NFe.io:</strong> {{ $retornoSefaz }}</div>
            @endif
            @if ($emissao?->erro_envio)
                <div><strong>Erro no último envio:</strong> {{ $emissao->erro_envio }}</div>
            @endif
        </div>
    @endif

    @if ($conferencia['erro_montagem'])
        <div class="caixa caixa-erro"><strong>{{ $conferencia['erro_montagem'] }}</strong></div>
    @else
        <h2>Itens da nota</h2>
        <table>
            <thead>
                <tr>
                    <th>#</th>
                    <th>Cód.</th>
                    <th>Descrição (xProd)</th>
                    <th>NCM</th>
                    <th>CEST</th>
                    <th>CFOP</th>
                    <th>CSOSN</th>
                    <th>Orig.</th>
                    <th>Un.</th>
                    <th class="num">Qtd.</th>
                    <th class="num">Unitário</th>
                    <th class="num">Bruto</th>
                    <th class="num">Desc.</th>
                    <th class="num">Outros</th>
                    <th class="num">Total</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($conferencia['itens'] as $item)
                    <tr>
                        <td>{{ $item['numero'] }}</td>
                        <td class="cod">
                            @if ($item['codigo'] !== '')
                                <a href="{{ ProdutoResource::getUrl('edit', ['record' => $item['codigo']]) }}" target="_blank" title="Abrir cadastro do produto">{{ $item['codigo'] }}</a>
                            @endif
                        </td>
                        <td class="{{ $classeCampo($item, 'descricao') }}">{{ $item['descricao'] }}</td>
                        @foreach (['ncm', 'cest', 'cfop', 'csosn', 'origem', 'unidade'] as $campo)
                            <td class="cod {{ $classeCampo($item, $campo) }}">{!! $item[$campo] !== null ? e($item[$campo]) : '<span class="vazio">vazio</span>' !!}</td>
                        @endforeach
                        <td class="num {{ $classeCampo($item, 'quantidade') }}">{{ $quantidade($item['quantidade']) }}</td>
                        <td class="num {{ $classeCampo($item, 'valor_unitario') }}">{{ $moeda($item['valor_unitario']) }}</td>
                        <td class="num">{{ $moeda($item['valor_bruto']) }}</td>
                        <td class="num">{{ $item['desconto'] > 0 ? $moeda($item['desconto']) : '—' }}</td>
                        <td class="num">{{ $item['outros'] > 0 ? $moeda($item['outros']) : '—' }}</td>
                        <td class="num"><strong>{{ $moeda($item['valor_liquido']) }}</strong></td>
                    </tr>
                    @if ($item['alertas'] !== [])
                        <tr class="alertas">
                            <td></td>
                            <td colspan="14">
                                @foreach ($item['alertas'] as $alerta)
                                    <span class="alerta alerta-{{ $alerta['nivel'] }}">{{ $alerta['nivel'] === 'erro' ? '✖' : '⚠' }} {{ $alerta['mensagem'] }}</span>
                                @endforeach
                            </td>
                        </tr>
                    @endif
                @endforeach
            </tbody>
        </table>

        <h2>Pagamentos da nota</h2>
        <table>
            <thead>
                <tr>
                    <th>Forma no sistema</th>
                    <th>Código NF-e</th>
                    <th>tPag</th>
                    <th>Integração</th>
                    <th>CNPJ credenciadora</th>
                    <th>Bandeira</th>
                    <th>Autorização</th>
                    <th class="num">Valor</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($conferencia['pagamentos'] as $pagamento)
                    @php
                        $erroMetodo = collect($pagamento['alertas'])->where('campo', 'metodo');
                        $classeMetodo = $erroMetodo->contains('nivel', 'erro') ? 'campo-erro' : ($erroMetodo->isNotEmpty() ? 'campo-aviso' : '');
                        $classeCartao = collect($pagamento['alertas'])->where('campo', 'cartao')->isNotEmpty() ? 'campo-aviso' : '';
                    @endphp
                    <tr>
                        <td>
                            @if ($pagamento['opcao_id'])
                                <a href="{{ OpcoesPagamentoResource::getUrl('index') }}" target="_blank" title="Abrir formas de pagamento">{{ $pagamento['forma'] }}</a>
                            @else
                                {{ $pagamento['forma'] }}
                            @endif
                        </td>
                        <td class="cod {{ $classeMetodo }}">{!! $pagamento['metodo'] !== null ? e($pagamento['metodo']) : '<span class="vazio">vazio</span>' !!}</td>
                        <td class="cod {{ $classeMetodo }}">{{ $pagamento['tpag'] ? $pagamento['tpag'].' – '.$pagamento['tpag_descricao'] : '—' }}</td>
                        <td class="{{ $classeCartao }}">
                            @switch($pagamento['cartao']['integrationPaymentType'] ?? null)
                                @case('integrated') Integrado (TEF/maquininha) @break
                                @case('notIntegrated') Não integrado @break
                                @default —
                            @endswitch
                        </td>
                        <td class="cod">{{ $pagamento['cartao']['federalTaxNumber'] ?? '—' }}</td>
                        <td>{{ $pagamento['cartao']['flag'] ?? '—' }}</td>
                        <td class="cod">{{ $pagamento['cartao']['authorization'] ?? '—' }}</td>
                        <td class="num {{ collect($pagamento['alertas'])->where('campo', 'valor')->isNotEmpty() ? 'campo-erro' : '' }}">{{ $moeda($pagamento['valor']) }}</td>
                    </tr>
                    @if ($pagamento['alertas'] !== [])
                        <tr class="alertas">
                            <td colspan="8">
                                @foreach ($pagamento['alertas'] as $alerta)
                                    <span class="alerta alerta-{{ $alerta['nivel'] }}">{{ $alerta['nivel'] === 'erro' ? '✖' : '⚠' }} {{ $alerta['mensagem'] }}</span>
                                @endforeach
                            </td>
                        </tr>
                    @endif
                @empty
                    <tr><td colspan="8" class="vazio">Nenhum pagamento na nota.</td></tr>
                @endforelse
            </tbody>
        </table>

        <h2>Totais</h2>
        <table style="width: auto; min-width: 360px;">
            <tr><td>Total da nota (itens)</td><td class="num"><strong>{{ $moeda($conferencia['totais']['itens']) }}</strong></td></tr>
            <tr><td>Pagamentos</td><td class="num">{{ $moeda($conferencia['totais']['pagamentos']) }}</td></tr>
            <tr><td>Troco (inclui crédito EM HAVER)</td><td class="num">{{ $moeda($conferencia['totais']['troco']) }}</td></tr>
            <tr><td>Total da venda no sistema</td><td class="num">{{ $moeda($conferencia['totais']['venda']) }}</td></tr>
        </table>

        @if ($conferencia['alertas_gerais'] !== [])
            <div class="caixa caixa-erro">
                @foreach ($conferencia['alertas_gerais'] as $alerta)
                    <span class="alerta alerta-{{ $alerta['nivel'] }}">{{ $alerta['nivel'] === 'erro' ? '✖' : '⚠' }} {{ $alerta['mensagem'] }}</span>
                @endforeach
            </div>
        @endif
    @endif

    <div class="legenda">
        <strong>Como corrigir:</strong> clique no código do item para abrir o cadastro do produto (aba fiscal: NCM, CEST, CFOP, CSOSN, Origem, unidade)
        ou na forma de pagamento para ajustar o "Código NF-e". Depois de salvar, volte à tabela de vendas e use "Reenviar NFC-e".
        Campos em <span class="campo-erro">vermelho</span> são erros; em <span class="campo-aviso">amarelo</span>, pontos a conferir.
        Itens de cortesia não entram na nota.
    </div>

    <div class="acoes nao-imprimir">
        <button type="button" onclick="window.print()">Imprimir</button>
    </div>
</body>

</html>

{{--
    Corpo da conferência fiscal (itens e pagamentos como vão para a SEFAZ).
    Usado na página de impressão (vendaConferenciaFiscalPDF) e na linha
    expandida da tabela de vendas (?fragmento=1). Estilos com escopo em
    .conf-fiscal para não vazar no painel.
--}}
@php
    use App\Filament\Resources\OpcoesPagamento\OpcoesPagamentoResource;
    use App\Filament\Resources\Produtos\ProdutoResource;

    $moeda = fn ($valor): string => 'R$ '.number_format((float) $valor, 2, ',', '.');
    $quantidade = fn ($valor): string => rtrim(rtrim(number_format((float) $valor, 4, ',', '.'), '0'), ',');
    $emissao = $venda->nfEmissaoAtual;
    $classeCampo = fn (array $item, string $campo): string => in_array($campo, $item['campos_com_erro'], true)
        ? (collect($item['alertas'])->where('campo', $campo)->contains('nivel', 'erro') ? 'campo-erro' : 'campo-aviso')
        : '';
@endphp
<style>
    .conf-fiscal { font-family: Arial, Helvetica, sans-serif; font-size: 11px; color: #111827; }
    .conf-fiscal h2 { font-size: 12px; margin: 14px 0 6px; text-transform: uppercase; letter-spacing: .04em; color: #374151; }
    .conf-fiscal .resumo { display: flex; gap: 8px; flex-wrap: wrap; }
    .conf-fiscal .chip { padding: 3px 10px; border-radius: 999px; font-weight: bold; border: 1px solid; }
    .conf-fiscal .chip-erro { background: #fef2f2; color: #b91c1c; border-color: #fca5a5; }
    .conf-fiscal .chip-aviso { background: #fffbeb; color: #b45309; border-color: #fcd34d; }
    .conf-fiscal .chip-ok { background: #f0fdf4; color: #15803d; border-color: #86efac; }
    .conf-fiscal .caixa { border: 1px solid #d1d5db; border-radius: 6px; padding: 8px 10px; margin-top: 10px; }
    .conf-fiscal .caixa-erro { border-color: #fca5a5; background: #fef2f2; color: #7f1d1d; }
    .conf-fiscal table { width: 100%; border-collapse: collapse; background: #fff; }
    .conf-fiscal th, .conf-fiscal td { border: 1px solid #d1d5db; padding: 4px 5px; vertical-align: top; text-align: left; }
    .conf-fiscal th { background: #f3f4f6; font-size: 10px; text-transform: uppercase; }
    .conf-fiscal .num { text-align: right; white-space: nowrap; }
    .conf-fiscal td.cod { font-family: "Courier New", monospace; font-size: 11px; white-space: nowrap; }
    .conf-fiscal .campo-erro { background: #fee2e2; color: #991b1b; font-weight: bold; outline: 2px solid #ef4444; outline-offset: -2px; }
    .conf-fiscal .campo-aviso { background: #fef3c7; color: #92400e; font-weight: bold; }
    .conf-fiscal tr.alertas td { border-top: none; background: #fafafa; padding-top: 2px; }
    .conf-fiscal .alerta { display: block; margin: 1px 0; }
    .conf-fiscal .alerta-erro { color: #b91c1c; }
    .conf-fiscal .alerta-aviso { color: #b45309; }
    .conf-fiscal .vazio { color: #9ca3af; font-style: italic; }
    .conf-fiscal a { color: #1d4ed8; }
    .conf-fiscal .totais { width: auto; min-width: 360px; }
</style>
<div class="conf-fiscal">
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
                    <th class="num">BC ICMS</th>
                    <th class="num">Alíq.</th>
                    <th class="num">ICMS</th>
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
                        <td class="num {{ $classeCampo($item, 'icms_base') }}">{{ $item['icms_base'] > 0 ? $moeda($item['icms_base']) : '—' }}</td>
                    <td class="num">{{ $item['icms_aliquota'] > 0 ? number_format($item['icms_aliquota'], 2, ',', '.').'%' : '—' }}</td>
                    <td class="num {{ $classeCampo($item, 'icms_valor') }}">{{ $item['icms_valor'] > 0 ? $moeda($item['icms_valor']) : '—' }}</td>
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
                            <td colspan="17">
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
        <table class="totais">
            <tr><td>Total da nota (itens)</td><td class="num"><strong>{{ $moeda($conferencia['totais']['itens']) }}</strong></td></tr>
            <tr><td>Pagamentos</td><td class="num">{{ $moeda($conferencia['totais']['pagamentos']) }}</td></tr>
            <tr><td>Troco (inclui crédito EM HAVER)</td><td class="num">{{ $moeda($conferencia['totais']['troco']) }}</td></tr>
            <tr><td>Base de ICMS (soma dos itens)</td><td class="num">{{ $moeda($conferencia['totais']['icms_base']) }}</td></tr>
            <tr><td>ICMS (soma dos itens)</td><td class="num">{{ $moeda($conferencia['totais']['icms_valor']) }}</td></tr>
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
</div>

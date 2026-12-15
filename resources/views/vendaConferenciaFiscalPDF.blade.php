@php
    $emissao = $venda->nfEmissaoAtual;
    $status = $venda->statusNfeExibicao();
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
        .topo { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; border-bottom: 2px solid #111827; padding-bottom: 8px; margin-bottom: 10px; }
        .topo .dados { display: grid; grid-template-columns: auto auto; gap: 2px 12px; }
        .topo .dados span:nth-child(odd) { color: #6b7280; }
        .acoes { margin-top: 12px; display: flex; gap: 8px; }
        button { padding: 6px 14px; border-radius: 6px; border: 1px solid #111827; background: #111827; color: #fff; cursor: pointer; font-weight: bold; }
        .legenda { margin-top: 12px; color: #6b7280; font-size: 10px; line-height: 1.5; }
        .legenda .campo-erro { background: #fee2e2; color: #991b1b; font-weight: bold; }
        .legenda .campo-aviso { background: #fef3c7; color: #92400e; font-weight: bold; }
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

    @include('nfe.conferencia-fiscal-conteudo')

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

<?php

namespace App\Services\Nfe;

use App\Models\NfEmissao;
use App\Models\PagamentosVenda;
use App\Models\Venda;
use App\Services\NfeIoService;
use Throwable;

/**
 * Conferência fiscal de uma venda: mostra, item a item e pagamento a
 * pagamento, os códigos que vão para a SEFAZ e aponta os que estão
 * errados, para corrigir o cadastro e reenviar a NFC-e.
 *
 * Os dados saem de NfeIoService::payloadPreview(), o mesmo payload do envio.
 * Assim o que aparece na conferência é exatamente o que a nota leva (cortesia
 * fora, frete e taxa de serviço rateados, pizza de sabores numa linha só).
 */
class ConferenciaFiscalVendaService
{
    /** Códigos tPag da SEFAZ por nome de forma da NFe.io (chave em minúsculas). */
    public const TPAG = [
        'cash' => ['01', 'Dinheiro'],
        'cheque' => ['02', 'Cheque'],
        'creditcard' => ['03', 'Cartão de crédito'],
        'debitcard' => ['04', 'Cartão de débito'],
        'storecredict' => ['05', 'Crédito loja'],
        'foodvouchers' => ['10', 'Vale alimentação'],
        'mealvouchers' => ['11', 'Vale refeição'],
        'giftvouchers' => ['12', 'Vale presente'],
        'fuelvouchers' => ['13', 'Vale combustível'],
        'bankbill' => ['15', 'Boleto bancário'],
        'instantpayment' => ['17', 'Pix'],
        'withoutpayment' => ['90', 'Sem pagamento'],
        'others' => ['99', 'Outros'],
    ];

    /** CSOSN válidos (Simples Nacional). */
    private const CSOSN_VALIDOS = ['101', '102', '103', '201', '202', '203', '300', '400', '500', '900'];

    /** CSOSN de mercadoria com substituição tributária: exigem CEST. */
    private const CSOSN_COM_ST = ['201', '202', '203', '500'];

    /** Único CSOSN cujo grupo na NFC-e tem base de cálculo do ICMS (vBC). */
    private const CSOSN_COM_BASE_ICMS = '900';

    private const METODOS_COM_CARTAO = ['creditcard', 'debitcard', 'instantpayment'];

    public function __construct(private readonly NfeIoService $nfeIoService) {}

    /**
     * @return array{
     *     erro_montagem: ?string,
     *     itens: array<int, array<string, mixed>>,
     *     pagamentos: array<int, array<string, mixed>>,
     *     totais: array{itens: float, pagamentos: float, troco: float, venda: float, icms_base: float, icms_valor: float},
     *     alertas_gerais: array<int, array{nivel: string, mensagem: string}>,
     *     qtd_erros: int,
     *     qtd_avisos: int,
     * }
     */
    public function montar(Venda $venda): array
    {
        try {
            $payload = $this->nfeIoService->payloadPreview($venda);
        } catch (Throwable $e) {
            return [
                'erro_montagem' => 'Não foi possível montar a nota desta venda: '.$e->getMessage(),
                'itens' => [],
                'pagamentos' => [],
                'totais' => ['itens' => 0.0, 'pagamentos' => 0.0, 'troco' => 0.0, 'venda' => (float) $venda->venda_valor_total, 'icms_base' => 0.0, 'icms_valor' => 0.0],
                'alertas_gerais' => [],
                'qtd_erros' => 1,
                'qtd_avisos' => 0,
            ];
        }

        $itens = collect($payload['items'] ?? [])->values()->map(fn (array $item, int $indice): array => $this->conferirItem($item, $indice + 1))->all();
        $grupoPagamento = $payload['payment'][0] ?? [];
        $pagamentos = $this->conferirPagamentos($venda, $grupoPagamento['paymentDetail'] ?? []);

        $totais = [
            'itens' => round(collect($itens)->sum('valor_liquido'), 2),
            'pagamentos' => round(collect($pagamentos)->sum('valor'), 2),
            'troco' => round((float) ($grupoPagamento['payback'] ?? 0), 2),
            'venda' => round((float) $venda->venda_valor_total, 2),
            'icms_base' => round(collect($itens)->sum('icms_base'), 2),
            'icms_valor' => round(collect($itens)->sum('icms_valor'), 2),
        ];

        $alertasGerais = $this->conferirTotais($totais, $itens === []);

        $todosAlertas = collect($itens)->pluck('alertas')->flatten(1)
            ->merge(collect($pagamentos)->pluck('alertas')->flatten(1))
            ->merge($alertasGerais);

        return [
            'erro_montagem' => null,
            'itens' => $itens,
            'pagamentos' => $pagamentos,
            'totais' => $totais,
            'alertas_gerais' => $alertasGerais,
            'qtd_erros' => $todosAlertas->where('nivel', 'erro')->count(),
            'qtd_avisos' => $todosAlertas->where('nivel', 'aviso')->count(),
        ];
    }

    /**
     * Motivo devolvido pela NFe.io/SEFAZ quando a nota não foi autorizada: o
     * gravado na emissão (webhook/atualizar status) ou, sem ele, consultado na hora.
     */
    public function retornoSefaz(Venda $venda): ?string
    {
        if (filled($venda->nfEmissaoAtual?->motivo_rejeicao)) {
            return $venda->nfEmissaoAtual->motivo_rejeicao;
        }

        if (blank($venda->venda_id_nfe) || ! in_array($venda->venda_status_nfe, NfEmissao::STATUS_COM_ERRO, true)) {
            return null;
        }

        try {
            $retorno = $this->nfeIoService->consultarStatus($venda->venda_id_nfe);
        } catch (Throwable) {
            return null;
        }

        $motivo = NfEmissao::motivoDoRetorno($retorno);

        // Grava o motivo achado na consulta: as ações da tabela (ex.: reemitir por duplicidade) dependem dele.
        if ($motivo !== null) {
            NfEmissao::espelharStatus($venda->venda_id_nfe, (string) $retorno['status'], $motivo, NfEmissao::chaveDoRetorno($retorno));
        }

        return $motivo;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function conferirItem(array $item, int $numero): array
    {
        $icms = $item['tax']['icms'] ?? [];

        $linha = [
            'numero' => $numero,
            'codigo' => (string) ($item['code'] ?? ''),
            'descricao' => (string) ($item['description'] ?? ''),
            'ncm' => $this->texto($item['ncm'] ?? null),
            'cest' => $this->texto($item['cest'] ?? null),
            'cfop' => $this->texto($item['cfop'] ?? null),
            'csosn' => $this->texto($icms['csosn'] ?? null),
            'origem' => $this->texto($icms['origin'] ?? null),
            'unidade' => $this->texto($item['unit'] ?? null),
            'quantidade' => (float) ($item['quantity'] ?? 0),
            'valor_unitario' => (float) ($item['unitAmount'] ?? 0),
            'valor_bruto' => (float) ($item['totalAmount'] ?? 0),
            'desconto' => (float) ($item['discountAmount'] ?? 0),
            'outros' => (float) ($item['othersAmount'] ?? 0),
            'icms_base' => (float) ($icms['baseTax'] ?? 0),
            'icms_aliquota' => (float) ($icms['rate'] ?? 0),
            'icms_valor' => (float) ($icms['amount'] ?? 0),
        ];

        $linha['valor_liquido'] = round($linha['valor_bruto'] - $linha['desconto'] + $linha['outros'], 2);
        $linha['alertas'] = $this->alertasDoItem($linha);
        $linha['campos_com_erro'] = collect($linha['alertas'])->pluck('campo')->filter()->unique()->values()->all();

        return $linha;
    }

    /**
     * @param  array<string, mixed>  $linha
     * @return array<int, array{nivel: string, mensagem: string, campo: ?string}>
     */
    private function alertasDoItem(array $linha): array
    {
        $alertas = [];
        $erro = function (string $campo, string $mensagem) use (&$alertas): void {
            $alertas[] = ['nivel' => 'erro', 'mensagem' => $mensagem, 'campo' => $campo];
        };
        $aviso = function (string $campo, string $mensagem) use (&$alertas): void {
            $alertas[] = ['nivel' => 'aviso', 'mensagem' => $mensagem, 'campo' => $campo];
        };

        if ($linha['descricao'] === '') {
            $erro('descricao', 'Descrição vazia.');
        }

        if ($linha['ncm'] === null) {
            $erro('ncm', 'NCM não informado.');
        } elseif (! preg_match('/^\d{8}$/', $linha['ncm'])) {
            $erro('ncm', "NCM \"{$linha['ncm']}\" deve ter 8 dígitos numéricos.");
        } elseif ($linha['ncm'] === '00000000') {
            $erro('ncm', 'NCM 00000000 não é aceito para mercadoria.');
        }

        if ($linha['cfop'] === null) {
            $erro('cfop', 'CFOP não informado.');
        } elseif (! preg_match('/^\d{4}$/', $linha['cfop'])) {
            $erro('cfop', "CFOP \"{$linha['cfop']}\" deve ter 4 dígitos.");
        } elseif (! str_starts_with($linha['cfop'], '5')) {
            $erro('cfop', "CFOP {$linha['cfop']} não é de saída interna: na NFC-e o CFOP começa com 5 (ex.: 5102, 5405).");
        }

        if ($linha['csosn'] === null) {
            $erro('csosn', 'CSOSN não informado.');
        } elseif (! in_array($linha['csosn'], self::CSOSN_VALIDOS, true)) {
            // "000", "00", "40"… são CST do regime normal, não CSOSN do Simples Nacional.
            $dica = preg_match('/^\d{2,3}$/', $linha['csosn']) && strlen(ltrim($linha['csosn'], '0')) <= 2
                ? ' Parece um CST do regime normal; no Simples Nacional use CSOSN (102 sem ST, 500 com ST).'
                : '';
            $erro('csosn', "CSOSN \"{$linha['csosn']}\" inválido (válidos: ".implode(', ', self::CSOSN_VALIDOS).").{$dica}");
        }

        $temSt = in_array($linha['csosn'], self::CSOSN_COM_ST, true);

        if ($linha['csosn'] === '500' && $linha['cfop'] !== null && $linha['cfop'] !== '5405') {
            $aviso('cfop', "Produto com ST (CSOSN 500) normalmente usa CFOP 5405, não {$linha['cfop']}.");
        }

        if ($linha['cfop'] === '5405' && $linha['csosn'] !== null && ! $temSt) {
            $aviso('csosn', "CFOP 5405 é de mercadoria com ST, mas o CSOSN é {$linha['csosn']} (com ST o normal é 500).");
        }

        if ($temSt && ($linha['cest'] === null || $linha['cest'] === '0000000')) {
            $erro('cest', "Produto com ST (CSOSN {$linha['csosn']}) exige CEST preenchido.");
        } elseif ($linha['cest'] !== null && ! preg_match('/^\d{7}$/', $linha['cest'])) {
            $erro('cest', "CEST \"{$linha['cest']}\" deve ter 7 dígitos.");
        }

        if ($linha['origem'] === null) {
            $erro('origem', 'Origem da mercadoria não informada (0 = nacional).');
        } elseif (! preg_match('/^[0-8]$/', $linha['origem'])) {
            $erro('origem', "Origem \"{$linha['origem']}\" inválida (de 0 a 8).");
        }

        if ($linha['unidade'] === null) {
            $erro('unidade', 'Unidade comercial não informada.');
        }

        if ($linha['quantidade'] <= 0) {
            $erro('quantidade', 'Quantidade zerada.');
        }

        if ($linha['valor_unitario'] <= 0) {
            $erro('valor_unitario', 'Valor unitário zerado.');
        }

        $this->conferirIcms($linha, $erro, $aviso);

        return $alertas;
    }

    /**
     * Base e valor do ICMS do item. No Simples Nacional só o CSOSN 900 leva
     * base de cálculo (vBC) no item; nos demais a base enviada não entra no
     * XML do item mas entra no total da nota, e a SEFAZ recusa com "Total da
     * BC ICMS difere do somatório dos itens".
     *
     * @param  array<string, mixed>  $linha
     * @param  callable(string, string): void  $erro
     * @param  callable(string, string): void  $aviso
     */
    private function conferirIcms(array $linha, callable $erro, callable $aviso): void
    {
        $formatar = fn (float $valor): string => 'R$ '.number_format($valor, 2, ',', '.');

        if ($linha['icms_base'] > 0 && $linha['csosn'] !== self::CSOSN_COM_BASE_ICMS) {
            $csosn = $linha['csosn'] ?? 'vazio';
            $erro('icms_base', "Vai com base de ICMS ({$formatar($linha['icms_base'])}), mas o CSOSN {$csosn} não tem base na NFC-e (só o 900 tem): "
                .'é o que causa "Total da BC ICMS difere do somatório dos itens". Corrija o CSOSN do produto (102 sem ST, 500 com ST).');

            return;
        }

        if ($linha['csosn'] !== self::CSOSN_COM_BASE_ICMS) {
            return;
        }

        if ($linha['icms_base'] <= 0) {
            $aviso('icms_base', 'CSOSN 900 com base de ICMS zerada.');
        } elseif (abs(round($linha['icms_base'] - $linha['valor_liquido'], 2)) > 0.01) {
            $aviso('icms_base', "Base de ICMS ({$formatar($linha['icms_base'])}) diferente do valor do item na nota ({$formatar($linha['valor_liquido'])}).");
        }

        $esperado = round($linha['icms_base'] * $linha['icms_aliquota'] / 100, 2);

        if (abs($esperado - $linha['icms_valor']) > 0.01) {
            $aviso('icms_valor', "Valor do ICMS ({$formatar($linha['icms_valor'])}) diferente de base × alíquota ({$formatar($esperado)}).");
        }
    }

    /**
     * Linhas de pagamento do payload, na mesma ordem de NfeIoService::montarPagamentos():
     * os pagamentos da venda e, por último, a linha "sem pagamento" do saldo fiado.
     *
     * @param  array<int, array<string, mixed>>  $detalhes
     * @return array<int, array<string, mixed>>
     */
    private function conferirPagamentos(Venda $venda, array $detalhes): array
    {
        $pagamentosVenda = $venda->pagamentos->values();

        return collect($detalhes)->values()->map(function (array $detalhe, int $indice) use ($pagamentosVenda): array {
            /** @var PagamentosVenda|null $pagamento */
            $pagamento = $pagamentosVenda->get($indice);
            $metodo = $this->texto($detalhe['method'] ?? null);
            [$codigoTpag, $descricaoTpag] = self::TPAG[strtolower((string) $metodo)] ?? [null, null];
            $cartao = $detalhe['card'] ?? null;

            $linha = [
                'forma' => $pagamento?->opcaoPagamento?->opcaopag_nome ?? ($metodo === 'withoutPayment' ? 'Saldo a prazo (fiado)' : '—'),
                'opcao_id' => $pagamento?->opcaoPagamento?->id,
                'metodo' => $metodo,
                'tpag' => $codigoTpag,
                'tpag_descricao' => $descricaoTpag,
                'valor' => (float) ($detalhe['amount'] ?? 0),
                'cartao' => is_array($cartao) ? $cartao : null,
            ];

            $linha['alertas'] = $this->alertasDoPagamento($linha, $pagamento);

            return $linha;
        })->all();
    }

    /**
     * @param  array<string, mixed>  $linha
     * @return array<int, array{nivel: string, mensagem: string, campo: ?string}>
     */
    private function alertasDoPagamento(array $linha, ?PagamentosVenda $pagamento): array
    {
        $alertas = [];
        $metodo = strtolower((string) $linha['metodo']);

        if ($linha['metodo'] === null) {
            $alertas[] = ['nivel' => 'erro', 'mensagem' => 'Forma de pagamento sem "Código NF-e" no cadastro.', 'campo' => 'metodo'];
        } elseif ($linha['tpag'] === null) {
            $alertas[] = ['nivel' => 'erro', 'mensagem' => "Código NF-e \"{$linha['metodo']}\" não reconhecido.", 'campo' => 'metodo'];
        } elseif ($metodo === 'others') {
            $alertas[] = ['nivel' => 'aviso', 'mensagem' => 'Vai como 99 – Outros: confira se não é dinheiro, cartão ou Pix.', 'campo' => 'metodo'];
        }

        if ($linha['valor'] <= 0) {
            $alertas[] = ['nivel' => 'erro', 'mensagem' => 'Pagamento com valor zerado.', 'campo' => 'valor'];
        }

        if (in_array($metodo, self::METODOS_COM_CARTAO, true) && $linha['cartao'] === null) {
            $alertas[] = ['nivel' => 'aviso', 'mensagem' => 'Cartão/Pix sem o grupo de cartão na nota: o nome da forma não contém "Cartão" nem "Pix".', 'campo' => 'metodo'];
        }

        if ($pagamento?->pg_venda_tipo_integracao === 'integrated' && ($linha['cartao']['integrationPaymentType'] ?? null) !== 'integrated') {
            $faltando = collect([
                'CNPJ da credenciadora' => $linha['cartao']['federalTaxNumber'] ?? null,
                'bandeira' => $linha['cartao']['flag'] ?? null,
                'autorização' => $linha['cartao']['authorization'] ?? null,
            ])->filter(fn ($valor): bool => blank($valor))->keys()->implode(', ');

            $alertas[] = ['nivel' => 'aviso', 'mensagem' => "Pagamento integrado vai como não integrado: falta {$faltando}.", 'campo' => 'cartao'];
        }

        return $alertas;
    }

    /**
     * @param  array{itens: float, pagamentos: float, troco: float, venda: float}  $totais
     * @return array<int, array{nivel: string, mensagem: string, campo: ?string}>
     */
    private function conferirTotais(array $totais, bool $semItens): array
    {
        $alertas = [];
        $formatar = fn (float $valor): string => 'R$ '.number_format($valor, 2, ',', '.');

        if ($semItens) {
            $alertas[] = ['nivel' => 'erro', 'mensagem' => 'A nota não tem nenhum item (venda só com cortesia ou sem itens).', 'campo' => null];

            return $alertas;
        }

        $liquidoPago = round($totais['pagamentos'] - $totais['troco'], 2);

        if (abs($liquidoPago - $totais['itens']) > 0.01) {
            $alertas[] = ['nivel' => 'erro', 'mensagem' => 'Pagamentos − troco ('.$formatar($liquidoPago).') não batem com o total da nota ('.$formatar($totais['itens']).').', 'campo' => null];
        }

        if (abs($totais['itens'] - $totais['venda']) > 0.01) {
            $alertas[] = ['nivel' => 'aviso', 'mensagem' => 'Total da nota ('.$formatar($totais['itens']).') diferente do total da venda ('.$formatar($totais['venda']).'). Cortesia fica fora da nota.', 'campo' => null];
        }

        return $alertas;
    }

    private function texto(mixed $valor): ?string
    {
        $texto = trim((string) ($valor ?? ''));

        return $texto === '' ? null : $texto;
    }
}

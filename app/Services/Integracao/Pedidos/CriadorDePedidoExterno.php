<?php

namespace App\Services\Integracao\Pedidos;

use App\Enums\PedidoOrigemEnum;
use App\Enums\StatusPedidoEnum;
use App\Exceptions\PedidoExternoInvalidoException;
use App\Models\CanalIntegracao;
use App\Models\Cliente;
use App\Models\Pedido;
use App\Models\PedidoExterno;
use App\Services\LancamentoItemPedidoService;
use App\Services\LinhaPrecificada;
use App\Services\TotaisPedidoService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Cria no ERP o pedido recebido de um app de delivery (POST /pedidos, Fase 2,
 * Tarefa 3). O pedido nasce INICIADO, com origem APP_PARCEIRO, sem opção de
 * entrega (D16: fluxo de retirada, frete 0) e com um cliente avulso (D17).
 *
 * Os itens vêm do TradutorItensExternos com os preços do app (D18) e o
 * desconto do app rateado nas linhas (D20). Nada de promoção do ERP: o
 * tradutor não marca relâmpago nem promoção adicional, não se grava oferta e
 * o TotaisPedidoService pula combo e cupom para APP_PARCEIRO (D21). Também
 * não se chama nada de NFC-e: a venda só nasce no "Retirado" (D23).
 *
 * Idempotência por (canal, id_externo): busca antes e, se a gravação
 * esbarrar no índice único (dois POST iguais ao mesmo tempo), relê e devolve
 * o pedido gravado pela outra requisição.
 *
 * Canal em modo teste (Fase 4, D45): a mesma validação, tradução,
 * idempotência e alertas, mas grava só o PedidoExterno (`teste = true`,
 * `pedido_id` nulo, aguardando aceite) com o resumo legível dos itens em
 * `itens_resumo`. Nada de pedido, cliente, itens, histórico, comissão ou
 * produção no ERP.
 *
 * @phpstan-import-type Alerta from ItensTraduzidos
 * @phpstan-import-type LinhaResumo from PedidoExterno
 */
class CriadorDePedidoExterno
{
    /** Diferença máxima aceita entre o total gravado e o que o app cobrou, em centavos. */
    private const TOLERANCIA_CENTAVOS = 1;

    public function __construct(
        private TradutorItensExternos $tradutor,
        private LancamentoItemPedidoService $lancamento,
        private TotaisPedidoService $totais,
    ) {}

    /**
     * @param  array<string, mixed>  $dados  corpo do POST /pedidos, já validado pelo Form Request
     *
     * @throws PedidoExternoInvalidoException itens ou valores recusados pelo tradutor (D19)
     */
    public function criar(CanalIntegracao $canal, array $dados): ResultadoPedidoExterno
    {
        $idExterno = (string) $dados['id_externo'];

        if ($existente = $this->existente($canal, $idExterno)) {
            return $existente;
        }

        $traduzidos = $this->tradutor->traduzir($canal, $dados);

        try {
            if ($canal->modo_teste) {
                return DB::transaction(fn (): ResultadoPedidoExterno => $this->gravarTeste($canal, $dados, $traduzidos));
            }

            $linhas = $this->ratearDesconto($traduzidos->linhas, (float) ($dados['valores']['desconto'] ?? 0));

            return DB::transaction(fn (): ResultadoPedidoExterno => $this->gravar($canal, $dados, $linhas, $traduzidos->alertas));
        } catch (UniqueConstraintViolationException $e) {
            return $this->existente($canal, $idExterno) ?? throw $e;
        }
    }

    /** O pedido já recebido com este id_externo pelo canal, com `criado = false`. */
    public function existente(CanalIntegracao $canal, string $idExterno): ?ResultadoPedidoExterno
    {
        $pedidoExterno = PedidoExterno::query()
            ->where('canal_id', $canal->id)
            ->where('id_externo', $idExterno)
            ->with('pedido')
            ->first();

        if ($pedidoExterno === null) {
            return null;
        }

        return new ResultadoPedidoExterno($pedidoExterno->pedido, $pedidoExterno, criado: false);
    }

    /**
     * @param  array<string, mixed>  $dados
     * @param  list<LinhaPrecificada>  $linhas
     * @param  list<Alerta>  $alertas
     */
    private function gravar(CanalIntegracao $canal, array $dados, array $linhas, array $alertas): ResultadoPedidoExterno
    {
        $nome = trim((string) $dados['cliente']['nome']);
        $telefone = filled($dados['cliente']['telefone'] ?? null) ? trim((string) $dados['cliente']['telefone']) : null;
        $metodo = filled($dados['pagamento']['metodo'] ?? null) ? trim((string) $dados['pagamento']['metodo']) : null;
        $observacao = filled($dados['observacao'] ?? null) ? trim((string) $dados['observacao']) : null;

        $cliente = Cliente::create([
            'cliente_nome' => $nome,
            'cliente_tipo' => 'Física',
            'cliente_celular' => $telefone,
            'cliente_avulso' => true,
        ]);

        $pedido = Pedido::create([
            'pedido_cliente_id' => $cliente->id,
            'pedido_origem' => PedidoOrigemEnum::APP_PARCEIRO,
            'pedido_status' => StatusPedidoEnum::INICIADO->value,
            'pedido_opcaoentrega_id' => null,
            'pedido_valor_frete' => 0,
            'pedido_descricao_pagamento' => Str::limit($this->descricaoPagamento($canal, $metodo), 255, ''),
            'pedido_observacao_pagamento' => $observacao,
            'pedido_datahora_abertura' => now(),
        ]);

        $pedidoExterno = PedidoExterno::create([
            ...$this->dadosDoApp($canal, $dados, $alertas),
            'pedido_id' => $pedido->id,
            'status_externo' => StatusExternoPedido::de($pedido),
        ]);

        foreach ($linhas as $linha) {
            $this->lancamento->gravar($pedido->id, $linha);
        }

        $totais = $this->totais->recalcular($pedido, inclusiveRascunho: true);
        $this->conferirTotal($totais['total'], $dados);

        return new ResultadoPedidoExterno($pedido->refresh(), $pedidoExterno, criado: true);
    }

    /**
     * Pedido de teste (D45): só o PedidoExterno, aguardando aceite, com o
     * resumo dos itens traduzidos.
     *
     * @param  array<string, mixed>  $dados
     */
    private function gravarTeste(CanalIntegracao $canal, array $dados, ItensTraduzidos $traduzidos): ResultadoPedidoExterno
    {
        $pedidoExterno = PedidoExterno::create([
            ...$this->dadosDoApp($canal, $dados, $traduzidos->alertas),
            'pedido_id' => null,
            'teste' => true,
            'status_externo' => StatusExternoPedido::AGUARDANDO_ACEITE,
            'itens_resumo' => array_map($this->resumo(...), $traduzidos->linhas),
        ]);

        return new ResultadoPedidoExterno(null, $pedidoExterno, criado: true);
    }

    /**
     * Colunas do PedidoExterno que vêm do corpo do POST, iguais no pedido
     * real e no de teste.
     *
     * @param  array<string, mixed>  $dados
     * @param  list<Alerta>  $alertas
     * @return array<string, mixed>
     */
    private function dadosDoApp(CanalIntegracao $canal, array $dados, array $alertas): array
    {
        return [
            'canal_id' => $canal->id,
            'id_externo' => (string) $dados['id_externo'],
            'status_atualizado_em' => now(),
            'cliente_nome' => trim((string) $dados['cliente']['nome']),
            'cliente_telefone' => filled($dados['cliente']['telefone'] ?? null) ? trim((string) $dados['cliente']['telefone']) : null,
            'valor_subtotal' => (float) $dados['valores']['subtotal'],
            'valor_desconto' => (float) ($dados['valores']['desconto'] ?? 0),
            'taxa_entrega_app' => (float) ($dados['valores']['taxa_entrega'] ?? 0),
            'valor_pago_online' => (float) $dados['pagamento']['valor'],
            'metodo_pagamento' => filled($dados['pagamento']['metodo'] ?? null) ? trim((string) $dados['pagamento']['metodo']) : null,
            'alertas' => $alertas,
            'payload_original' => $dados,
            'criado_no_app_em' => filled($dados['criado_em'] ?? null) ? Carbon::parse((string) $dados['criado_em']) : null,
        ];
    }

    /**
     * Linha traduzida em texto para a tela do simulador: produto, sabores
     * (com o rótulo da fração), adicionais e respostas, quantidade e o valor
     * da linha como o app cobrou (sem o rateio do desconto).
     *
     * @return LinhaResumo
     */
    private function resumo(LinhaPrecificada $linha): array
    {
        $atributos = $linha->atributos;
        $sabores = array_map(
            fn (array $sabor): string => $sabor['rotulo'] !== '' ? "{$sabor['nome']} ({$sabor['rotulo']})" : $sabor['nome'],
            $atributos['item_pedido_sabores'] ?? [],
        );
        $adicionais = array_map(fn (array $adicional): string => "Adicional: {$adicional['nome']}", $linha->adicionais);
        $respostas = array_map(
            fn (array $resposta): string => $resposta['pergunta'].': '.implode(', ', array_column($resposta['opcoes'], 'nome')),
            $atributos['item_pedido_respostas'] ?? [],
        );

        return [
            'produto' => $linha->produto->nomeExibicao(),
            'sabores' => $sabores,
            'opcoes' => [...$respostas, ...$adicionais],
            'quantidade' => $linha->quantidade(),
            'valor' => round($linha->valor(), 2),
            'observacao' => $atributos['item_pedido_observacao'] ?? null,
        ];
    }

    /**
     * D20: rateia o desconto do app nas linhas, proporcional ao valor de cada
     * uma, em centavos e com a sobra do arredondamento na última linha que
     * tem valor (o que não couber nela volta para as anteriores, sem deixar
     * linha negativa).
     *
     * Segue a semântica de ItensPedido::calcularLinha e TotaisPedido::paraItens:
     * o desconto vai para `item_pedido_desconto` (e por unidade em
     * `item_pedido_desconto_unitario`) e sai de `item_pedido_valor`, que é
     * líquido. Assim o pedido fica com `pedido_valor_itens` = subtotal,
     * `pedido_valor_desconto` = desconto e `pedido_valor_total` = subtotal −
     * desconto (o que o cliente pagou sem a taxa de entrega do app).
     *
     * O desconto por unidade é arredondado a centavos; com quantidade que não
     * divide o desconto, `item_pedido_desconto` (que vale para os totais) fica
     * com o valor exato. O item de pedido externo não é reprecificado (D21).
     *
     * @param  list<LinhaPrecificada>  $linhas
     * @return list<LinhaPrecificada>
     */
    private function ratearDesconto(array $linhas, float $desconto): array
    {
        $valores = array_map(fn (LinhaPrecificada $linha): int => max(0, (int) round($linha->valor() * 100)), $linhas);
        $soma = array_sum($valores);
        $descontoCentavos = min((int) round($desconto * 100), $soma);

        if ($descontoCentavos <= 0) {
            return $linhas;
        }

        $comValor = array_keys(array_filter($valores, fn (int $valor): bool => $valor > 0));
        $ultima = end($comValor);
        $partes = array_fill_keys(array_keys($valores), 0);

        foreach ($valores as $indice => $valor) {
            if ($indice !== $ultima) {
                $partes[$indice] = intdiv($descontoCentavos * $valor, $soma);
            }
        }

        $partes[$ultima] = $descontoCentavos - array_sum($partes);
        $excedente = max(0, $partes[$ultima] - $valores[$ultima]);
        $partes[$ultima] -= $excedente;

        foreach (array_reverse(array_keys($valores)) as $indice) {
            if ($excedente <= 0) {
                break;
            }

            $folga = min($excedente, $valores[$indice] - $partes[$indice]);
            $partes[$indice] += $folga;
            $excedente -= $folga;
        }

        return array_map(
            fn (LinhaPrecificada $linha, int $indice): LinhaPrecificada => $this->comDesconto($linha, $partes[$indice]),
            $linhas,
            array_keys($linhas),
        );
    }

    private function comDesconto(LinhaPrecificada $linha, int $descontoCentavos): LinhaPrecificada
    {
        if ($descontoCentavos === 0) {
            return $linha;
        }

        $desconto = $descontoCentavos / 100;
        $quantidade = $linha->quantidade();

        return new LinhaPrecificada([
            ...$linha->atributos,
            'item_pedido_desconto' => $desconto,
            'item_pedido_desconto_unitario' => $quantidade > 0 ? round($desconto / $quantidade, 2) : $desconto,
            'item_pedido_valor' => round($linha->valor() - $desconto, 2),
        ], $linha->adicionais, $linha->produto);
    }

    /**
     * Rede de segurança: o total gravado tem de ser o que o app cobrou pelos
     * itens (subtotal − desconto). Se não for, a transação inteira desfaz.
     *
     * @param  array<string, mixed>  $dados
     */
    private function conferirTotal(float $total, array $dados): void
    {
        $esperado = (float) $dados['valores']['subtotal'] - (float) ($dados['valores']['desconto'] ?? 0);

        if (abs((int) round($total * 100) - (int) round($esperado * 100)) > self::TOLERANCIA_CENTAVOS) {
            throw new RuntimeException(sprintf(
                'Total do pedido do app %s (R$ %.2f) diferente de subtotal − desconto (R$ %.2f).',
                $dados['id_externo'],
                $total,
                $esperado,
            ));
        }
    }

    private function descricaoPagamento(CanalIntegracao $canal, ?string $metodo): string
    {
        return "Pago online – {$canal->nome}".($metodo !== null ? " ({$metodo})" : '');
    }
}

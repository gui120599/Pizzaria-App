<?php

namespace App\Services;

use App\Enums\CanalPromocaoDescontoEnum;
use App\Enums\ModoCupomEnum;
use App\Enums\ModoOutrasPromocoesEnum;
use App\Exceptions\CupomInvalidoException;
use App\Models\ItensPedido;
use App\Models\ItensVenda;
use App\Models\PagamentosVenda;
use App\Models\Pedido;
use App\Models\Produto;
use App\Models\PromocaoDescontoPedido;
use App\Models\Venda;
use App\Support\RateioCentavos;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Promoção "Desconto no Pedido" (ex.: 5% em qualquer pedido).
 *
 * O desconto é rateado em centavos nas linhas (`item_pedido_desconto_promo_pedido`)
 * e `item_pedido_valor` já sai líquido dele, então venda, NFC-e, caixa e Stone
 * herdam o valor certo via ItensPedido::descontoTotal(). Ordem de cálculo:
 * combo → este desconto → cupom (o cupom incide sobre o que sobrou).
 *
 * O pedido guarda QUAL promoção vale para ele (`pedido_promocao_desconto_id`),
 * decidida no envio/confirmação por canal, entrega, pagamento e vigência.
 * Edições depois mantêm o vínculo, mesmo fora do horário: o cliente pediu
 * dentro dele. O valor é refeito a cada mudança de itens (reaplicar()).
 */
class PromocaoDescontoPedidoService
{
    /**
     * Regra pura, usada pelo pedido gravado, pela venda do PDV e pelas prévias.
     *
     * Cada linha traz o valor líquido depois do combo e antes deste desconto e
     * do cupom (`base`), os produtos que ela consome e se está em outra
     * promoção. Cortesia não entra (quem chama já a deixa de fora).
     *
     * @param  array<int|string, array{base: float, produtos: list<int>, em_promocao: bool}>  $linhas
     * @return array{total: float, partes: array<int|string, float>, falta_para_minimo: ?float}
     */
    public function calcular(array $linhas, PromocaoDescontoPedido $promocao, bool $temCupom = false): array
    {
        $zerado = ['total' => 0.0, 'partes' => array_fill_keys(array_keys($linhas), 0.0), 'falta_para_minimo' => null];

        if ($linhas === []) {
            return $zerado;
        }

        $somaPedido = (int) array_sum(array_map(fn (array $linha): int => self::centavos($linha['base']), $linhas));
        $minimo = self::centavos($promocao->pdp_valor_minimo_pedido);

        if ($minimo > 0 && $somaPedido < $minimo) {
            return ['falta_para_minimo' => round(($minimo - $somaPedido) / 100, 2)] + $zerado;
        }

        if ($temCupom && in_array($promocao->pdp_modo_cupom, [ModoCupomEnum::SUBSTITUI, ModoCupomEnum::MAIOR], true)) {
            return $zerado;
        }

        $modo = $promocao->pdp_modo_outras_promocoes ?? ModoOutrasPromocoesEnum::ACUMULA;
        $temItemEmPromocao = collect($linhas)->contains(fn (array $linha): bool => $linha['em_promocao']);

        if ($modo === ModoOutrasPromocoesEnum::NAO_APLICA && $temItemEmPromocao) {
            return $zerado;
        }

        $categorias = $promocao->restringeProdutos() ? $this->categoriasDosProdutos($linhas) : [];
        $pesos = [];

        foreach ($linhas as $chave => $linha) {
            if ($modo === ModoOutrasPromocoesEnum::SO_PRECO_CHEIO && $linha['em_promocao']) {
                continue;
            }

            if (! $this->linhaNoEscopo($linha['produtos'], $promocao, $categorias)) {
                continue;
            }

            $base = self::centavos($linha['base']);

            if ($base > 0) {
                $pesos[$chave] = $base;
            }
        }

        $base = (int) array_sum($pesos);

        if ($base <= 0) {
            return $zerado;
        }

        $desconto = $promocao->ehPercentual()
            ? (int) round($base * (float) $promocao->pdp_valor_desconto / 100)
            : self::centavos($promocao->pdp_valor_desconto);

        $teto = self::centavos($promocao->pdp_teto_desconto);

        if ($teto > 0) {
            $desconto = min($desconto, $teto);
        }

        $desconto = max(0, min($desconto, $base));
        $rateio = RateioCentavos::ratearProporcional($desconto, $pesos);

        $partes = $zerado['partes'];

        foreach ($rateio as $chave => $centavos) {
            $partes[$chave] = $centavos / 100;
        }

        return ['total' => $desconto / 100, 'partes' => $partes, 'falta_para_minimo' => null];
    }

    /**
     * Linha de pedido no formato de calcular(); null para cortesia ou item
     * fora do pedido. A base é o valor depois do combo (sem esta parte e sem
     * a do cupom), igual à base do CupomPedidoService.
     *
     * @return array{base: float, produtos: list<int>, em_promocao: bool}|null
     */
    public static function linhaDoItem(ItensPedido $item): ?array
    {
        if ($item->item_pedido_cortesia || ($item->item_pedido_status ?? 'INSERIDO') !== 'INSERIDO') {
            return null;
        }

        return [
            'base' => round((float) $item->item_pedido_valor + (float) $item->item_pedido_desconto_promo_pedido + (float) $item->item_pedido_desconto_cupom, 2),
            'produtos' => self::produtosDoItem($item),
            'em_promocao' => self::itemEmPromocao($item),
        ];
    }

    /**
     * Relâmpago, combo, Promoção Adicional (gatilho com preço especial ou
     * oferta) ou preço promocional do produto.
     */
    public static function itemEmPromocao(ItensPedido $item): bool
    {
        if ($item->item_pedido_promocao_id
            || $item->item_pedido_promocao_adicional_regra_id
            || $item->item_pedido_origem_id
            || (float) $item->item_pedido_desconto_combo > 0) {
            return true;
        }

        if (! $item->item_pedido_cortesia && (float) $item->item_pedido_desconto > 0) {
            return true;
        }

        return collect($item->sabores())->contains(fn (array $sabor): bool => ! empty($sabor['promocao_adicional_regra_id'])
            || (float) ($sabor['desconto_unitario'] ?? 0) > 0);
    }

    /** @return list<int> */
    public static function produtosDoItem(ItensPedido $item): array
    {
        $produtos = array_keys($item->consumosPorProduto());

        if ($item->item_pedido_produto_id) {
            $produtos[] = (int) $item->item_pedido_produto_id;
        }

        return array_values(array_unique(array_map('intval', $produtos)));
    }

    /**
     * Promoções vigentes que valem neste canal, entrega e pagamento, em ordem.
     * `$opcoesPagamentoIds` null = forma ainda não escolhida (prévia).
     *
     * @param  list<int>|null  $opcoesPagamentoIds
     * @return Collection<int, PromocaoDescontoPedido>
     */
    public function elegiveis(?CanalPromocaoDescontoEnum $canal, ?int $opcaoEntregaId, ?array $opcoesPagamentoIds, ?CarbonInterface $momento = null): Collection
    {
        if ($canal === null) {
            return collect();
        }

        return PromocaoDescontoPedido::query()
            ->vigente($momento)
            ->with(['opcoesPagamento', 'produtos', 'categorias'])
            ->orderBy('pdp_ordem')
            ->orderBy('id')
            ->get()
            ->filter(fn (PromocaoDescontoPedido $promocao): bool => $promocao->valeNoCanal($canal)
                && $promocao->valeNaEntrega($opcaoEntregaId)
                && $promocao->pagamentoAceito($opcoesPagamentoIds))
            ->values();
    }

    /**
     * Qual promoção vale para o pedido. Com mais de uma elegível, fica a que
     * dá o maior desconto nas linhas informadas (sem linhas: a primeira na ordem).
     *
     * @param  list<int>|null  $opcoesPagamentoIds
     * @param  array<int|string, array{base: float, produtos: list<int>, em_promocao: bool}>  $linhas
     */
    public function escolher(?CanalPromocaoDescontoEnum $canal, ?int $opcaoEntregaId, ?array $opcoesPagamentoIds, ?CarbonInterface $momento = null, array $linhas = [], bool $temCupom = false): ?PromocaoDescontoPedido
    {
        $elegiveis = $this->elegiveis($canal, $opcaoEntregaId, $opcoesPagamentoIds, $momento);

        if ($elegiveis->count() <= 1 || $linhas === []) {
            return $elegiveis->first();
        }

        return $elegiveis
            ->sortByDesc(fn (PromocaoDescontoPedido $promocao): float => $this->calcular($linhas, $promocao, $temCupom)['total'])
            ->first();
    }

    /**
     * Decide a promoção do pedido pelo canal (origem), entrega e formas de
     * pagamento informadas, grava o vínculo e refaz o rateio.
     *
     * @param  list<int>|null  $opcoesPagamentoIds  [] = sem forma definida / fiado
     */
    public function vincularPorRegras(Pedido $pedido, ?array $opcoesPagamentoIds, ?CarbonInterface $momento = null): ?PromocaoDescontoPedido
    {
        if ($pedido->ehDeAppParceiro()) {
            return null;
        }

        $linhas = $this->linhasDoPedido($pedido);

        $promocao = $this->escolher(
            CanalPromocaoDescontoEnum::deOrigem($pedido->pedido_origem),
            $pedido->pedido_opcaoentrega_id ? (int) $pedido->pedido_opcaoentrega_id : null,
            $pedido->pedido_fiado ? [] : $opcoesPagamentoIds,
            $momento,
            $linhas,
            $pedido->pedido_cupom_id !== null,
        );

        $this->vincular($pedido, $promocao);

        return $promocao;
    }

    /** Grava (ou tira, com null) a promoção do pedido e refaz o rateio. */
    public function vincular(Pedido $pedido, ?PromocaoDescontoPedido $promocao): void
    {
        $id = $promocao?->id;

        if ((int) $pedido->pedido_promocao_desconto_id !== (int) $id || ($id === null && $pedido->pedido_promocao_desconto_id !== null)) {
            Pedido::whereKey($pedido->id)->update(['pedido_promocao_desconto_id' => $id]);
            $pedido->pedido_promocao_desconto_id = $id;
            $pedido->unsetRelation('promocaoDesconto');
        }

        $this->reaplicar($pedido);
    }

    /**
     * Refaz o rateio sobre as linhas atuais do pedido. Linhas já vendidas
     * ficam congeladas e a redistribuição só mexe nas livres (como o cupom).
     * Sem vínculo, devolve o valor cheio às linhas livres. Idempotente.
     * Chamar dentro da transação que altera os itens.
     */
    public function reaplicar(Pedido $pedido): void
    {
        $itens = ItensPedido::where('item_pedido_pedido_id', $pedido->id)
            ->where('item_pedido_status', 'INSERIDO')
            ->lockForUpdate()
            ->get();

        $promocao = $pedido->pedido_promocao_desconto_id && ! $pedido->ehDeAppParceiro()
            ? PromocaoDescontoPedido::withTrashed()->with(['opcoesPagamento', 'produtos', 'categorias'])->find($pedido->pedido_promocao_desconto_id)
            : null;

        $linhas = [];

        foreach ($itens as $item) {
            $linha = self::linhaDoItem($item);

            if ($linha !== null) {
                $linhas[$item->id] = $linha;
            }
        }

        $partes = $promocao
            ? $this->calcular($linhas, $promocao, $pedido->pedido_cupom_id !== null)['partes']
            : [];

        // Linhas já vendidas mantêm a parte que têm; a diferença fica nas livres.
        $congelados = $itens->filter(fn (ItensPedido $item): bool => $item->item_pedido_venda_id !== null);
        $livres = $itens->filter(fn (ItensPedido $item): bool => $item->item_pedido_venda_id === null);

        if ($congelados->isNotEmpty()) {
            $total = (int) array_sum(array_map(fn (float $parte): int => self::centavos($parte), $partes));
            $parteCongelada = (int) $congelados->sum(fn (ItensPedido $item): int => self::centavos($item->item_pedido_desconto_promo_pedido));
            $pesosLivres = $livres
                ->filter(fn (ItensPedido $item): bool => ($partes[$item->id] ?? 0) > 0)
                ->mapWithKeys(fn (ItensPedido $item): array => [$item->id => self::centavos($linhas[$item->id]['base'] ?? 0)])
                ->all();
            $descontoLivre = max(0, min($total - $parteCongelada, (int) array_sum($pesosLivres)));

            $partes = array_map(fn (int $centavos): float => $centavos / 100, RateioCentavos::ratearProporcional($descontoLivre, $pesosLivres));
        }

        foreach ($livres as $item) {
            $this->gravarParte($item, isset($linhas[$item->id]) ? (float) ($partes[$item->id] ?? 0) : 0.0);
        }

        $this->atualizarInformativo($pedido);
    }

    /**
     * Linhas do pedido gravado no formato de calcular().
     *
     * @return array<int, array{base: float, produtos: list<int>, em_promocao: bool}>
     */
    public function linhasDoPedido(Pedido $pedido): array
    {
        $linhas = [];

        ItensPedido::where('item_pedido_pedido_id', $pedido->id)
            ->where('item_pedido_status', 'INSERIDO')
            ->get()
            ->each(function (ItensPedido $item) use (&$linhas): void {
                $linha = self::linhaDoItem($item);

                if ($linha !== null) {
                    $linhas[$item->id] = $linha;
                }
            });

        return $linhas;
    }

    /**
     * Desconto que a promoção daria no pedido gravado se não houvesse cupom
     * (regra "vale o maior" ao aplicar um cupom).
     */
    public function descontoSemCupom(Pedido $pedido): float
    {
        $promocao = $pedido->pedido_promocao_desconto_id
            ? PromocaoDescontoPedido::withTrashed()->with(['opcoesPagamento', 'produtos', 'categorias'])->find($pedido->pedido_promocao_desconto_id)
            : null;

        return $promocao ? $this->calcular($this->linhasDoPedido($pedido), $promocao)['total'] : 0.0;
    }

    /**
     * Linhas da sacola do cardápio (prévia, sem gravar) no formato de
     * calcular(): o combo previsto sai do valor e o brinde aceito vira uma
     * linha "em promoção" com o valor da oferta.
     *
     * @param  list<LinhaPrecificada>  $linhas
     * @param  array<int|string, int>  $comboPorLinha  índice => centavos (PlanoCombo::descontoPorLinha())
     * @return array<string, array{base: float, produtos: list<int>, em_promocao: bool}>
     */
    public static function linhasDaPrevia(array $linhas, array $comboPorLinha = []): array
    {
        $resultado = [];

        foreach (array_values($linhas) as $indice => $linhaPrecificada) {
            $item = $linhaPrecificada->previa();
            $combo = (int) ($comboPorLinha[(string) $indice] ?? 0) / 100;

            $item->item_pedido_desconto_combo = $combo;
            $item->item_pedido_valor = round((float) $item->item_pedido_valor - $combo, 2);

            $linha = self::linhaDoItem($item);

            if ($linha !== null) {
                $resultado[(string) $indice] = $linha;
            }

            if ($linhaPrecificada->oferta) {
                $resultado[$indice.':oferta'] = [
                    'base' => round((float) $linhaPrecificada->oferta->pao_valor_adicional, 2),
                    'produtos' => [(int) $linhaPrecificada->oferta->pao_produto_oferta_id],
                    'em_promocao' => true,
                ];
            }
        }

        return $resultado;
    }

    /**
     * Prévia para a sacola/checkout: a promoção que valeria e o desconto dela.
     *
     * @param  array<int|string, array{base: float, produtos: list<int>, em_promocao: bool}>  $linhas
     * @param  list<int>|null  $opcoesPagamentoIds  null = forma ainda não escolhida
     * @return array{promocao: ?PromocaoDescontoPedido, total: float, falta_para_minimo: ?float}
     */
    public function previa(?CanalPromocaoDescontoEnum $canal, ?int $opcaoEntregaId, ?array $opcoesPagamentoIds, array $linhas, bool $temCupom = false): array
    {
        $promocao = $this->escolher($canal, $opcaoEntregaId, $opcoesPagamentoIds, null, $linhas, $temCupom);

        if (! $promocao) {
            return ['promocao' => null, 'total' => 0.0, 'falta_para_minimo' => null];
        }

        $resultado = $this->calcular($linhas, $promocao, $temCupom);

        return ['promocao' => $promocao, 'total' => $resultado['total'], 'falta_para_minimo' => $resultado['falta_para_minimo']];
    }

    /**
     * Valor sobre o qual o cupom incide: com "acumula", o que sobrou depois
     * do desconto automático; nos outros modos o cupom substitui o automático.
     */
    public function baseParaCupom(?PromocaoDescontoPedido $promocao, float $valorPedido, float $descontoAutomatico): float
    {
        if ($promocao?->pdp_modo_cupom === ModoCupomEnum::ACUMULA) {
            return round(max(0.0, $valorPedido - $descontoAutomatico), 2);
        }

        return round($valorPedido, 2);
    }

    /**
     * "Vale o maior": cupom que dá desconto menor (ou igual) ao automático é
     * recusado e não é consumido.
     *
     * @throws CupomInvalidoException
     */
    public function exigirCupomMaior(?PromocaoDescontoPedido $promocao, float $descontoAutomatico, float $descontoCupom): void
    {
        if ($promocao?->pdp_modo_cupom !== ModoCupomEnum::MAIOR || $descontoAutomatico <= 0) {
            return;
        }

        if ($descontoAutomatico >= $descontoCupom) {
            throw new CupomInvalidoException(sprintf(
                'A promoção "%s" já dá um desconto maior (R$ %s). O cupom não foi aplicado.',
                $promocao->pdp_nome,
                number_format($descontoAutomatico, 2, ',', '.'),
            ));
        }
    }

    /**
     * PDV (venda direta no caixa): Desconto no Pedido só nas linhas avulsas
     * (lançadas direto no caixa). Linhas vindas de pedido ou mesa já trazem o
     * desconto do próprio pedido. A parte fica rastreada em
     * item_venda_desconto_promo_pedido, dentro de item_venda_desconto, e o
     * valor líquido e os tributos da linha acompanham.
     *
     * O vínculo (venda_promocao_desconto_id) fica enquanto as formas de
     * pagamento registradas valerem para a promoção; sem vínculo, escolhe a
     * vigente do canal PDV. `$formasAdicionais` = forma que está para ser
     * registrada (o desconto sai antes de gravar o pagamento).
     *
     * Chamar depois de mexer nas linhas e antes de VendaService::atualizarValoresdaVenda().
     *
     * @param  list<int>  $formasAdicionais
     */
    public function reaplicarNaVenda(Venda $venda, array $formasAdicionais = []): void
    {
        DB::transaction(function () use ($venda, $formasAdicionais): void {
            $itens = ItensVenda::with('produto')
                ->where('item_venda_venda_id', $venda->id)
                ->where('item_venda_status', 'INSERIDO')
                ->whereNotExists(fn ($query) => $query->select(DB::raw(1))
                    ->from('itens_pedidos')
                    ->whereColumn('itens_pedidos.item_pedido_item_venda_id', 'itens_vendas.id'))
                ->lockForUpdate()
                ->get()
                // Cortesia guarda a parte dentro do desconto: desfeita, volta como estava.
                ->reject(fn (ItensVenda $item): bool => (bool) $item->item_venda_cortesia);

            $formas = PagamentosVenda::where('pg_venda_venda_id', $venda->id)
                ->pluck('pg_venda_opcaopagamento_id')
                ->merge($formasAdicionais)
                ->filter()
                ->map(fn ($id): int => (int) $id)
                ->unique()
                ->values()
                ->all();
            $formas = $formas === [] ? null : $formas;

            $linhas = [];
            foreach ($itens as $item) {
                $linhas[$item->id] = [
                    'base' => round((float) $item->item_venda_valor + (float) $item->item_venda_desconto_promo_pedido, 2),
                    'produtos' => self::produtosDaLinhaVenda($item),
                    'em_promocao' => self::linhaVendaEmPromocao($item),
                ];
            }

            $promocao = $venda->venda_promocao_desconto_id
                ? PromocaoDescontoPedido::withTrashed()->with(['opcoesPagamento', 'produtos', 'categorias'])->find($venda->venda_promocao_desconto_id)
                : null;

            if ($promocao && ! $promocao->pagamentoAceito($formas)) {
                $promocao = null;
            }

            $promocao ??= $linhas === [] ? null : $this->escolher(CanalPromocaoDescontoEnum::PDV, null, $formas, null, $linhas);

            $partes = $promocao && $linhas !== [] ? $this->calcular($linhas, $promocao)['partes'] : [];

            foreach ($itens as $item) {
                $this->gravarParteNaVenda($item, (float) ($partes[$item->id] ?? 0));
            }

            if ((int) $venda->venda_promocao_desconto_id !== (int) $promocao?->id) {
                $venda->venda_promocao_desconto_id = $promocao?->id;
                $venda->save();
            }
        });
    }

    /**
     * Desconto no Pedido que a venda tem agora e a promoção dele.
     *
     * @return array{promocao: ?PromocaoDescontoPedido, total: float}
     */
    public function descontoDaVenda(?Venda $venda): array
    {
        if (! $venda?->venda_promocao_desconto_id) {
            return ['promocao' => null, 'total' => 0.0];
        }

        $total = round((float) ItensVenda::where('item_venda_venda_id', $venda->id)
            ->where('item_venda_status', 'INSERIDO')
            ->where('item_venda_cortesia', false)
            ->sum('item_venda_desconto_promo_pedido'), 2);

        return [
            'promocao' => PromocaoDescontoPedido::withTrashed()->with('opcoesPagamento')->find($venda->venda_promocao_desconto_id),
            'total' => $total,
        ];
    }

    /** @return list<int> */
    private static function produtosDaLinhaVenda(ItensVenda $item): array
    {
        $produtos = collect($item->sabores())->pluck('produto_id')->filter()->all();

        if ($item->item_venda_produto_id) {
            $produtos[] = (int) $item->item_venda_produto_id;
        }

        return array_values(array_unique(array_map('intval', $produtos)));
    }

    /** Linha avulsa em promoção: produto com preço promocional. */
    private static function linhaVendaEmPromocao(ItensVenda $item): bool
    {
        $produto = $item->produto;
        $promocional = (float) ($produto?->produto_preco_promocional ?? 0);

        return $produto !== null && $promocional > 0 && $promocional < (float) $produto->produto_preco_venda;
    }

    /** Grava a parte na linha da venda, com valor líquido, base de cálculo e tributos (como o desconto manual do PDV). */
    private function gravarParteNaVenda(ItensVenda $item, float $parte): void
    {
        $atual = round((float) $item->item_venda_desconto_promo_pedido, 2);
        $base = round((float) $item->item_venda_valor + $atual, 2);
        $parte = min(round($parte, 2), max(0.0, $base));

        if (abs($atual - $parte) < 0.001) {
            return;
        }

        $valor = round($base - $parte, 2);
        $produto = $item->produto;

        $item->item_venda_desconto_promo_pedido = $parte;
        $item->item_venda_desconto = max(0.0, round((float) $item->item_venda_desconto - $atual + $parte, 2));
        $item->item_venda_valor = $valor;
        $item->item_venda_valor_base_calculo = $valor;
        $item->item_venda_valor_icms = $valor * (float) ($produto?->produto_valor_percentual_icms ?? 0) / 100;
        $item->item_venda_valor_pis = $valor * (float) ($produto?->produto_valor_percentual_pis ?? 0) / 100;
        $item->item_venda_valor_cofins = $valor * (float) ($produto?->produto_valor_percentual_cofins ?? 0) / 100;
        $item->item_venda_valor_total_tributos = $item->item_venda_valor_icms + $item->item_venda_valor_pis + $item->item_venda_valor_cofins;
        $item->save();
    }

    /**
     * Grava a parte desta promoção e o valor líquido. A parte do cupom fica
     * como está (limitada ao que sobrou); o CupomPedidoService a refaz em seguida.
     */
    private function gravarParte(ItensPedido $item, float $parte): void
    {
        $atual = round((float) $item->item_pedido_desconto_promo_pedido, 2);
        $parte = round($parte, 2);

        if (abs($atual - $parte) < 0.001) {
            return;
        }

        $cupom = round((float) $item->item_pedido_desconto_cupom, 2);
        $base = round((float) $item->item_pedido_valor + $atual + $cupom, 2);
        $parte = min($parte, max(0.0, $base));
        $cupom = min($cupom, max(0.0, round($base - $parte, 2)));

        $item->update([
            'item_pedido_desconto_promo_pedido' => $parte,
            'item_pedido_desconto_cupom' => $cupom,
            'item_pedido_valor' => round($base - $parte - $cupom, 2),
        ]);
    }

    private function atualizarInformativo(Pedido $pedido): void
    {
        $soma = round((float) ItensPedido::where('item_pedido_pedido_id', $pedido->id)
            ->where('item_pedido_status', 'INSERIDO')
            ->sum('item_pedido_desconto_promo_pedido'), 2);

        if (abs((float) $pedido->pedido_valor_desconto_promocao - $soma) > 0.001) {
            Pedido::whereKey($pedido->id)->update(['pedido_valor_desconto_promocao' => $soma]);
        }

        $pedido->pedido_valor_desconto_promocao = $soma;
    }

    /**
     * @param  list<int>  $produtos
     * @param  array<int, ?int>  $categorias  produto => categoria
     */
    private function linhaNoEscopo(array $produtos, PromocaoDescontoPedido $promocao, array $categorias): bool
    {
        if (! $promocao->restringeProdutos()) {
            return true;
        }

        foreach ($produtos as $produtoId) {
            if ($promocao->valeParaProduto($produtoId, $categorias[$produtoId] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int|string, array{base: float, produtos: list<int>, em_promocao: bool}>  $linhas
     * @return array<int, ?int>
     */
    private function categoriasDosProdutos(array $linhas): array
    {
        $ids = array_values(array_unique(array_merge(...array_map(fn (array $linha): array => $linha['produtos'], array_values($linhas)))));

        if ($ids === []) {
            return [];
        }

        return Produto::withTrashed()
            ->whereKey($ids)
            ->pluck('produto_categoria_id', 'id')
            ->map(fn ($categoria): ?int => $categoria !== null ? (int) $categoria : null)
            ->all();
    }

    private static function centavos(mixed $valor): int
    {
        return (int) round((float) $valor * 100);
    }
}

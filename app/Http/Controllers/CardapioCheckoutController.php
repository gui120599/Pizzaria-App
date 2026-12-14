<?php

namespace App\Http\Controllers;

use App\Enums\CanalLancamentoEnum;
use App\Enums\CanalPromocaoDescontoEnum;
use App\Enums\PedidoOrigemEnum;
use App\Enums\StatusInfluenciadorEnum;
use App\Exceptions\ComboSaboresInvalidoException;
use App\Exceptions\CupomInvalidoException;
use App\Exceptions\EstoqueInsuficienteException;
use App\Exceptions\ItemIndisponivelException;
use App\Exceptions\PerguntaNaoRespondidaException;
use App\Exceptions\PromocaoAdicionalEsgotadaException;
use App\Exceptions\PromocaoIndisponivelException;
use App\Models\Cliente;
use App\Models\HorarioFuncionamento;
use App\Models\Influenciador;
use App\Models\OpcoesEntregas;
use App\Models\OpcoesPagamento;
use App\Models\Pedido;
use App\Notifications\CupomUtilizadoNotification;
use App\Rules\TelefoneBrasileiro;
use App\Services\ClienteResolverService;
use App\Services\CupomPedidoService;
use App\Services\CupomService;
use App\Services\ItemSolicitado;
use App\Services\LancamentoItemPedidoService;
use App\Services\LinhaPrecificada;
use App\Services\PromocaoCombo\PlanoCombo;
use App\Services\PromocaoCombo\PromocaoComboService;
use App\Services\PromocaoDescontoPedidoService;
use App\Services\PromocaoRelampagoService;
use App\Support\Telefone;
use App\Support\TotaisPedido;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class CardapioCheckoutController extends Controller
{
    /** Genérica de propósito: não revela se o código existe, está inativo ou esgotado. */
    public const MENSAGEM_CUPOM_INVALIDO = 'Cupom inválido ou indisponível.';

    /**
     * Prévia do desconto do cupom para o carrinho, sem gravar nada. O valor vem
     * dos itens precificados no servidor, nunca do navegador.
     */
    public function validarCupom(
        Request $request,
        LancamentoItemPedidoService $lancamento,
        CupomService $cupomService,
    ): JsonResponse {
        $request->validate([
            'codigo_cupom' => 'required|string|max:50',
            'telefone' => 'nullable|string|max:30',
            'opcao_pagamento_id' => 'nullable|integer|exists:opcoes_pagamentos,id',
            'opcao_entrega_id' => 'nullable|integer|exists:opcoes_entregas,id',
            'itens' => 'required|array|min:1',
            'itens.*.id' => 'required|integer|exists:produtos,id',
            'itens.*.qty' => 'required|integer|min:1|max:99',
            'itens.*.sabores' => 'nullable|array|min:2|max:6',
            'itens.*.sabores.*.id' => 'required|integer|exists:produtos,id',
            'itens.*.oferta_produto_id' => 'nullable|integer|exists:produtos,id',
            'itens.*.respostas' => 'nullable|array|max:20',
            'itens.*.respostas.*' => 'array|max:20',
            'itens.*.respostas.*.*' => 'integer',
            'itens.*.adicionais' => 'nullable|array|max:20',
            'itens.*.adicionais.*' => 'integer',
        ]);

        try {
            $linhas = collect($request->itens)
                ->map(fn (array $item) => $lancamento->precificar(
                    ItemSolicitado::doCarrinho($item),
                    CanalLancamentoEnum::CARDAPIO,
                    $request->integer('opcao_pagamento_id') ?: null,
                ))
                ->all();

            $cliente = app(ClienteResolverService::class)->buscarPorCelular((string) $request->string('telefone'));

            $plano = $this->planoCombo($linhas, $request->integer('opcao_entrega_id') ?: null);
            $somaLiquido = round($this->somaLiquido($linhas) - $plano->descontoTotalCentavos() / 100, 2);

            // Desconto no Pedido: com "acumula" o cupom incide sobre o que sobra dele.
            $descontoServico = app(PromocaoDescontoPedidoService::class);
            $linhasDesconto = PromocaoDescontoPedidoService::linhasDaPrevia($linhas, $plano->descontoPorLinha());
            $opcaoPagamentoId = $request->integer('opcao_pagamento_id') ?: null;
            $promocaoDesconto = $descontoServico->escolher(
                CanalPromocaoDescontoEnum::CARDAPIO,
                $request->integer('opcao_entrega_id') ?: null,
                $opcaoPagamentoId ? [$opcaoPagamentoId] : null,
                null,
                $linhasDesconto,
                true,
            );
            $descontoAutomatico = $promocaoDesconto ? $descontoServico->calcular($linhasDesconto, $promocaoDesconto)['total'] : 0.0;

            $resultado = $cupomService->validar((string) $request->string('codigo_cupom'), $descontoServico->baseParaCupom($promocaoDesconto, $somaLiquido, $descontoAutomatico), $cliente);
        } catch (CupomInvalidoException|ItemIndisponivelException|ComboSaboresInvalidoException|PerguntaNaoRespondidaException|PromocaoIndisponivelException) {
            return response()->json(['message' => self::MENSAGEM_CUPOM_INVALIDO], 422);
        }

        try {
            $descontoServico->exigirCupomMaior($promocaoDesconto, $descontoAutomatico, $resultado['valor_desconto']);
        } catch (CupomInvalidoException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'codigo' => $resultado['cupom']->cupom_codigo,
            'valor_desconto' => $resultado['valor_desconto'],
        ]);
    }

    /**
     * Promoções combo sobre as linhas precificadas (prévia, sem gravar): o
     * cupom e o frete mínimo olham o líquido já com o desconto delas.
     *
     * @param  array<int, LinhaPrecificada>  $linhas
     */
    private function planoCombo(array $linhas, ?int $opcaoEntregaId = null): PlanoCombo
    {
        $previas = [];

        foreach (array_values($linhas) as $indice => $linha) {
            $previa = $linha->previa();
            $previa->setAttribute('itens_oferta_count', $linha->oferta ? 1 : 0);
            $previas[(string) $indice] = $previa;
        }

        return app(PromocaoComboService::class)->planejar($previas, opcaoEntregaId: $opcaoEntregaId);
    }

    /**
     * Combo da prévia que não entrou no pedido gravado: a quantidade limitada
     * acabou enquanto o cliente finalizava. Vale o pedido gravado; o cliente
     * é avisado na tela de sucesso e na mensagem do WhatsApp.
     *
     * @return list<string>
     */
    private function avisosComboEsgotado(PlanoCombo $previsto, Pedido $pedido): array
    {
        $gravados = $pedido->combosAplicados()->get()->countBy('pca_promocao_combo_id');
        $avisos = [];

        foreach (collect($previsto->aplicacoes)->groupBy('promocaoId') as $promocaoId => $aplicacoes) {
            $faltaram = $aplicacoes->count() - ($gravados[$promocaoId] ?? 0);

            if ($faltaram > 0) {
                $avisos[] = "A promoção \"{$aplicacoes->first()->nome}\" esgotou enquanto você finalizava: "
                    .($faltaram === 1 ? '1 combo saiu' : "{$faltaram} combos saíram").' pelo preço normal.';
            }
        }

        return $avisos;
    }

    /**
     * Líquido das linhas precificadas, incluindo o valor das ofertas aceitas
     * (acréscimo, sem desconto).
     *
     * @param  array<int, LinhaPrecificada>  $linhas
     */
    private function somaLiquido(array $linhas): float
    {
        $soma = round(array_sum(array_map(fn (LinhaPrecificada $linha) => $linha->valor(), $linhas)), 2);
        $ofertas = round(array_sum(array_map(fn (LinhaPrecificada $linha) => (float) $linha->oferta?->pao_valor_adicional, $linhas)), 2);

        return round($soma + $ofertas, 2);
    }

    /**
     * Só reconhece o número completo (qualquer formato equivalente): trecho de
     * número não identifica ninguém nem expõe o cadastro de outra pessoa.
     */
    public function lookupCliente(Request $request, ClienteResolverService $clienteResolver)
    {
        $telefone = (string) $request->string('telefone');

        if (Telefone::canonico($telefone) === null) {
            return response()->json(['encontrado' => false]);
        }

        $cliente = $clienteResolver->buscarPorCelular($telefone);

        if (! $cliente) {
            return response()->json(['encontrado' => false]);
        }

        return response()->json([
            'encontrado' => true,
            'cliente_id' => $cliente->id,
            'nome' => $cliente->cliente_nome,
            'endereco' => $clienteResolver->enderecoEmTexto($cliente),
        ]);
    }

    public function buscarClientesPorNome(Request $request)
    {
        $termo = trim($request->string('nome'));

        if (mb_strlen($termo) < 2) {
            return response()->json(['clientes' => []]);
        }

        $clientes = Cliente::where('cliente_nome', 'like', "%{$termo}%")
            ->orderBy('cliente_nome')
            ->limit(15)
            ->get()
            ->map(fn (Cliente $cliente) => [
                'cliente_id' => $cliente->id,
                'nome' => $cliente->cliente_nome,
                'celular' => $cliente->cliente_celular,
                'endereco' => app(ClienteResolverService::class)->enderecoEmTexto($cliente),
            ]);

        return response()->json(['clientes' => $clientes]);
    }

    public function checkout(
        Request $request,
        LancamentoItemPedidoService $lancamento,
        ClienteResolverService $clienteResolver,
        CupomService $cupomService,
        CupomPedidoService $cupomPedidoService,
    ) {
        if (! HorarioFuncionamento::estaAberto()) {
            $proximo = HorarioFuncionamento::proximoHorario();
            $msg = 'Não estamos aceitando pedidos no momento.';
            if ($proximo) {
                $msg .= ' Voltamos '.$proximo.'.';
            }

            return response()->json(['message' => $msg], 422);
        }

        // Preço NÃO é aceito do cliente: o navegador informa apenas o que ele quer
        // comprar, e o servidor decide quanto custa (ver LancamentoItemPedidoService).
        $request->validate([
            'nome' => 'required|string|max:255',
            'telefone' => ['required', 'string', 'max:30', new TelefoneBrasileiro],
            'opcao_entrega_id' => 'required|integer|exists:opcoes_entregas,id',
            'pagamento_nome' => 'required|string|max:100',
            'opcao_pagamento_id' => 'nullable|integer|exists:opcoes_pagamentos,id',
            'troco_para' => 'nullable|numeric|min:0',
            // Mesmo limite de clientes.cliente_endereco, onde o endereço é guardado.
            'endereco' => 'nullable|string|max:255',
            'itens' => 'required|array|min:1',
            'itens.*.id' => 'required|integer|exists:produtos,id',
            'itens.*.qty' => 'required|integer|min:1|max:99',
            'itens.*.observacao' => 'nullable|string|max:500',
            // Teto real vem das opções de quantidade da categoria
            // (PrecificadorService::opcaoDoCombo); aqui só um limite de sanidade.
            'itens.*.sabores' => 'nullable|array|min:2|max:6',
            'itens.*.sabores.*.id' => 'required|integer|exists:produtos,id',
            // Só sinaliza QUAL produto o cliente escolheu entre as opções de
            // oferta do gatilho — o servidor decide se essa oferta existe, está
            // vigente, tem saldo e é permitida pela forma de pagamento (ver
            // PrecificadorService::regraAdicionalDoProduto()); nunca aceita
            // valor ou id de regra/oferta vindo do cliente.
            'itens.*.oferta_produto_id' => 'nullable|integer|exists:produtos,id',
            // Perguntas do item: pergunta_id => opções escolhidas. O servidor
            // confere se a pergunta vale para o item e se as opções são dela.
            'itens.*.respostas' => 'nullable|array|max:20',
            'itens.*.respostas.*' => 'array|max:20',
            'itens.*.respostas.*.*' => 'integer',
            // Adicionais escolhidos; o servidor só aceita os vinculados ao
            // produto (na pizza de sabores, a todos os sabores) e usa o valor do cadastro.
            'itens.*.adicionais' => 'nullable|array|max:20',
            'itens.*.adicionais.*' => 'integer',
            'codigo_cupom' => 'nullable|string|max:50',
        ], [
            'endereco.max' => 'O endereço de entrega pode ter no máximo 255 caracteres.',
        ]);

        $opcaoPagamentoId = $request->integer('opcao_pagamento_id') ?: null;

        $opcaoPagamento = $opcaoPagamentoId ? OpcoesPagamento::find($opcaoPagamentoId) : null;

        if ($opcaoPagamento?->ehCarteiraInfluenciador() || $opcaoPagamento?->ehForaDoCaixa()) {
            return response()->json(['message' => 'Forma de pagamento indisponível no cardápio.'], 422);
        }

        // Valida reCAPTCHA apenas se as chaves estiverem configuradas
        $secret = config('services.recaptcha.secret');
        if ($secret && $request->filled('recaptcha_token')) {
            $resp = Http::asForm()->post('https://www.google.com/recaptcha/api/siteverify', [
                'secret' => $secret,
                'response' => $request->recaptcha_token,
                'remoteip' => $request->ip(),
            ]);
            if (! ($resp->json('success'))) {
                return response()->json(['message' => 'Verificação de segurança falhou. Tente novamente.'], 422);
            }
        }

        // O carrinho inteiro é recusado se um item não puder ser vendido:
        // produto oculto do cardápio, combo de sabores inválido, estoque em modo
        // BLOQUEAR sem saldo ou limite por pedido de promoção excedido.
        try {
            $linhas = collect($request->itens)
                ->map(fn (array $item) => $lancamento->precificar(
                    ItemSolicitado::doCarrinho($item),
                    CanalLancamentoEnum::CARDAPIO,
                    $opcaoPagamentoId,
                ))
                ->all();

            $lancamento->validarEstoque($linhas);
            $lancamento->validarLimitesPromocao($linhas);
            $lancamento->validarLimitesOferta($linhas, opcaoEntregaId: (int) $request->opcao_entrega_id);
            app(PromocaoRelampagoService::class)->exigirEntregaPermitida(
                array_map(fn (LinhaPrecificada $linha) => $linha->atributos['item_pedido_promocao_id'] ?? null, $linhas),
                (int) $request->opcao_entrega_id,
            );
        } catch (EstoqueInsuficienteException $e) {
            return response()->json(['message' => 'Item sem estoque suficiente: '.$e->getMessage()], 422);
        } catch (ItemIndisponivelException|ComboSaboresInvalidoException|PerguntaNaoRespondidaException|PromocaoIndisponivelException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        // Brinde pedido pelo cliente que já não está disponível (teto da
        // campanha ou da oferta acabou enquanto ele montava o carrinho): o
        // item segue sem o brinde e o cliente fica sabendo. índice => aviso.
        $semBrinde = [];

        foreach ($linhas as $indice => $linha) {
            if (! empty($request->itens[$indice]['oferta_produto_id']) && ! $linha->oferta) {
                $semBrinde[$indice] = "O brinde de {$linha->produto->produto_descricao} não está mais disponível e não foi incluído.";
            }
        }

        // Busca ou cria o cliente
        $cliente = $clienteResolver->resolverOuCriar([
            'nome' => $request->nome,
            'celular' => $request->telefone,
        ]);
        $clienteResolver->registrarEnderecoDoCardapio($cliente, $request->endereco);

        // Monta descrição do pagamento
        $descricaoPagamento = $request->pagamento_nome;
        $observacaoPagamento = null;
        if ($request->filled('troco_para') && $request->troco_para > 0) {
            $observacaoPagamento = 'Troco para R$ '.number_format($request->troco_para, 2, ',', '.');
        }

        // Totais derivados das próprias linhas (total == soma exata dos itens),
        // incluindo o valor das ofertas aceitas (sem desconto — é acréscimo).
        // Promoção combo: o desconto é rateado nas linhas quando elas são
        // gravadas (TotaisPedidoService::recalcular); aqui só entra na base do
        // cupom e do frete mínimo.
        $comboPrevisto = $this->planoCombo($linhas, (int) $request->opcao_entrega_id);
        $descontoCombo = $comboPrevisto->descontoTotalCentavos() / 100;
        $somaLiquido = round($this->somaLiquido($linhas) - $descontoCombo, 2);
        $totalDesconto = round(array_sum(array_map(fn (LinhaPrecificada $linha) => $linha->desconto(), $linhas)) + $descontoCombo, 2);
        $totalBruto = round($somaLiquido + $totalDesconto, 2);

        // Desconto no Pedido (ex.: 5%): a promoção vigente do cardápio para
        // esta entrega e forma de pagamento. O rateio nas linhas acontece quando
        // elas são gravadas (TotaisPedidoService::recalcular), pelo vínculo.
        $descontoServico = app(PromocaoDescontoPedidoService::class);
        $linhasDesconto = PromocaoDescontoPedidoService::linhasDaPrevia($linhas, $comboPrevisto->descontoPorLinha());
        $promocaoDesconto = $descontoServico->escolher(
            CanalPromocaoDescontoEnum::CARDAPIO,
            (int) $request->opcao_entrega_id,
            $opcaoPagamentoId ? [$opcaoPagamentoId] : [],
            null,
            $linhasDesconto,
            $request->filled('codigo_cupom'),
        );
        $descontoAutomatico = $promocaoDesconto ? $descontoServico->calcular($linhasDesconto, $promocaoDesconto)['total'] : 0.0;
        $baseCupom = $descontoServico->baseParaCupom($promocaoDesconto, $somaLiquido, $descontoAutomatico);

        // Cupom de desconto: validação otimista antes da transação, só para dar
        // feedback rápido — a garantia real contra corrida em cupom de uso único
        // vem da revalidação com lock dentro da transação (ver CupomService).
        $cupomAplicado = null;
        $valorDescontoCupom = 0.0;

        if ($request->filled('codigo_cupom')) {
            try {
                $resultadoCupom = $cupomService->validar((string) $request->string('codigo_cupom'), $baseCupom, $cliente);
            } catch (CupomInvalidoException) {
                return response()->json(['message' => self::MENSAGEM_CUPOM_INVALIDO], 422);
            }

            try {
                $descontoServico->exigirCupomMaior($promocaoDesconto, $descontoAutomatico, $resultadoCupom['valor_desconto']);
            } catch (CupomInvalidoException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            $cupomAplicado = $resultadoCupom['cupom'];
            $valorDescontoCupom = $resultadoCupom['valor_desconto'];
        }

        // Calcula taxa de entrega
        $valorFrete = 0.0;
        $opcaoEntrega = OpcoesEntregas::find($request->opcao_entrega_id);
        if ($opcaoEntrega && $opcaoEntrega->opcaoentrega_valor_frete > 0) {
            if ($opcaoEntrega->opcaoentrega_min_valor_frete <= 0 || $somaLiquido < $opcaoEntrega->opcaoentrega_min_valor_frete) {
                $valorFrete = (float) $opcaoEntrega->opcaoentrega_valor_frete;
            }
        }

        // Referência do link /r/{slug} (cookie): só métrica, não dá comissão sem cupom.
        $influenciadorRefId = Influenciador::query()
            ->whereKey((int) $request->cookie(ReferenciaInfluenciadorController::COOKIE))
            ->where('influenciador_status', StatusInfluenciadorEnum::ATIVO)
            ->value('id');

        // Pedido, itens e débito do saldo promocional numa transação só: se a
        // última pizza da promoção acabar aqui, nada é gravado.
        try {
            $pedido = DB::transaction(function () use (
                $linhas, $lancamento, $request, $cliente, $descricaoPagamento,
                $observacaoPagamento, $totalBruto, $totalDesconto, $valorFrete, $somaLiquido,
                $cupomAplicado, $valorDescontoCupom, $cupomService, $cupomPedidoService, $opcaoEntrega, $influenciadorRefId,
                $promocaoDesconto, $baseCupom, &$semBrinde
            ) {
                if ($cupomAplicado) {
                    $cupomService->consumir($cupomAplicado, $baseCupom, $cliente);
                }

                $pedido = Pedido::create([
                    'pedido_cliente_id' => $cliente->id,
                    'pedido_opcaoentrega_id' => $request->opcao_entrega_id,
                    'pedido_endereco_entrega' => $request->endereco ?? null,
                    'pedido_descricao_pagamento' => $descricaoPagamento,
                    'pedido_observacao_pagamento' => $observacaoPagamento,
                    'pedido_valor_itens' => $totalBruto,
                    'pedido_valor_desconto' => $totalDesconto,
                    'pedido_cupom_id' => $cupomAplicado?->id,
                    'pedido_influenciador_ref_id' => $influenciadorRefId,
                    'pedido_valor_desconto_cupom' => $valorDescontoCupom,
                    'pedido_promocao_desconto_id' => $promocaoDesconto?->id,
                    'pedido_valor_frete' => $valorFrete,
                    'pedido_valor_total' => round(max(0, $somaLiquido - $valorDescontoCupom + $valorFrete), 2),
                    'pedido_status' => 'INICIADO',
                    'pedido_origem' => PedidoOrigemEnum::CARDAPIO,
                    'pedido_datahora_abertura' => now(),
                ]);

                // Concessão parcial: se o teto da campanha acabar no meio do
                // pedido (ex.: restava 1 brinde e vieram 2 pizzas), as primeiras
                // linhas levam o brinde e as demais seguem sem ele, anotado no item.
                $valorBrindesNaoConcedidos = 0.0;

                foreach ($linhas as $indice => $linha) {
                    $item = $lancamento->gravar($pedido->id, $linha);

                    try {
                        $lancamento->gravarOferta($pedido->id, $item, $linha);
                    } catch (PromocaoAdicionalEsgotadaException $e) {
                        $semBrinde[$indice] = $e->getMessage();
                        $valorBrindesNaoConcedidos += (float) $linha->oferta?->pao_valor_adicional;
                    }

                    if (isset($semBrinde[$indice])) {
                        $item->update([
                            'item_pedido_observacao' => trim(($item->item_pedido_observacao ? $item->item_pedido_observacao.' | ' : '').'SEM BRINDE: '.$semBrinde[$indice]),
                        ]);
                    }
                }

                if ($cupomAplicado) {
                    // O desconto vai para as linhas e o total passa a vir delas (a regra do
                    // frete mínimo olha o líquido já com o cupom).
                    $cupomPedidoService->aplicar($pedido, $cupomAplicado);
                }

                // O total vem sempre das linhas gravadas: elas já têm o combo, a
                // parte do cupom e só os brindes concedidos.
                $totais = TotaisPedido::paraItens(
                    $pedido->item_pedido_pedido_id()->where('item_pedido_status', 'INSERIDO')->get(),
                    $opcaoEntrega,
                );

                $pedido->update([
                    'pedido_valor_itens' => $totais['itens'],
                    'pedido_valor_desconto' => $totais['desconto'],
                    'pedido_valor_frete' => $totais['frete'],
                    'pedido_valor_total' => $totais['total'],
                ]);

                return $pedido;
            });
        } catch (PromocaoIndisponivelException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (CupomInvalidoException) {
            return response()->json(['message' => self::MENSAGEM_CUPOM_INVALIDO], 422);
        }

        // Fora da transação de propósito: notificação via HTTP não deve
        // segurar a conexão do banco esperando a Evolution API responder.
        if ($cupomAplicado?->influenciador) {
            $cupomAplicado->influenciador->notify(new CupomUtilizadoNotification($pedido));
        }

        $pedido->refresh();

        return response()->json([
            'pedido_id' => $pedido->id,
            'link_acompanhamento' => $pedido->linkAcompanhamento(),
            'cliente_id' => $cliente->id,
            'total_bruto' => (float) $pedido->pedido_valor_itens,
            'total_desconto' => (float) $pedido->pedido_valor_desconto,
            // Promoções combo aplicadas (tela de sucesso e mensagem do WhatsApp).
            'combos' => $pedido->combosAplicados()->get()->map(fn ($combo): array => [
                'nome' => $combo->pca_nome,
                'valor_cheio' => (float) $combo->pca_valor_cheio,
                'preco' => (float) $combo->pca_preco,
                'desconto' => (float) $combo->pca_desconto,
            ])->values(),
            // Itens (índice do carrinho) que seguiram sem o brinde, e por quê.
            'itens_sem_brinde' => array_keys($semBrinde),
            'avisos' => array_values(array_unique([...array_values($semBrinde), ...$this->avisosComboEsgotado($comboPrevisto, $pedido)])),
            'valor_desconto_cupom' => (float) $pedido->pedido_valor_desconto_cupom,
            // Desconto no Pedido (ex.: 5%) já rateado nos itens.
            'valor_desconto_promocao' => (float) $pedido->pedido_valor_desconto_promocao,
            'promocao_desconto_nome' => (float) $pedido->pedido_valor_desconto_promocao > 0 ? $promocaoDesconto?->pdp_nome : null,
            'valor_frete' => (float) $pedido->pedido_valor_frete,
            'total_final' => (float) $pedido->pedido_valor_total,
        ]);
    }
}

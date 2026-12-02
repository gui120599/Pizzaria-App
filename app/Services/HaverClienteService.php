<?php

namespace App\Services;

use App\Enums\FormaPagamento;
use App\Enums\StatusLancamento;
use App\Enums\TipoLancamento;
use App\Enums\TipoMovimentoHaverEnum;
use App\Exceptions\FinanceiroException;
use App\Exceptions\HaverClienteException;
use App\Models\Cliente;
use App\Models\ClienteHaverMovimento;
use App\Models\Lancamento;
use App\Models\PagamentosVenda;
use App\Models\User;
use App\Models\Venda;
use App\Services\Financeiro\RecebimentoFiadoService;
use App\Support\SaldoVenda;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * EM HAVER: crédito pré-pago do cliente — o estabelecimento já recebeu o
 * dinheiro e o cliente consome depois. É o oposto do fiado (consome primeiro,
 * paga depois) e não toca nos títulos nem no limite de crédito do fiado.
 *
 * Extrato append-only (ClienteHaverMovimento): saldo = soma dos movimentos.
 * Toda escrita trava a linha do cliente (lockForUpdate), confere o saldo e
 * grava na mesma transação; o saldo nunca fica negativo. Estornos são
 * movimentos inversos ligados ao original (chm_estorno_de_id, único).
 *
 * Contabilização em regime de caixa: o dinheiro conta como receita quando
 * entra (no pagamento a mais ou no adiantamento); o consumo não gera receita
 * nem entrada de caixa (ver SaldoVenda::pagoComHaver e os relatórios de fechamento).
 */
class HaverClienteService
{
    public const PERMISSAO_LANCAR = 'lancar:haver_cliente';

    public const PERMISSAO_AJUSTAR = 'ajustar:haver_cliente';

    public const PERMISSAO_ESTORNAR = 'estornar:haver_cliente';

    private const TOLERANCIA = 0.005;

    public function __construct(private readonly RecebimentoFiadoService $recebimentoFiado) {}

    public function saldo(Cliente|int $cliente): float
    {
        $id = $cliente instanceof Cliente ? $cliente->getKey() : $cliente;

        return round((float) ClienteHaverMovimento::where('chm_cliente_id', $id)->sum('chm_valor'), 2);
    }

    /** Total mantido em haver por todos os clientes (passivo com clientes). */
    public function totalEmHaver(): float
    {
        return round((float) ClienteHaverMovimento::sum('chm_valor'), 2);
    }

    /**
     * Transforma em haver do cliente o que a venda recebeu a mais que o total
     * (ex.: a maquininha cobrou o valor cheio de uma mesa já paga em parte).
     * Sem $valor, credita o excedente inteiro. Confere o excedente com a venda
     * travada, então dois cliques não creditam duas vezes; com $chave, repetir
     * a mesma operação devolve o movimento já gravado.
     *
     * @throws HaverClienteException
     */
    public function creditarExcedente(Venda $venda, Cliente $cliente, ?float $valor = null, ?User $usuario = null, ?string $observacao = null, ?string $chave = null): ClienteHaverMovimento
    {
        $this->exigirPermissao($usuario, self::PERMISSAO_LANCAR, 'gerar crédito em haver');

        return DB::transaction(function () use ($venda, $cliente, $valor, $usuario, $observacao, $chave): ClienteHaverMovimento {
            if ($chave !== null && ($existente = ClienteHaverMovimento::where('chm_chave_idempotencia', $chave)->first())) {
                return $existente;
            }

            $venda = Venda::whereKey($venda->id)->lockForUpdate()->firstOrFail();
            $this->travarCliente($cliente);

            if ($venda->venda_status === 'CANCELADA') {
                throw new HaverClienteException('A venda está cancelada: não há excedente a transformar em haver.');
            }

            $excedente = SaldoVenda::excedente($venda);
            $valor = round($valor ?? $excedente, 2);

            if ($valor <= 0) {
                throw new HaverClienteException('Esta venda não recebeu valor a mais que o total.');
            }

            if ($valor > $excedente + self::TOLERANCIA) {
                throw new HaverClienteException('O valor (R$ '.self::moeda($valor).') passa do excedente da venda (R$ '.self::moeda($excedente).').');
            }

            if ($venda->venda_cliente_id === null) {
                $venda->update(['venda_cliente_id' => $cliente->id]);
            }

            // Pagamento que "passou do ponto": o último da venda, para a origem ficar rastreável.
            $pagamentoOrigem = PagamentosVenda::where('pg_venda_venda_id', $venda->id)->latest('id')->first();

            $movimento = $this->gravar($cliente, TipoMovimentoHaverEnum::CREDITO_EXCEDENTE, $valor, [
                'chm_venda_id' => $venda->id,
                'chm_pagamento_venda_id' => $pagamentoOrigem?->id,
                'chm_sessao_caixa_id' => $venda->venda_sessao_caixa_id,
                'chm_opcaopagamento_id' => $pagamentoOrigem?->pg_venda_opcaopagamento_id,
                'chm_chave_idempotencia' => $chave,
                'chm_user_id' => $usuario?->id,
                'chm_observacao' => $observacao ?? "Recebido a mais na venda #{$venda->id}",
            ]);

            Log::info('Haver gerado do excedente da venda', [
                'venda_id' => $venda->id, 'cliente_id' => $cliente->id, 'valor' => $valor, 'movimento_id' => $movimento->id, 'usuario_id' => $usuario?->id,
            ]);

            return $movimento;
        });
    }

    /**
     * Cliente paga antes para consumir depois. O dinheiro entra pelo mesmo
     * trilho do recebimento de fiado (título a receber já quitado na hora, com
     * conta por forma e taxa de maquininha), então aparece no fechamento de
     * caixa e na contabilização sem código novo; o título nasce pago e não
     * entra nos débitos do cliente.
     *
     * @throws HaverClienteException
     */
    public function creditarAdiantamento(
        Cliente $cliente,
        float $valor,
        FormaPagamento $forma,
        ?int $sessaoCaixaId,
        ?User $usuario = null,
        ?string $observacao = null,
        ?int $cartaoId = null,
        ?string $numeroAutorizacaoCartao = null,
        ?int $maquininhaId = null,
    ): ClienteHaverMovimento {
        $this->exigirPermissao($usuario, self::PERMISSAO_LANCAR, 'receber adiantamento em haver');

        $valor = round($valor, 2);

        if ($valor <= 0) {
            throw new HaverClienteException('Informe um valor maior que zero.');
        }

        if (! $forma->entraNoCaixa()) {
            throw new HaverClienteException('O adiantamento precisa entrar no caixa (dinheiro, cartão ou Pix).');
        }

        try {
            return DB::transaction(function () use ($cliente, $valor, $forma, $sessaoCaixaId, $usuario, $observacao, $cartaoId, $numeroAutorizacaoCartao, $maquininhaId): ClienteHaverMovimento {
                $this->travarCliente($cliente);

                $titulo = Lancamento::create([
                    'tipo' => TipoLancamento::Receber,
                    'cliente_id' => $cliente->id,
                    'descricao' => "Adiantamento em haver — {$cliente->cliente_nome}",
                    'valor' => $valor,
                    'vencimento' => now()->toDateString(),
                    'status' => StatusLancamento::Pendente,
                ]);

                $this->recebimentoFiado->receber(
                    titulo: $titulo,
                    valor: $valor,
                    forma: $forma,
                    observacoes: 'Adiantamento em haver',
                    sessaoCaixaId: $sessaoCaixaId,
                    cartaoId: $cartaoId,
                    numeroAutorizacaoCartao: $numeroAutorizacaoCartao,
                    maquininhaId: $maquininhaId,
                );

                return $this->gravar($cliente, TipoMovimentoHaverEnum::CREDITO_ADIANTAMENTO, $valor, [
                    'chm_lancamento_id' => $titulo->id,
                    'chm_sessao_caixa_id' => $sessaoCaixaId,
                    'chm_user_id' => $usuario?->id,
                    'chm_observacao' => filled($observacao) ? trim($observacao) : 'Adiantamento ('.$forma->getLabel().')',
                ]);
            });
        } catch (FinanceiroException $e) {
            throw new HaverClienteException($e->getMessage(), previous: $e);
        }
    }

    /**
     * Debita o consumo do pagamento feito com a forma "Em haver". Chamado na
     * mesma transação que grava o PagamentosVenda.
     *
     * @throws HaverClienteException
     */
    public function debitarConsumo(Cliente $cliente, PagamentosVenda $pagamento, float $valor, ?User $usuario = null): ClienteHaverMovimento
    {
        $valor = round($valor, 2);

        if ($valor <= 0) {
            throw new HaverClienteException('O valor do consumo precisa ser maior que zero.');
        }

        return DB::transaction(function () use ($cliente, $pagamento, $valor, $usuario): ClienteHaverMovimento {
            $this->travarCliente($cliente);
            $saldo = $this->saldo($cliente);

            if ($valor > $saldo + self::TOLERANCIA) {
                throw new HaverClienteException('Saldo em haver insuficiente (disponível: R$ '.self::moeda($saldo).').');
            }

            return $this->gravar($cliente, TipoMovimentoHaverEnum::CONSUMO, -$valor, [
                'chm_venda_id' => $pagamento->pg_venda_venda_id,
                'chm_pagamento_venda_id' => $pagamento->id,
                'chm_opcaopagamento_id' => $pagamento->pg_venda_opcaopagamento_id,
                'chm_sessao_caixa_id' => Venda::whereKey($pagamento->pg_venda_venda_id)->value('venda_sessao_caixa_id'),
                'chm_user_id' => $usuario?->id ?? auth()->id(),
                'chm_observacao' => "Consumo na venda #{$pagamento->pg_venda_venda_id}",
            ]);
        });
    }

    /**
     * Devolve ao saldo o consumo de um pagamento (pagamento removido ou venda
     * cancelada). Idempotente: o estorno aponta para o consumo
     * (chm_estorno_de_id único) e só é gravado uma vez.
     */
    public function estornarDoPagamento(int $pagamentoId, ?string $motivo = null): void
    {
        DB::transaction(function () use ($pagamentoId, $motivo): void {
            $consumos = ClienteHaverMovimento::where('chm_pagamento_venda_id', $pagamentoId)
                ->where('chm_tipo', TipoMovimentoHaverEnum::CONSUMO->value)
                ->whereDoesntHave('estornadoPor')
                ->get();

            foreach ($consumos as $consumo) {
                $this->travarCliente($consumo->chm_cliente_id);

                if (ClienteHaverMovimento::where('chm_estorno_de_id', $consumo->id)->exists()) {
                    continue;
                }

                $this->gravar($consumo->chm_cliente_id, TipoMovimentoHaverEnum::ESTORNO_CONSUMO, -(float) $consumo->chm_valor, [
                    'chm_venda_id' => $consumo->chm_venda_id,
                    'chm_pagamento_venda_id' => $pagamentoId,
                    'chm_opcaopagamento_id' => $consumo->chm_opcaopagamento_id,
                    'chm_estorno_de_id' => $consumo->id,
                    'chm_observacao' => $motivo ?? "Pagamento #{$pagamentoId} removido",
                ]);
            }
        });
    }

    /**
     * Venda cancelada: devolve o consumo dos pagamentos e estorna o crédito que
     * o excedente dela gerou. Se o cliente já gastou esse crédito, recusa — o
     * cancelamento precisa ser tratado antes (motivoBloqueioCancelamento).
     * Sem $exigirSaldo (estorno pela maquininha, que não pode falhar), estorna
     * até o saldo que o cliente ainda tem e registra o que faltou no log.
     *
     * @throws HaverClienteException
     */
    public function estornarDaVenda(Venda $venda, ?string $motivo = null, bool $exigirSaldo = true): void
    {
        DB::transaction(function () use ($venda, $motivo, $exigirSaldo): void {
            PagamentosVenda::where('pg_venda_venda_id', $venda->id)
                ->pluck('id')
                ->each(fn (int $id) => $this->estornarDoPagamento($id, "Venda #{$venda->id} cancelada"));

            $descricao = "Venda #{$venda->id} cancelada".($motivo ? ": {$motivo}" : '');

            foreach ($this->creditosAtivosDaVenda($venda) as $credito) {
                if ($exigirSaldo) {
                    $this->gravarEstornoDeCredito($credito, $descricao, null);

                    continue;
                }

                $this->travarCliente($credito->chm_cliente_id);
                $valor = min((float) $credito->chm_valor, max(0.0, $this->saldo($credito->chm_cliente_id)));

                if ($valor < (float) $credito->chm_valor - self::TOLERANCIA) {
                    Log::warning('Venda cancelada com haver já consumido: estornado só o saldo disponível', [
                        'venda_id' => $venda->id, 'credito_id' => $credito->id, 'credito' => (float) $credito->chm_valor, 'estornado' => $valor,
                    ]);
                }

                if ($valor > self::TOLERANCIA) {
                    $this->gravar($credito->chm_cliente_id, TipoMovimentoHaverEnum::ESTORNO_CREDITO, -$valor, [
                        'chm_venda_id' => $venda->id,
                        'chm_estorno_de_id' => $credito->id,
                        'chm_observacao' => $descricao,
                    ]);
                }
            }
        });
    }

    /**
     * Motivo que impede cancelar a venda por causa do haver (null = pode).
     * O crédito gerado pelo excedente só volta se o cliente ainda tiver o saldo.
     */
    public function motivoBloqueioCancelamento(Venda $venda): ?string
    {
        foreach ($this->creditosAtivosDaVenda($venda)->groupBy('chm_cliente_id') as $clienteId => $creditos) {
            $valor = round((float) $creditos->sum('chm_valor'), 2);
            $saldo = $this->saldo((int) $clienteId);

            if ($saldo + self::TOLERANCIA < $valor) {
                return 'O excedente desta venda virou haver (R$ '.self::moeda($valor).') e o cliente já usou parte dele (saldo R$ '.self::moeda($saldo).'). Trate o haver antes de cancelar.';
            }
        }

        return null;
    }

    /**
     * O estorno de um pagamento na maquininha reduziu o que a venda recebeu:
     * se o excedente que virou haver deixou de existir, estorna o crédito
     * correspondente (até o que o cliente ainda tem de saldo).
     */
    public function reconciliarCreditoComPagamentos(Venda $venda): void
    {
        DB::transaction(function () use ($venda): void {
            $venda = Venda::whereKey($venda->id)->lockForUpdate()->first();
            $semCobertura = round(SaldoVenda::haverGerado($venda) - max(0.0, (float) $venda->venda_valor_pago - (float) $venda->venda_valor_total), 2);

            if ($semCobertura <= self::TOLERANCIA) {
                return;
            }

            foreach ($this->creditosAtivosDaVenda($venda)->sortByDesc('id') as $credito) {
                if ($semCobertura <= self::TOLERANCIA) {
                    break;
                }

                $this->travarCliente($credito->chm_cliente_id);
                $valor = min((float) $credito->chm_valor, $semCobertura, max(0.0, $this->saldo($credito->chm_cliente_id)));

                if ($valor < (float) $credito->chm_valor - self::TOLERANCIA) {
                    Log::warning('Estorno na maquininha tirou o excedente que virou haver, mas o cliente já consumiu o crédito', [
                        'venda_id' => $venda->id, 'credito_id' => $credito->id, 'sem_cobertura' => $semCobertura, 'estornado' => $valor,
                    ]);
                }

                if ($valor <= self::TOLERANCIA) {
                    continue;
                }

                $this->gravar($credito->chm_cliente_id, TipoMovimentoHaverEnum::ESTORNO_CREDITO, -$valor, [
                    'chm_venda_id' => $venda->id,
                    'chm_estorno_de_id' => $credito->id,
                    'chm_observacao' => 'Estorno na maquininha: o valor pago a mais foi devolvido ao cliente',
                ]);

                $semCobertura = round($semCobertura - $valor, 2);
            }
        });
    }

    /**
     * Estorna um crédito lançado por engano. Só com saldo para cobrir: o que já
     * foi consumido não volta sozinho.
     *
     * @throws HaverClienteException
     */
    public function estornarCredito(ClienteHaverMovimento $credito, string $motivo, User $usuario): ClienteHaverMovimento
    {
        $this->exigirPermissao($usuario, self::PERMISSAO_ESTORNAR, 'estornar crédito em haver');
        $this->exigirMotivo($motivo);

        if (! $credito->chm_tipo->ehCredito()) {
            throw new HaverClienteException('Só se estorna um crédito (pago a mais ou adiantamento).');
        }

        return DB::transaction(fn (): ClienteHaverMovimento => $this->gravarEstornoDeCredito($credito, trim($motivo), $usuario));
    }

    /**
     * Ajuste manual (positivo ou negativo) com motivo. Nunca deixa o saldo negativo.
     *
     * @throws HaverClienteException
     */
    public function ajustar(Cliente $cliente, float $valor, string $motivo, User $usuario): ClienteHaverMovimento
    {
        $this->exigirPermissao($usuario, self::PERMISSAO_AJUSTAR, 'ajustar o haver');
        $this->exigirMotivo($motivo);

        $valor = round($valor, 2);

        if (abs($valor) < 0.01) {
            throw new HaverClienteException('O ajuste precisa ter valor diferente de zero.');
        }

        return DB::transaction(function () use ($cliente, $valor, $motivo, $usuario): ClienteHaverMovimento {
            $this->travarCliente($cliente);

            if ($valor < 0 && $this->saldo($cliente) + $valor < -self::TOLERANCIA) {
                throw new HaverClienteException('O ajuste deixaria o saldo em haver negativo.');
            }

            return $this->gravar($cliente, TipoMovimentoHaverEnum::AJUSTE, $valor, [
                'chm_user_id' => $usuario->id,
                'chm_observacao' => trim($motivo),
            ]);
        });
    }

    /** @throws HaverClienteException */
    private function gravarEstornoDeCredito(ClienteHaverMovimento $credito, string $motivo, ?User $usuario): ClienteHaverMovimento
    {
        $this->travarCliente($credito->chm_cliente_id);

        if (ClienteHaverMovimento::where('chm_estorno_de_id', $credito->id)->exists()) {
            throw new HaverClienteException('Este crédito já foi estornado.');
        }

        $valor = (float) $credito->chm_valor;
        $saldo = $this->saldo($credito->chm_cliente_id);

        if ($valor > $saldo + self::TOLERANCIA) {
            throw new HaverClienteException('O cliente já usou parte deste crédito (saldo R$ '.self::moeda($saldo).'): não é possível estornar R$ '.self::moeda($valor).'.');
        }

        return $this->gravar($credito->chm_cliente_id, TipoMovimentoHaverEnum::ESTORNO_CREDITO, -$valor, [
            'chm_venda_id' => $credito->chm_venda_id,
            'chm_lancamento_id' => $credito->chm_lancamento_id,
            'chm_estorno_de_id' => $credito->id,
            'chm_user_id' => $usuario?->id,
            'chm_observacao' => $motivo,
        ]);
    }

    /** @return Collection<int, ClienteHaverMovimento> */
    private function creditosAtivosDaVenda(Venda $venda)
    {
        return ClienteHaverMovimento::where('chm_venda_id', $venda->id)
            ->where('chm_tipo', TipoMovimentoHaverEnum::CREDITO_EXCEDENTE->value)
            ->whereDoesntHave('estornadoPor')
            ->get();
    }

    private function travarCliente(Cliente|int $cliente): void
    {
        Cliente::withTrashed()->whereKey($cliente instanceof Cliente ? $cliente->getKey() : $cliente)->lockForUpdate()->firstOrFail();
    }

    /** @param  array<string, mixed>  $atributos */
    private function gravar(Cliente|int $cliente, TipoMovimentoHaverEnum $tipo, float $valor, array $atributos): ClienteHaverMovimento
    {
        return ClienteHaverMovimento::create([
            ...$atributos,
            'chm_cliente_id' => $cliente instanceof Cliente ? $cliente->getKey() : $cliente,
            'chm_tipo' => $tipo,
            'chm_valor' => round($valor, 2),
            'chm_user_id' => $atributos['chm_user_id'] ?? auth()->id(),
        ]);
    }

    /** @throws HaverClienteException */
    private function exigirPermissao(?User $usuario, string $permissao, string $acao): void
    {
        if ($usuario !== null && ! $usuario->can($permissao)) {
            throw new HaverClienteException("Você não tem permissão para {$acao}.");
        }
    }

    /** @throws HaverClienteException */
    private function exigirMotivo(string $motivo): void
    {
        if (mb_strlen(trim($motivo)) < 5) {
            throw new HaverClienteException('Informe o motivo (mínimo de 5 caracteres).');
        }
    }

    private static function moeda(float $valor): string
    {
        return number_format($valor, 2, ',', '.');
    }
}

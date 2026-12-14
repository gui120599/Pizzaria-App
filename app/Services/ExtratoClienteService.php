<?php

namespace App\Services;

use App\Enums\StatusLancamento;
use App\Models\Cliente;
use App\Models\ClienteHaverMovimento;
use App\Models\Lancamento;
use App\Models\LancamentoPagamento;
use App\Models\Pedido;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Conta corrente do fiado de um cliente: cada título a receber (venda fiado
 * ou lançado à mão no Financeiro) entra como débito na data da compra e cada
 * recebimento dele como crédito na data do pagamento, com o saldo acumulado.
 * Título cancelado fica de fora; pagamento estornado é apagado e some daqui.
 * O saldo final bate com Cliente::saldoDevedor().
 *
 * O crédito EM HAVER (pré-pago) vem numa seção à parte, com saldo próprio.
 *
 * @phpstan-type Movimento array{data: Carbon, tipo: 'debito'|'credito', descricao: string, detalhe: ?string, debito: float, credito: float, saldo: float, lancamento: Lancamento}
 * @phpstan-type MovimentoHaver array{data: Carbon, descricao: string, detalhe: ?string, valor: float, saldo: float}
 */
class ExtratoClienteService
{
    /** @var Collection<int, Movimento>|null */
    private ?Collection $todos = null;

    /** @var Collection<int, MovimentoHaver>|null */
    private ?Collection $todosHaver = null;

    public function __construct(
        private readonly Cliente $cliente,
        private readonly CarbonInterface $de,
        private readonly CarbonInterface $ate,
    ) {}

    /** Saldo devedor no fim do dia anterior ao início do período. */
    public function saldoAnterior(): float
    {
        return round((float) ($this->todos()->filter(fn (array $movimento): bool => $movimento['data']->lt($this->inicio()))->last()['saldo'] ?? 0), 2);
    }

    /**
     * Movimentos do período, do mais antigo ao mais novo.
     *
     * @return Collection<int, Movimento>
     */
    public function movimentos(): Collection
    {
        return $this->todos()
            ->filter(fn (array $movimento): bool => $movimento['data']->between($this->inicio(), $this->fim()))
            ->values();
    }

    /**
     * @return array{saldo_anterior: float, debitos: float, creditos: float, saldo_final: float}
     */
    public function totais(): array
    {
        $movimentos = $this->movimentos();
        $debitos = round($movimentos->sum('debito'), 2);
        $creditos = round($movimentos->sum('credito'), 2);
        $saldoAnterior = $this->saldoAnterior();

        return [
            'saldo_anterior' => $saldoAnterior,
            'debitos' => $debitos,
            'creditos' => $creditos,
            'saldo_final' => round($saldoAnterior + $debitos - $creditos, 2),
        ];
    }

    /**
     * Todos os movimentos do cliente com o saldo acumulado desde o primeiro.
     * Na mesma data, a compra vem antes do pagamento dela.
     *
     * @return Collection<int, Movimento>
     */
    private function todos(): Collection
    {
        if ($this->todos !== null) {
            return $this->todos;
        }

        $lancamentos = Lancamento::receber()
            ->where('cliente_id', $this->cliente->getKey())
            ->where('status', '!=', StatusLancamento::Cancelado)
            ->with(['venda.pedidos', 'pagamentos'])
            ->get();

        $movimentos = $lancamentos->flatMap(fn (Lancamento $lancamento): array => [
            $this->debito($lancamento),
            ...$lancamento->pagamentos->map(fn (LancamentoPagamento $pagamento): array => $this->credito($lancamento, $pagamento)),
        ]);

        $saldo = 0.0;

        return $this->todos = $movimentos
            ->sortBy([
                fn (array $a, array $b): int => $a['data']->toDateString() <=> $b['data']->toDateString(),
                fn (array $a, array $b): int => ($a['tipo'] === 'credito') <=> ($b['tipo'] === 'credito'),
                fn (array $a, array $b): int => $a['data'] <=> $b['data'],
            ])
            ->map(function (array $movimento) use (&$saldo): array {
                $saldo = round($saldo + $movimento['debito'] - $movimento['credito'], 2);

                return $movimento + ['saldo' => $saldo];
            })
            ->values();
    }

    /** @return array{data: Carbon, tipo: 'debito', descricao: string, detalhe: ?string, debito: float, credito: float, lancamento: Lancamento} */
    private function debito(Lancamento $lancamento): array
    {
        $venda = $lancamento->venda_id !== null ? $lancamento->venda : null;
        $pedidos = $venda?->pedidos->sortBy('id')->map(fn (Pedido $pedido): string => '#'.$pedido->id)->implode(', ');

        return [
            'data' => Carbon::parse($venda?->venda_datahora_finalizada ?? $venda?->created_at ?? $lancamento->created_at),
            'tipo' => 'debito',
            'descricao' => $venda ? "Compra — Venda #{$venda->id}" : ($lancamento->descricao ?: "Título #{$lancamento->id}"),
            'detalhe' => collect([
                $pedidos ? 'Pedido '.$pedidos : null,
                $lancamento->vencimento ? 'vence '.$lancamento->vencimento->format('d/m/Y') : null,
            ])->filter()->implode(' · ') ?: null,
            'debito' => round((float) $lancamento->valor, 2),
            'credito' => 0.0,
            'lancamento' => $lancamento,
        ];
    }

    /** @return array{data: Carbon, tipo: 'credito', descricao: string, detalhe: ?string, debito: float, credito: float, lancamento: Lancamento} */
    private function credito(Lancamento $lancamento, LancamentoPagamento $pagamento): array
    {
        // data_pagamento é só a data: o horário do registro desempata pagamentos do mesmo dia.
        $data = Carbon::parse($pagamento->data_pagamento ?? $pagamento->created_at)
            ->setTimeFrom($pagamento->created_at ?? now());

        return [
            'data' => $data,
            'tipo' => 'credito',
            'descricao' => 'Pagamento — '.($lancamento->venda_id !== null ? "Venda #{$lancamento->venda_id}" : "Título #{$lancamento->id}"),
            'detalhe' => collect([$pagamento->forma_pagamento?->getLabel(), $pagamento->observacoes])->filter()->implode(' · ') ?: null,
            'debito' => 0.0,
            'credito' => round((float) $pagamento->valor, 2),
            'lancamento' => $lancamento,
        ];
    }

    /** Cliente com algum movimento EM HAVER, em qualquer data (sem isso, a seção nem aparece). */
    public function temHaver(): bool
    {
        return $this->todosHaver()->isNotEmpty();
    }

    /**
     * Movimentos EM HAVER (crédito pré-pago) do período, com o saldo acumulado.
     * É um saldo à parte, a favor do cliente: não abate o fiado.
     *
     * @return Collection<int, MovimentoHaver>
     */
    public function movimentosHaver(): Collection
    {
        return $this->todosHaver()
            ->filter(fn (array $movimento): bool => $movimento['data']->between($this->inicio(), $this->fim()))
            ->values();
    }

    /**
     * @return array{saldo_anterior: float, creditos: float, debitos: float, saldo_final: float}
     */
    public function totaisHaver(): array
    {
        $movimentos = $this->movimentosHaver();
        $saldoAnterior = round((float) ($this->todosHaver()->filter(fn (array $movimento): bool => $movimento['data']->lt($this->inicio()))->last()['saldo'] ?? 0), 2);
        $creditos = round($movimentos->where('valor', '>', 0)->sum('valor'), 2);
        $debitos = round(-$movimentos->where('valor', '<', 0)->sum('valor'), 2);

        return [
            'saldo_anterior' => $saldoAnterior,
            'creditos' => $creditos,
            'debitos' => $debitos,
            'saldo_final' => round($saldoAnterior + $creditos - $debitos, 2),
        ];
    }

    /**
     * Extrato append-only do haver (ClienteHaverMovimento): saldo = soma dos
     * movimentos, na ordem em que foram gravados.
     *
     * @return Collection<int, MovimentoHaver>
     */
    private function todosHaver(): Collection
    {
        if ($this->todosHaver !== null) {
            return $this->todosHaver;
        }

        $saldo = 0.0;

        return $this->todosHaver = ClienteHaverMovimento::where('chm_cliente_id', $this->cliente->getKey())
            ->with('opcaoPagamento')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(function (ClienteHaverMovimento $movimento) use (&$saldo): array {
                $valor = round((float) $movimento->chm_valor, 2);
                $saldo = round($saldo + $valor, 2);

                return [
                    'data' => Carbon::parse($movimento->created_at),
                    'descricao' => $movimento->chm_tipo->getLabel(),
                    'detalhe' => collect([
                        $movimento->chm_venda_id ? "Venda #{$movimento->chm_venda_id}" : null,
                        $movimento->opcaoPagamento?->opcaopag_nome,
                        $movimento->chm_observacao,
                    ])->filter()->implode(' · ') ?: null,
                    'valor' => $valor,
                    'saldo' => $saldo,
                ];
            });
    }

    /** "01/09/2026 a 03/12/2026", para o cabeçalho da impressão. */
    public function periodo(): string
    {
        return $this->inicio()->format('d/m/Y').' a '.$this->fim()->format('d/m/Y');
    }

    private function inicio(): CarbonInterface
    {
        return $this->de->copy()->startOfDay();
    }

    private function fim(): CarbonInterface
    {
        return $this->ate->copy()->endOfDay();
    }
}

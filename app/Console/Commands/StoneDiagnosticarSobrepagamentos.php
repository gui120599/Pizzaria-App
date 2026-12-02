<?php

namespace App\Console\Commands;

use App\Models\PagamentosVenda;
use App\Models\StonePedido;
use App\Models\Venda;
use App\Support\SaldoVenda;
use Illuminate\Console\Command;

/**
 * Só leitura: vendas que receberam mais que o total e cujo excedente ainda
 * não teve destino (não virou haver nem foi estornado). Ex.: a venda 33611,
 * cobrada cheia na maquininha depois de duas parciais.
 */
class StoneDiagnosticarSobrepagamentos extends Command
{
    protected $signature = 'stone:diagnosticar-sobrepagamentos
        {--desde= : Só vendas criadas a partir desta data (AAAA-MM-DD)}
        {--detalhar : Lista os pagamentos e as cobranças Stone de cada venda}';

    protected $description = 'Lista vendas com valor recebido acima do total (sem alterar nada)';

    public function handle(): int
    {
        $vendas = Venda::query()
            ->where('venda_status', '!=', 'CANCELADA')
            ->whereRaw('venda_valor_pago > venda_valor_total + 0.005')
            ->when($this->option('desde'), fn ($query, $desde) => $query->whereDate('created_at', '>=', $desde))
            ->orderBy('id')
            ->get()
            ->filter(fn (Venda $venda): bool => SaldoVenda::excedente($venda) > 0);

        if ($vendas->isEmpty()) {
            $this->info('Nenhuma venda com excedente sem destino.');

            return self::SUCCESS;
        }

        $this->table(
            ['Venda', 'Status', 'Criada em', 'Sessão', 'Total', 'Recebido', 'Troco', 'Já em haver', 'Excedente', 'Cobranças Stone'],
            $vendas->map(fn (Venda $venda): array => [
                $venda->id,
                $venda->venda_status,
                $venda->created_at?->format('d/m/Y H:i'),
                $venda->venda_sessao_caixa_id,
                self::moeda((float) $venda->venda_valor_total),
                self::moeda((float) $venda->venda_valor_pago),
                self::moeda((float) $venda->venda_valor_troco),
                self::moeda(SaldoVenda::haverGerado($venda)),
                self::moeda(SaldoVenda::excedente($venda)),
                StonePedido::where('stp_venda_id', $venda->id)->pluck('id')->implode(', ') ?: '—',
            ])->all(),
        );

        $this->line('Total sem destino: R$ '.self::moeda($vendas->sum(fn (Venda $venda): float => SaldoVenda::excedente($venda))));

        if ($this->option('detalhar')) {
            foreach ($vendas as $venda) {
                $this->newLine();
                $this->line("<info>Venda #{$venda->id}</info>");
                $this->table(
                    ['Pagamento', 'Forma', 'Valor', 'Pago pelo cliente', 'Troco', 'Integração', 'Charge Stone', 'Criado em'],
                    PagamentosVenda::with('opcaoPagamento')->where('pg_venda_venda_id', $venda->id)->orderBy('id')->get()
                        ->map(fn (PagamentosVenda $pagamento): array => [
                            $pagamento->id,
                            $pagamento->opcaoPagamento?->opcaopag_nome,
                            self::moeda((float) $pagamento->pg_venda_valor_pagamento),
                            self::moeda((float) $pagamento->pg_venda_valor_pago_pelo_cliente),
                            self::moeda((float) $pagamento->pg_venda_valor_troco),
                            $pagamento->pg_venda_tipo_integracao ?? '—',
                            $pagamento->pg_venda_stone_charge_id ?? '—',
                            $pagamento->created_at?->format('d/m/Y H:i:s'),
                        ])->all(),
                );
            }
        }

        $this->comment('Para transformar o excedente em haver: php artisan haver:regularizar-excedente {venda} --cliente={id} (dry-run; --aplicar grava).');

        return self::SUCCESS;
    }

    private static function moeda(float $valor): string
    {
        return number_format($valor, 2, ',', '.');
    }
}

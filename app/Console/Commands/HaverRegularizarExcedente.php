<?php

namespace App\Console\Commands;

use App\Exceptions\HaverClienteException;
use App\Models\Cliente;
use App\Models\ClienteHaverMovimento;
use App\Models\PagamentosVenda;
use App\Models\StonePedido;
use App\Models\Venda;
use App\Services\HaverClienteService;
use App\Support\SaldoVenda;
use Illuminate\Console\Command;

/**
 * Regulariza uma venda que recebeu a mais: o excedente vira crédito EM HAVER
 * do cliente informado. Por padrão é só simulação (mostra o estado e o que
 * seria gravado); --aplicar grava um único movimento CREDITO_EXCEDENTE com a
 * chave excedente:venda:{id} — rodar de novo não duplica. Não finaliza a
 * venda: o operador finaliza pelo PDV depois.
 */
class HaverRegularizarExcedente extends Command
{
    protected $signature = 'haver:regularizar-excedente
        {venda : ID da venda que recebeu a mais}
        {--cliente= : ID do cliente que fica com o crédito}
        {--valor= : Valor a creditar (padrão: o excedente inteiro)}
        {--aplicar : Grava de fato (sem isto, só mostra o que seria feito)}';

    protected $description = 'Transforma o excedente de uma venda em crédito em haver do cliente (dry-run por padrão)';

    public function handle(HaverClienteService $haver): int
    {
        $venda = Venda::find($this->argument('venda'));

        if (! $venda) {
            $this->error('Venda não encontrada.');

            return self::FAILURE;
        }

        $chave = "excedente:venda:{$venda->id}";
        $this->mostrarEstado($venda);

        if ($existente = ClienteHaverMovimento::where('chm_chave_idempotencia', $chave)->first()) {
            $this->warn("Já regularizada: movimento #{$existente->id} de R$ ".self::moeda((float) $existente->chm_valor)." para o cliente #{$existente->chm_cliente_id} em {$existente->created_at?->format('d/m/Y H:i')}. Nada a fazer.");

            return self::SUCCESS;
        }

        $cliente = $this->option('cliente') ? Cliente::withTrashed()->find($this->option('cliente')) : null;

        if (! $cliente) {
            $this->error('Informe --cliente={id} com o cliente que fica com o crédito.');

            return self::FAILURE;
        }

        $excedente = SaldoVenda::excedente($venda);
        $valor = $this->option('valor') !== null ? round((float) str_replace(',', '.', (string) $this->option('valor')), 2) : $excedente;

        if ($excedente <= 0) {
            $this->error('Esta venda não tem excedente sem destino.');

            return self::FAILURE;
        }

        if ($valor <= 0 || $valor > $excedente + 0.005) {
            $this->error('Valor inválido: precisa ficar entre R$ 0,01 e o excedente (R$ '.self::moeda($excedente).').');

            return self::FAILURE;
        }

        $pagamentoOrigem = PagamentosVenda::where('pg_venda_venda_id', $venda->id)->latest('id')->first();

        $this->newLine();
        $this->line('<info>Será gravado</info> (tabela cliente_haver_movimentos, append-only):');
        $this->table(['Campo', 'Valor'], [
            ['chm_tipo', 'CREDITO_EXCEDENTE'],
            ['chm_cliente_id', "{$cliente->id} — {$cliente->cliente_nome}"],
            ['chm_valor', self::moeda($valor)],
            ['chm_venda_id', $venda->id],
            ['chm_pagamento_venda_id', $pagamentoOrigem?->id ?? '—'],
            ['chm_sessao_caixa_id', $venda->venda_sessao_caixa_id ?? '—'],
            ['chm_chave_idempotencia', $chave],
            ['chm_observacao', "Recebido a mais na venda #{$venda->id} (regularização)"],
        ]);
        $this->line('Saldo em haver do cliente: R$ '.self::moeda($haver->saldo($cliente)).' → R$ '.self::moeda($haver->saldo($cliente) + $valor));

        if ($venda->venda_cliente_id === null) {
            $this->line("A venda não tem cliente: venda_cliente_id passa a ser {$cliente->id}.");
        } elseif ((int) $venda->venda_cliente_id !== $cliente->id) {
            $this->warn("A venda está no nome do cliente #{$venda->venda_cliente_id}; o crédito vai para o #{$cliente->id} (a venda não muda de cliente).");
        }

        $this->line('Nada mais é alterado: pagamentos, cobranças Stone, caixa e status da venda ficam como estão. Depois, finalize a venda pelo PDV.');

        if (! $this->option('aplicar')) {
            $this->newLine();
            $this->comment('Simulação: nada foi gravado. Rode de novo com --aplicar para gravar.');

            return self::SUCCESS;
        }

        try {
            $movimento = $haver->creditarExcedente(
                venda: $venda,
                cliente: $cliente,
                valor: $valor,
                observacao: "Recebido a mais na venda #{$venda->id} (regularização)",
                chave: $chave,
            );
        } catch (HaverClienteException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Gravado: movimento #{$movimento->id}. Saldo em haver do cliente: R$ ".self::moeda($haver->saldo($cliente)).'.');

        return self::SUCCESS;
    }

    private function mostrarEstado(Venda $venda): void
    {
        $this->line("<info>Venda #{$venda->id}</info> — status {$venda->venda_status}, sessão de caixa #{$venda->venda_sessao_caixa_id}, cliente ".($venda->venda_cliente_id ? "#{$venda->venda_cliente_id}" : '—'));
        $this->table(['Total', 'Recebido', 'Troco', 'Já em haver', 'Excedente sem destino'], [[
            self::moeda((float) $venda->venda_valor_total),
            self::moeda((float) $venda->venda_valor_pago),
            self::moeda((float) $venda->venda_valor_troco),
            self::moeda(SaldoVenda::haverGerado($venda)),
            self::moeda(SaldoVenda::excedente($venda)),
        ]]);

        $this->table(
            ['Pagamento', 'Forma', 'Valor', 'Integração', 'Criado em'],
            PagamentosVenda::with('opcaoPagamento')->where('pg_venda_venda_id', $venda->id)->orderBy('id')->get()
                ->map(fn (PagamentosVenda $pagamento): array => [
                    $pagamento->id,
                    $pagamento->opcaoPagamento?->opcaopag_nome,
                    self::moeda((float) $pagamento->pg_venda_valor_pagamento),
                    $pagamento->pg_venda_tipo_integracao ?? '—',
                    $pagamento->created_at?->format('d/m/Y H:i:s'),
                ])->all(),
        );

        $cobrancas = StonePedido::where('stp_venda_id', $venda->id)->orderBy('id')->get();
        if ($cobrancas->isNotEmpty()) {
            $this->table(
                ['Cobrança Stone', 'Modo', 'Status', 'Solicitado', 'Pago', 'Fechada em'],
                $cobrancas->map(fn (StonePedido $stp): array => [
                    $stp->id,
                    $stp->stp_modo?->value ?? $stp->stp_modo,
                    $stp->stp_status?->value ?? $stp->stp_status,
                    self::moeda((float) $stp->stp_valor_solicitado),
                    self::moeda((float) $stp->stp_valor_pago),
                    $stp->stp_fechado_em?->format('d/m/Y H:i') ?? '—',
                ])->all(),
            );
        }
    }

    private static function moeda(float $valor): string
    {
        return number_format($valor, 2, ',', '.');
    }
}

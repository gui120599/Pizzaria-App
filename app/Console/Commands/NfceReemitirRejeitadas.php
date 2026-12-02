<?php

namespace App\Console\Commands;

use App\Exceptions\NfeIoException;
use App\Models\NfEmissao;
use App\Models\PagamentosVenda;
use App\Models\Venda;
use App\Services\Nfe\ReenvioNfeService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Reemite as NFC-e rejeitadas (última emissão da venda com status Error). Por
 * padrão, só as que têm Pix recebido na maquininha integrada — a rejeição 392
 * corrigida em NfeIoService::montarDadosCartao. Sem --aplicar só lista; com
 * --aplicar usa o mesmo caminho do botão "Reenviar NFC-e" (ReenvioNfeService:
 * reaproveita o número rejeitado, recusa nota autorizada ou em andamento).
 * Só roda de verdade em produção: as credenciais da NFe.io vêm do banco, e uma
 * cópia local do banco emitiria nota real com numeração divergente.
 */
class NfceReemitirRejeitadas extends Command
{
    protected $signature = 'nfce:reemitir-rejeitadas
        {--venda=* : Só estas vendas (ID; pode repetir)}
        {--desde= : Só vendas finalizadas a partir desta data (AAAA-MM-DD)}
        {--ate= : Só vendas finalizadas até esta data (AAAA-MM-DD)}
        {--todas : Inclui rejeitadas sem Pix integrado (outros motivos)}
        {--limite=25 : Máximo de envios nesta rodada}
        {--espera=5 : Segundos de espera antes de conferir o resultado na NFe.io}
        {--aplicar : Envia de fato à NFe.io (sem isto, só simula)}
        {--fora-de-producao : Permite --aplicar fora de APP_ENV=production}';

    protected $description = 'Reemite NFC-e rejeitadas (padrão: Pix na maquininha, rejeição 392); simulação por padrão';

    public function handle(ReenvioNfeService $reenvio): int
    {
        $aplicar = (bool) $this->option('aplicar');

        if ($aplicar && ! app()->environment('production') && ! $this->option('fora-de-producao')) {
            $this->error('Ambiente '.app()->environment().': --aplicar só roda em produção (o banco local pode ter as credenciais reais da NFe.io). Use --fora-de-producao se tiver certeza.');

            return self::FAILURE;
        }

        $vendas = $this->vendasRejeitadas();

        if ($vendas->isEmpty()) {
            $this->info('Nenhuma NFC-e rejeitada encontrada com esses filtros.');

            return self::SUCCESS;
        }

        $limite = max(1, (int) $this->option('limite'));
        $linhas = [];
        $aptas = 0;

        foreach ($vendas as $venda) {
            $motivo = $reenvio->motivoBloqueio($venda);
            $aptas += $motivo === null ? 1 : 0;

            $linhas[] = [
                $venda->id,
                $venda->venda_datahora_finalizada?->format('d/m/Y H:i'),
                number_format((float) $venda->venda_valor_total, 2, ',', '.'),
                $venda->nfEmissaoAtual?->numero,
                $this->temPixIntegrado($venda) ? 'sim' : 'não',
                $motivo ?? ($aptas <= $limite ? 'reemitir' : 'próxima rodada (limite)'),
            ];
        }

        $this->table(['Venda', 'Finalizada', 'Total', 'Nº rejeitado', 'Pix integrado', 'Ação'], $linhas);
        $this->line("{$vendas->count()} rejeitada(s), {$aptas} apta(s); até {$limite} nesta rodada. A nota sai com a data de hoje e reaproveita o número rejeitado.");

        if (! $aplicar) {
            $this->comment('Simulação: nada foi enviado. Rode de novo com --aplicar para enviar.');

            return self::SUCCESS;
        }

        $enviadas = collect();
        $falhas = 0;

        foreach ($vendas as $venda) {
            if ($enviadas->count() >= $limite) {
                break;
            }

            if ($reenvio->motivoBloqueio($venda) !== null) {
                continue;
            }

            try {
                $status = $reenvio->reenviar($venda);
                $enviadas->put($venda->id, $status);
                $this->line("#{$venda->id}: enviada ({$status})");
            } catch (NfeIoException $e) {
                $falhas++;
                $this->error("#{$venda->id}: {$e->getMessage()}");
            }

            usleep(150_000);
        }

        $this->confirmarResultado($reenvio, $enviadas);

        $this->info("Enviadas: {$enviadas->count()} · falhas no envio: {$falhas}.");

        return $falhas > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @return Collection<int, Venda> */
    private function vendasRejeitadas(): Collection
    {
        return Venda::query()
            ->with('nfEmissaoAtual')
            ->where('venda_status', 'FINALIZADA')
            ->whereHas('nfEmissaoAtual', fn (Builder $query) => $query->where('status', 'Error'))
            ->when($this->option('venda'), fn (Builder $query, array $ids) => $query->whereIn('id', $ids))
            ->when($this->option('desde'), fn (Builder $query, $data) => $query->whereDate('venda_datahora_finalizada', '>=', $data))
            ->when($this->option('ate'), fn (Builder $query, $data) => $query->whereDate('venda_datahora_finalizada', '<=', $data))
            ->unless($this->option('todas'), fn (Builder $query) => $query->whereIn('id', $this->vendasComPixIntegrado()))
            ->orderBy('id')
            ->get();
    }

    private function vendasComPixIntegrado(): \Illuminate\Database\Query\Builder
    {
        return PagamentosVenda::query()
            ->select('pg_venda_venda_id')
            ->where('pg_venda_tipo_integracao', 'integrated')
            ->whereHas('opcaoPagamento', fn (Builder $query) => $query->withTrashed()->where('opcaopag_desc_nfe', 'InstantPayment'))
            ->toBase();
    }

    private function temPixIntegrado(Venda $venda): bool
    {
        return $this->vendasComPixIntegrado()->where('pg_venda_venda_id', $venda->id)->exists();
    }

    /**
     * A emissão é assíncrona: espera alguns segundos e consulta o resultado das
     * que ficaram em processamento. Vendas antigas ficam fora do agendador
     * nfe:sincronizar-status (últimos 7 dias), então o resultado sai aqui.
     *
     * @param  Collection<int, string>  $enviadas
     */
    private function confirmarResultado(ReenvioNfeService $reenvio, Collection $enviadas): void
    {
        $pendentes = $enviadas->reject(fn (string $status): bool => in_array($status, [NfEmissao::STATUS_AUTORIZADA, 'Error'], true));

        if ($pendentes->isEmpty()) {
            return;
        }

        $this->line('Aguardando o processamento na SEFAZ...');
        sleep(max(0, (int) $this->option('espera')));

        foreach ($pendentes->keys() as $vendaId) {
            try {
                $status = $reenvio->atualizarStatus(Venda::findOrFail($vendaId));
                $this->line("#{$vendaId}: {$status}");
            } catch (NfeIoException $e) {
                $this->warn("#{$vendaId}: status não confirmado ({$e->getMessage()}). Rode nfe:sincronizar-status --desde=AAAA-MM-DD depois.");
            }
        }
    }
}

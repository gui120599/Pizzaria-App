<?php

namespace App\Console\Commands;

use App\Enums\DirecaoMensagemEnum;
use App\Enums\EventoIntegracaoEnum;
use App\Enums\StatusMensagemEnum;
use App\Models\CanalIntegracao;
use App\Models\IntegracaoMensagem;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Retenção de integracao_mensagens (D44): apaga, com mais de `--dias`, os
 * avisos de saída `enviado` e as requisições de entrada `recebido` e
 * `rejeitado`. `pendente` e `falhou` ficam, porque ainda pedem atenção,
 * exceto o evento de teste (`teste.ping`), apagado em qualquer status: um
 * teste que falhou não pede atenção depois de tanto tempo. O
 * pedido de app guarda o próprio `payload_original` em pedidos_externos.
 * Mensagens de canal em modo teste ficam, em qualquer idade: o checklist de
 * homologação (ChecklistHomologacao) é calculado delas. Apaga em lotes de
 * LOTE para não segurar a tabela travada.
 */
class IntegracaoLimparMensagens extends Command
{
    public const LOTE = 1000;

    protected $signature = 'integracao:limpar-mensagens {--dias=90 : Apaga as mensagens criadas há mais que isso}';

    protected $description = 'Apaga as mensagens de integração antigas já resolvidas (enviadas, recebidas e rejeitadas)';

    public function handle(): int
    {
        $dias = max(1, (int) $this->option('dias'));
        $limite = now()->subDays($dias);
        $apagadas = 0;

        do {
            $ids = $this->resolvidasAntes($limite)
                ->orderBy('id')
                ->limit(self::LOTE)
                ->pluck('id');

            if ($ids->isNotEmpty()) {
                $apagadas += IntegracaoMensagem::query()->whereKey($ids)->delete();
            }
        } while ($ids->count() === self::LOTE);

        $this->info("{$apagadas} mensagem(ns) de integração apagada(s), criadas antes de {$limite->format('d/m/Y H:i')}.");

        return self::SUCCESS;
    }

    /** @return Builder<IntegracaoMensagem> */
    private function resolvidasAntes(CarbonInterface $limite): Builder
    {
        return IntegracaoMensagem::query()
            ->where('created_at', '<', $limite)
            ->where(fn (Builder $query): Builder => $query
                ->whereNull('canal_id')
                ->orWhereNotIn('canal_id', CanalIntegracao::query()->where('modo_teste', true)->select('id')))
            ->where(fn (Builder $query): Builder => $query
                ->where(fn (Builder $saida): Builder => $saida
                    ->where('direcao', DirecaoMensagemEnum::SAIDA->value)
                    ->where('status', StatusMensagemEnum::ENVIADO->value))
                ->orWhere(fn (Builder $entrada): Builder => $entrada
                    ->where('direcao', DirecaoMensagemEnum::ENTRADA->value)
                    ->whereIn('status', [StatusMensagemEnum::RECEBIDO->value, StatusMensagemEnum::REJEITADO->value]))
                ->orWhere(fn (Builder $teste): Builder => $teste
                    ->where('direcao', DirecaoMensagemEnum::SAIDA->value)
                    ->where('tipo', EventoIntegracaoEnum::TESTE_PING->value)));
    }
}

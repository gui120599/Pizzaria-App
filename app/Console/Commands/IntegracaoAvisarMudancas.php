<?php

namespace App\Console\Commands;

use App\Models\CanalIntegracao;
use App\Services\Integracao\Saida\VigiaDoCanal;
use Illuminate\Console\Command;
use Throwable;

/**
 * Avisa os apps de delivery das mudanças de catálogo e de loja (aberta ou
 * fechada) por comparação com o último estado avisado (D38, VigiaDoCanal).
 * Só canais ativos com URL de webhook. Um canal com erro (catálogo que não
 * monta, por exemplo) é reportado e não impede os outros.
 */
class IntegracaoAvisarMudancas extends Command
{
    protected $signature = 'integracao:avisar-mudancas';

    protected $description = 'Avisa os apps de delivery quando o catálogo muda ou a loja abre/fecha';

    public function handle(VigiaDoCanal $vigia): int
    {
        $canais = CanalIntegracao::query()
            ->ativos()
            ->whereNotNull('webhook_url')
            ->where('webhook_url', '<>', '')
            ->orderBy('id')
            ->get();

        $falhas = 0;

        foreach ($canais as $canal) {
            try {
                $vigia->verificar($canal);
            } catch (Throwable $erro) {
                report($erro);
                $falhas++;
            }
        }

        $this->info(sprintf('Canais verificados: %d. Com erro: %d.', $canais->count() - $falhas, $falhas));

        return self::SUCCESS;
    }
}

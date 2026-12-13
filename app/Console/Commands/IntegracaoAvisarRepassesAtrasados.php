<?php

namespace App\Console\Commands;

use App\Notifications\Integracao\RepassesAtrasadosNotification;
use App\Services\Cozinha\ProducaoService;
use App\Services\Integracao\Repasses\QuadroAReceberApps;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

/**
 * Avisa os gestores (os mesmos dos outros avisos da integração) quando um
 * canal de produção tem pedidos sem repasse há mais de TOLERANCIA_DIAS dias
 * além da data prevista pelas condições do canal (D61). Uma notificação por
 * canal por dia (dedupe por cache, marcado só depois do envio: se o envio
 * falhar, a próxima execução tenta de novo). Sem gestores, não envia nem
 * marca. Canal em modo teste e canal sem prazo
 * nem dia de repasse ficam de fora (QuadroAReceberApps::atrasadosAlemDe).
 */
class IntegracaoAvisarRepassesAtrasados extends Command
{
    public const TOLERANCIA_DIAS = 3;

    protected $signature = 'integracao:avisar-repasses-atrasados';

    protected $description = 'Notifica os gestores sobre pedidos de app de delivery com o repasse atrasado';

    public function handle(QuadroAReceberApps $quadro): int
    {
        $atrasados = $quadro->atrasadosAlemDe(self::TOLERANCIA_DIAS);

        if ($atrasados->isEmpty()) {
            $this->info('Nenhum canal com repasse atrasado.');

            return self::SUCCESS;
        }

        $gestores = ProducaoService::gestores();

        if ($gestores->isEmpty()) {
            $this->warn('Há canal com repasse atrasado, mas nenhum gestor para avisar.');

            return self::SUCCESS;
        }

        $avisados = 0;

        foreach ($atrasados as $canalId => $linha) {
            $chave = "integracao:repasse-atrasado-avisado:{$canalId}:".today()->toDateString();

            if (Cache::has($chave)) {
                continue;
            }

            Notification::send($gestores, new RepassesAtrasadosNotification(
                $linha['canal']->nome,
                $linha['pedidos'],
                $linha['bruto'],
                $linha['dias_atraso_maximo'],
                self::TOLERANCIA_DIAS,
            ));
            Cache::add($chave, true, now()->addDay());
            $avisados++;
        }

        $this->info("{$avisados} canal(is) com repasse atrasado notificado(s).");

        return self::SUCCESS;
    }
}

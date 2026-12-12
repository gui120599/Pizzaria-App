<?php

namespace App\Services\Integracao;

use App\Models\CanalIntegracao;
use App\Services\Integracao\Saida\VigiaDoCanal;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Pausa e retomada da loja nos apps de delivery (D39): grava ou zera
 * `canais_integracao.fechado_ate` e roda o VigiaDoCanal na hora, para o
 * `loja.fechada`/`loja.aberta` sair sem esperar o integracao:avisar-mudancas.
 * Enquanto pausado, o GET /loja responde fechada e o POST /pedidos devolve 409
 * loja_fechada (SituacaoLojaService).
 *
 * O VigiaDoCanal roda antes e depois de gravar `fechado_ate`. Antes, fixa a
 * linha de base com o estado real (num canal que o cron ainda não verificou,
 * `loja_aberta_avisada` é nula e a primeira verificação só grava, D38); sem
 * isso a pausa só gravaria "fechada" sem avisar, e o fim dela sairia como
 * `loja.aberta` sem um `loja.fechada` antes. Depois, publica a mudança.
 *
 * Um erro no aviso (catálogo que não monta, por exemplo) é reportado e não
 * desfaz a pausa: o comando agendado tenta avisar de novo no minuto seguinte.
 */
class PausaDosApps
{
    public function __construct(private VigiaDoCanal $vigia) {}

    /** @param  Collection<int, CanalIntegracao>  $canais */
    public function pausar(Collection $canais, CarbonInterface $ate): void
    {
        foreach ($canais as $canal) {
            $this->avisar($canal);
            $canal->update(['fechado_ate' => $ate]);
            $this->avisar($canal);
        }
    }

    /** @param  Collection<int, CanalIntegracao>  $canais */
    public function retomar(Collection $canais): void
    {
        foreach ($canais as $canal) {
            $this->avisar($canal);
            $canal->update(['fechado_ate' => null]);
            $this->avisar($canal);
        }
    }

    private function avisar(CanalIntegracao $canal): void
    {
        try {
            $this->vigia->verificar($canal);
        } catch (Throwable $erro) {
            report($erro);
        }
    }
}

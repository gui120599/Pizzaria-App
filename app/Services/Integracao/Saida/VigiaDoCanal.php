<?php

namespace App\Services\Integracao\Saida;

use App\Enums\EventoIntegracaoEnum;
use App\Models\CanalIntegracao;
use App\Services\Integracao\Catalogo\CatalogoPublicado;
use App\Services\Integracao\SituacaoLojaService;
use Illuminate\Support\Facades\DB;

/**
 * Aviso de catálogo e de loja por comparação (D38): em vez de um observer em
 * cada model de que o catálogo depende, compara o estado atual do canal com o
 * último avisado ao app (`catalogo_versao_avisada` e `loja_aberta_avisada`) e
 * publica `catalogo.atualizado` ou `loja.aberta`/`loja.fechada` só quando
 * mudou. Roda a cada minuto pelo integracao:avisar-mudancas e na hora pelas
 * ações de pausar/retomar os apps (D39).
 *
 * A primeira verificação de um canal (avisada nula) só grava o estado atual,
 * para o deploy não disparar uma rajada de avisos. O canal fica travado
 * (lockForUpdate) durante a comparação: o cron e uma ação na tela ao mesmo
 * tempo não avisam a mesma mudança duas vezes, e a "avisada" é gravada na
 * mesma transação da publicação. A versão do catálogo também é calculada
 * depois da trava (leva milissegundos): calculada antes, um processo podia
 * publicar uma versão já velha por cima da que o outro acabou de avisar.
 */
class VigiaDoCanal
{
    public function __construct(
        private CatalogoPublicado $catalogoPublicado,
        private SituacaoLojaService $situacaoLoja,
        private PublicadorDeEventos $publicador,
    ) {}

    /** Só canal ativo com URL de webhook (D37); os demais ficam como estão. */
    public function verificar(CanalIntegracao $canal): void
    {
        if (! self::vigia($canal)) {
            return;
        }

        DB::transaction(function () use ($canal): void {
            $travado = CanalIntegracao::query()->lockForUpdate()->find($canal->getKey());

            if ($travado === null || ! self::vigia($travado)) {
                return;
            }

            $this->compararCatalogo($travado, $this->catalogoPublicado->atualizar($travado)['versao']);
            $this->compararLoja($travado);

            if ($travado->isDirty()) {
                $travado->save();
            }

            $canal->setRawAttributes($travado->getAttributes(), true);
        });
    }

    private static function vigia(CanalIntegracao $canal): bool
    {
        return $canal->ativo && filled($canal->webhook_url);
    }

    private function compararCatalogo(CanalIntegracao $canal, string $versao): void
    {
        $avisada = $canal->catalogo_versao_avisada;

        if ($avisada === $versao) {
            return;
        }

        if ($avisada !== null) {
            $this->publicador->publicar($canal, EventoIntegracaoEnum::CATALOGO_ATUALIZADO, ['versao' => $versao]);
        }

        $canal->forceFill(['catalogo_versao_avisada' => $versao]);
    }

    /** `dados` é o mesmo corpo do GET /loja (LojaController), com `fechada_ate` quando pausado (D39). */
    private function compararLoja(CanalIntegracao $canal): void
    {
        $situacao = $this->situacaoLoja->para($canal);
        $avisada = $canal->loja_aberta_avisada;

        if ($avisada === $situacao['aberta']) {
            return;
        }

        if ($avisada !== null) {
            $this->publicador->publicar(
                $canal,
                $situacao['aberta'] ? EventoIntegracaoEnum::LOJA_ABERTA : EventoIntegracaoEnum::LOJA_FECHADA,
                $situacao,
            );
        }

        $canal->forceFill(['loja_aberta_avisada' => $situacao['aberta']]);
    }
}

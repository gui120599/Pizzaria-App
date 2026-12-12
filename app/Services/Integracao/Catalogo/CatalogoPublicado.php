<?php

namespace App\Services\Integracao\Catalogo;

use App\Models\CanalIntegracao;
use Illuminate\Support\Facades\Cache;

/**
 * Catálogo do canal como é publicado ao parceiro, já no formato do conector,
 * com versão e momento da geração. Fica em cache por canal (D12) porque
 * GET /catalogo/versao é consultado em polling; quem altera produtos ou
 * preços do canal chama esquecer() para a próxima consulta remontar.
 *
 * A versão é o sha256 do JSON do catálogo (sem `versao` e `gerado_em`): muda
 * só quando o conteúdo muda.
 */
class CatalogoPublicado
{
    public const SEGUNDOS_EM_CACHE = 60;

    /** Opções do json_encode do hash e da resposta HTTP (dinheiro sempre com fração). */
    public const OPCOES_JSON = JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    public function __construct(private CatalogoDoCanal $catalogoDoCanal) {}

    /**
     * @return array{versao: string, gerado_em: string, catalogo: array<string, mixed>}
     */
    public function para(CanalIntegracao $canal): array
    {
        return Cache::remember(self::chave($canal), self::SEGUNDOS_EM_CACHE, function () use ($canal): array {
            $catalogo = $canal->conector->conector()->catalogo($this->catalogoDoCanal->montar($canal));

            return [
                'versao' => hash('sha256', json_encode($catalogo, self::OPCOES_JSON | JSON_THROW_ON_ERROR)),
                'gerado_em' => now()->toIso8601String(),
                'catalogo' => $catalogo,
            ];
        });
    }

    /**
     * Remonta o catálogo agora e deixa o resultado no cache: é o que o
     * VigiaDoCanal usa para comparar a versão com a última avisada ao app.
     *
     * @return array{versao: string, gerado_em: string, catalogo: array<string, mixed>}
     */
    public function atualizar(CanalIntegracao $canal): array
    {
        $this->esquecer($canal);

        return $this->para($canal);
    }

    /** Descarta o catálogo em cache do canal; a próxima consulta remonta. */
    public function esquecer(CanalIntegracao $canal): void
    {
        Cache::forget(self::chave($canal));
    }

    private static function chave(CanalIntegracao $canal): string
    {
        return "integracao:catalogo:{$canal->id}";
    }
}

<?php

namespace App\Http\Controllers\Api\Parceiros;

use App\Http\Controllers\Controller;
use App\Models\CanalIntegracao;
use App\Services\Integracao\Catalogo\CatalogoPublicado;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/parceiros/v1/catalogo e /catalogo/versao — catálogo do canal com
 * preço do canal, e só a versão para o app saber quando baixar de novo.
 */
class CatalogoController extends Controller
{
    public function __construct(private CatalogoPublicado $catalogoPublicado) {}

    public function index(Request $request): JsonResponse
    {
        $publicado = $this->catalogoPublicado->para($this->canal($request));

        return response()->json([
            'versao' => $publicado['versao'],
            'gerado_em' => $publicado['gerado_em'],
            ...$publicado['catalogo'],
        ], options: CatalogoPublicado::OPCOES_JSON);
    }

    public function versao(Request $request): JsonResponse
    {
        $publicado = $this->catalogoPublicado->para($this->canal($request));

        return response()->json([
            'versao' => $publicado['versao'],
            'gerado_em' => $publicado['gerado_em'],
        ], options: CatalogoPublicado::OPCOES_JSON);
    }

    private function canal(Request $request): CanalIntegracao
    {
        return $request->attributes->get('canal_integracao');
    }
}

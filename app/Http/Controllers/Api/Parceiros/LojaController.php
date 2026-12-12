<?php

namespace App\Http\Controllers\Api\Parceiros;

use App\Http\Controllers\Controller;
use App\Models\CanalIntegracao;
use App\Services\Integracao\SituacaoLojaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/parceiros/v1/loja — situação da loja para o app parceiro
 * (aberta, tempo estimado, próxima abertura, fim da pausa à mão e horários).
 */
class LojaController extends Controller
{
    public function __invoke(Request $request, SituacaoLojaService $situacaoLoja): JsonResponse
    {
        /** @var CanalIntegracao $canal */
        $canal = $request->attributes->get('canal_integracao');

        return response()->json($situacaoLoja->para($canal));
    }
}

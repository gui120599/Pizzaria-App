<?php

namespace App\Http\Controllers\Api\Parceiros;

use App\Http\Controllers\Controller;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;

/**
 * GET /api/parceiros/v1/openapi.yaml — o contrato da API de parceiros
 * (docs/api/parceiros-v1.yaml), público e sem token (D52): o parceiro lê antes
 * de ter o canal. É a fonte da página /parceiros/api (Redoc).
 */
class DocumentacaoOpenApiController extends Controller
{
    public const ARQUIVO = 'docs/api/parceiros-v1.yaml';

    /** Cache curto: a documentação muda pouco, mas a correção precisa chegar logo. */
    private const SEGUNDOS_EM_CACHE = 300;

    public function __invoke(): Response
    {
        return response(File::get(base_path(self::ARQUIVO)), Response::HTTP_OK, [
            'Content-Type' => 'application/yaml; charset=utf-8',
            'Cache-Control' => 'public, max-age='.self::SEGUNDOS_EM_CACHE,
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}

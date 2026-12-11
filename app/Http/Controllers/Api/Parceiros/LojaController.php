<?php

namespace App\Http\Controllers\Api\Parceiros;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/parceiros/v1/loja — situação da loja para o app parceiro.
 *
 * Versão mínima criada na Tarefa 3 só para dar rota aos testes de
 * autenticação; a Tarefa 4 completa a resposta (SituacaoLojaService).
 */
class LojaController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json(['aberta' => null]);
    }
}

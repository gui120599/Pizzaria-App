<?php

namespace App\Http\Middleware;

use App\Services\Integracao\RegistroMensagensService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Registra em integracao_mensagens as requisições dos apps parceiros (D11):
 * toda requisição que não é consulta (GET/HEAD) e toda resposta ≥ 400,
 * inclusive o 401 sem canal e o 429 do limite. Consultas bem-sucedidas
 * (polling de catálogo e loja) não são gravadas.
 *
 * Roda por fora do AutenticaCanalIntegracao e do throttle para enxergar as
 * respostas deles. Falha ao gravar o registro nunca derruba a resposta.
 */
class RegistraMensagemIntegracao
{
    public function __construct(private RegistroMensagensService $registro) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (in_array($request->method(), ['GET', 'HEAD'], true) && $response->getStatusCode() < 400) {
            return $response;
        }

        try {
            $this->registro->entrada($request, $response, $request->attributes->get(AutenticaCanalIntegracao::ATRIBUTO));
        } catch (Throwable $e) {
            report($e);
        }

        return $response;
    }
}

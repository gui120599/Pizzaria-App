<?php

namespace App\Http\Middleware;

use App\Models\CanalIntegracao;
use App\Services\Integracao\RegistroMensagensService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Registra em integracao_mensagens as requisições dos apps parceiros (D11):
 * toda requisição que não é consulta (GET/HEAD) e toda resposta ≥ 400,
 * inclusive o 401 sem canal e o 429 do limite. Consultas bem-sucedidas
 * (polling de catálogo e loja) não são gravadas, a não ser que o canal
 * autenticado esteja em modo teste (D50): na homologação toda requisição vira
 * mensagem, para o checklist e para depurar com o parceiro.
 *
 * Roda por fora do AutenticaCanalIntegracao e do throttle para enxergar as
 * respostas deles. Falha ao gravar o registro nunca derruba a resposta.
 *
 * O controller que identifica o pedido da requisição (endpoints de pedido)
 * põe o id em `$request->attributes` na chave ATRIBUTO_PEDIDO, e a mensagem
 * sai ligada ao pedido.
 */
class RegistraMensagemIntegracao
{
    public const ATRIBUTO_PEDIDO = 'integracao_pedido_id';

    /** Janela em que um 401 (por IP) ou 429 (por canal) repetido não vira nova linha. */
    private const JANELA_REPETIDOS_SEGUNDOS = 60;

    public function __construct(private RegistroMensagensService $registro) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($this->consultaSemRegistro($request, $response)) {
            return $response;
        }

        try {
            $canal = $request->attributes->get(AutenticaCanalIntegracao::ATRIBUTO);

            if ($this->deveRegistrar($request, $response, $canal)) {
                $pedidoId = $request->attributes->get(self::ATRIBUTO_PEDIDO);

                $this->registro->entrada($request, $response, $canal, is_int($pedidoId) ? $pedidoId : null);
            }
        } catch (Throwable $e) {
            report($e);
        }

        return $response;
    }

    /** Consulta (GET/HEAD) bem-sucedida de canal fora do modo teste (D11, D50). */
    private function consultaSemRegistro(Request $request, Response $response): bool
    {
        if (! in_array($request->method(), ['GET', 'HEAD'], true) || $response->getStatusCode() >= 400) {
            return false;
        }

        $canal = $request->attributes->get(AutenticaCanalIntegracao::ATRIBUTO);

        return ! ($canal instanceof CanalIntegracao && $canal->modo_teste);
    }

    /**
     * 401 e 429 chegam antes de qualquer limite (ou são o próprio limite): sem
     * freio, quem insiste encheria integracao_mensagens. Registra no máximo uma
     * linha por minuto para cada IP (401) ou canal (429).
     */
    private function deveRegistrar(Request $request, Response $response, ?CanalIntegracao $canal): bool
    {
        $status = $response->getStatusCode();

        if (! in_array($status, [Response::HTTP_UNAUTHORIZED, Response::HTTP_TOO_MANY_REQUESTS], true)) {
            return true;
        }

        $origem = $canal !== null ? 'canal:'.$canal->id : 'ip:'.$request->ip();

        return Cache::add("integracao:registro:{$status}:{$origem}", true, self::JANELA_REPETIDOS_SEGUNDOS);
    }
}

<?php

namespace App\Exceptions;

use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class Handler extends ExceptionHandler
{
    /**
     * Erros esperados de quem chama a API, que não vão para o log.
     *
     * @var array<int, class-string<\Throwable>>
     */
    protected $dontReport = [
        PedidoExternoInvalidoException::class,
    ];

    /**
     * The list of the inputs that are never flashed to the session on validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    /**
     * Register the exception handling callbacks for the application.
     */
    public function register(): void
    {
        $this->renderable(fn (NotFoundHttpException $e, Request $request): ?JsonResponse => self::erroParceiros(
            $request, 404, 'nao_encontrado', 'Recurso não encontrado.'
        ));

        $this->renderable(fn (MethodNotAllowedHttpException $e, Request $request): ?JsonResponse => self::erroParceiros(
            $request, 405, 'metodo_nao_permitido', 'Método HTTP não permitido para este recurso.', $e->getHeaders()
        ));
    }

    /**
     * Erro no formato do contrato da API de parceiros ({"erro", "mensagem"}),
     * só para api/parceiros/*; fora dela devolve null e o Laravel segue o padrão.
     *
     * @param  array<string, string>  $headers
     */
    private static function erroParceiros(Request $request, int $status, string $erro, string $mensagem, array $headers = []): ?JsonResponse
    {
        if (! $request->is('api/parceiros/*')) {
            return null;
        }

        return response()->json(['erro' => $erro, 'mensagem' => $mensagem], $status, $headers);
    }
}

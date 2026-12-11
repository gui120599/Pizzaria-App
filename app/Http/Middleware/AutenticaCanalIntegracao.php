<?php

namespace App\Http\Middleware;

use App\Models\CanalIntegracao;
use App\Services\Integracao\TokenCanalService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Autentica o app parceiro pelo token do canal (`Authorization: Bearer`).
 * Sem canal válido responde 401 no formato do contrato; com canal, deixa-o em
 * `$request->attributes` (chave ATRIBUTO) e no container.
 *
 * O registro da mensagem fica com RegistraMensagemIntegracao, que roda por
 * fora deste middleware.
 */
class AutenticaCanalIntegracao
{
    public const ATRIBUTO = 'canal_integracao';

    /** Intervalo mínimo entre gravações do "último acesso". */
    private const ACESSO_SEGUNDOS = 30;

    public function __construct(private TokenCanalService $tokens) {}

    public function handle(Request $request, Closure $next): Response
    {
        $request->headers->set('Accept', 'application/json');

        $canal = $this->tokens->canalDoToken($request->bearerToken());

        if ($canal === null) {
            return response()->json([
                'erro' => 'token_invalido',
                'mensagem' => 'Token de acesso ausente, inválido ou de canal inativo.',
            ], Response::HTTP_UNAUTHORIZED, ['WWW-Authenticate' => 'Bearer']);
        }

        $request->attributes->set(self::ATRIBUTO, $canal);
        app()->instance(CanalIntegracao::class, $canal);
        $this->registrarAcesso($canal, $request);

        return $next($request);
    }

    /**
     * Por query builder (sem eventos e sem mexer em updated_at), no máximo uma
     * gravação a cada ACESSO_SEGUNDOS: os apps consultam em polling.
     */
    private function registrarAcesso(CanalIntegracao $canal, Request $request): void
    {
        if ($canal->ultimo_acesso_em !== null && $canal->ultimo_acesso_em->gt(now()->subSeconds(self::ACESSO_SEGUNDOS))) {
            return;
        }

        CanalIntegracao::whereKey($canal->id)->toBase()->update(['ultimo_acesso_em' => now(), 'ultimo_ip' => $request->ip()]);
    }
}

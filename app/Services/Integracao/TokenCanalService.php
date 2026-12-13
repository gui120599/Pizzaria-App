<?php

namespace App\Services\Integracao;

use App\Models\CanalIntegracao;
use Illuminate\Support\Str;

/**
 * Token de acesso do canal de integração à API /api/parceiros/v1. O banco
 * guarda só o sha256 (`token_hash`); o texto puro aparece uma única vez, na
 * geração. Gerar de novo substitui o hash e invalida o token anterior.
 */
class TokenCanalService
{
    /** Gera um token novo para o canal e devolve o texto puro (única vez). */
    public function gerar(CanalIntegracao $canal): string
    {
        $token = Str::random(64);

        $canal->forceFill([
            'token_hash' => self::hash($token),
            'token_gerado_em' => now(),
        ])->save();

        return $token;
    }

    /**
     * Canal ativo (e não excluído) dono do token, ou null. A busca é pelo hash:
     * o texto puro nunca é comparado nem gravado.
     */
    public function canalDoToken(?string $token): ?CanalIntegracao
    {
        if (blank($token)) {
            return null;
        }

        return CanalIntegracao::ativos()
            ->where('token_hash', self::hash($token))
            ->first();
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}

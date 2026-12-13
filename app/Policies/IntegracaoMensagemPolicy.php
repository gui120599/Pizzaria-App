<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\IntegracaoMensagem;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Mensagens de integração (D40): reaproveita as permissions do canal, sem
 * permission nova. Ver = `view_any:canal_integracao`; reenviar um aviso de
 * saída = `update:canal_integracao`. A tela é só leitura: ninguém cria, edita
 * ou exclui mensagem por ela (a limpeza é do comando integracao:limpar-mensagens).
 */
class IntegracaoMensagemPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('view_any:canal_integracao');
    }

    public function view(AuthUser $authUser, IntegracaoMensagem $integracaoMensagem): bool
    {
        return $authUser->can('view_any:canal_integracao');
    }

    /** Ação "Reenviar" (registro) e "Reenviar falhas" (lote, sem registro). */
    public function reenviar(AuthUser $authUser, ?IntegracaoMensagem $integracaoMensagem = null): bool
    {
        return $authUser->can('update:canal_integracao');
    }

    public function create(AuthUser $authUser): bool
    {
        return false;
    }

    public function update(AuthUser $authUser, IntegracaoMensagem $integracaoMensagem): bool
    {
        return false;
    }

    public function delete(AuthUser $authUser, IntegracaoMensagem $integracaoMensagem): bool
    {
        return false;
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return false;
    }
}

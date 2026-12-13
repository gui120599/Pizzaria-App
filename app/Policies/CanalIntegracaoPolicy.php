<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\CanalIntegracao;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Canais de integração com apps de delivery (D13): só o Admin por padrão,
 * porque a tela gera tokens de acesso à API. As permissions existem para o
 * Gerente poder ganhar acesso pela tela de papéis.
 */
class CanalIntegracaoPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('view_any:canal_integracao');
    }

    public function view(AuthUser $authUser, CanalIntegracao $canalIntegracao): bool
    {
        return $authUser->can('view:canal_integracao');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('create:canal_integracao');
    }

    public function update(AuthUser $authUser, CanalIntegracao $canalIntegracao): bool
    {
        return $authUser->can('update:canal_integracao');
    }

    public function delete(AuthUser $authUser, CanalIntegracao $canalIntegracao): bool
    {
        return $authUser->can('delete:canal_integracao');
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('delete_any:canal_integracao');
    }

    public function restore(AuthUser $authUser, CanalIntegracao $canalIntegracao): bool
    {
        return $authUser->can('restore:canal_integracao');
    }

    public function forceDelete(AuthUser $authUser, CanalIntegracao $canalIntegracao): bool
    {
        return $authUser->can('force_delete:canal_integracao');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('force_delete_any:canal_integracao');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('restore_any:canal_integracao');
    }

    public function replicate(AuthUser $authUser, CanalIntegracao $canalIntegracao): bool
    {
        return $authUser->can('replicate:canal_integracao');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('reorder:canal_integracao');
    }
}

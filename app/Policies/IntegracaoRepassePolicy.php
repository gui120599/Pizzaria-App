<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\IntegracaoRepasse;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Repasses dos apps de delivery (Fase 5A, D62). Permissions criadas pela
 * migration 2026_12_12_230000 e dadas ao Gerente (o papel do financeiro);
 * o Admin passa pelo Gate::before do Shield.
 *
 * Só rascunho se altera ou se apaga: o confirmado se corrige estornando
 * (D60), e o estornado fica como registro. Confirmar e estornar têm
 * permission própria, porque lançam no financeiro. Como o Gate::before deixa
 * o Admin passar por tudo, as telas também escondem as ações pelo status, e
 * os serviços recusam repasse fora de rascunho.
 */
class IntegracaoRepassePolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('view_any:integracao_repasse');
    }

    public function view(AuthUser $authUser, IntegracaoRepasse $integracaoRepasse): bool
    {
        return $authUser->can('view:integracao_repasse');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('create:integracao_repasse');
    }

    /** Montar de novo, informar o extrato e tratar as linhas do rascunho. */
    public function update(AuthUser $authUser, IntegracaoRepasse $integracaoRepasse): bool
    {
        return $integracaoRepasse->ehRascunho() && $authUser->can('update:integracao_repasse');
    }

    public function delete(AuthUser $authUser, IntegracaoRepasse $integracaoRepasse): bool
    {
        return $integracaoRepasse->ehRascunho() && $authUser->can('delete:integracao_repasse');
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function confirmar(AuthUser $authUser, IntegracaoRepasse $integracaoRepasse): bool
    {
        return $authUser->can('confirmar:integracao_repasse');
    }

    public function estornar(AuthUser $authUser, IntegracaoRepasse $integracaoRepasse): bool
    {
        return $authUser->can('estornar:integracao_repasse');
    }
}

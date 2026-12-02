<?php

namespace App\Policies;

use App\Models\ClienteHaverMovimento;
use App\Models\User;

/**
 * Extrato do EM HAVER é append-only: só leitura pelo painel. Crédito, consumo,
 * ajuste e estorno nascem no HaverClienteService (cada um com sua permission).
 */
class ClienteHaverMovimentoPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('view_any:cliente_haver_movimento');
    }

    public function view(User $user, ClienteHaverMovimento $movimento): bool
    {
        return $user->can('view_any:cliente_haver_movimento');
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, ClienteHaverMovimento $movimento): bool
    {
        return false;
    }

    public function delete(User $user, ClienteHaverMovimento $movimento): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}

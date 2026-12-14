<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\PromocaoDescontoPedido;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

class PromocaoDescontoPedidoPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('view_any:promocao_desconto_pedido');
    }

    public function view(AuthUser $authUser, PromocaoDescontoPedido $promocaoDescontoPedido): bool
    {
        return $authUser->can('view:promocao_desconto_pedido');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('create:promocao_desconto_pedido');
    }

    public function update(AuthUser $authUser, PromocaoDescontoPedido $promocaoDescontoPedido): bool
    {
        return $authUser->can('update:promocao_desconto_pedido');
    }

    public function delete(AuthUser $authUser, PromocaoDescontoPedido $promocaoDescontoPedido): bool
    {
        return $authUser->can('delete:promocao_desconto_pedido');
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('delete_any:promocao_desconto_pedido');
    }

    public function restore(AuthUser $authUser, PromocaoDescontoPedido $promocaoDescontoPedido): bool
    {
        return $authUser->can('restore:promocao_desconto_pedido');
    }

    public function forceDelete(AuthUser $authUser, PromocaoDescontoPedido $promocaoDescontoPedido): bool
    {
        return $authUser->can('force_delete:promocao_desconto_pedido');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('force_delete_any:promocao_desconto_pedido');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('restore_any:promocao_desconto_pedido');
    }

    public function replicate(AuthUser $authUser, PromocaoDescontoPedido $promocaoDescontoPedido): bool
    {
        return $authUser->can('replicate:promocao_desconto_pedido');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('reorder:promocao_desconto_pedido');
    }
}

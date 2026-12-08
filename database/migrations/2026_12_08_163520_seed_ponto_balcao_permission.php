<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Página "Registrar ponto" do admin (rosto ou código, no computador/tablet
     * da loja). O Gerente recebe; o cadastro do rosto usa update:colaborador.
     * Mesmo padrão de 2026_10_13_200030_seed_ponto_permissions.
     */
    private string $permissao = 'registrar_balcao:ponto';

    public function up(): void
    {
        Permission::firstOrCreate(['name' => $this->permissao, 'guard_name' => 'web']);

        Role::where('name', 'Gerente')->where('guard_name', 'web')->first()?->givePermissionTo($this->permissao);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('name', $this->permissao)->where('guard_name', 'web')->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};

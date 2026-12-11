<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Permissions da CanalIntegracaoPolicy (canais de integração com apps de
     * delivery). Não são concedidas a papel nenhum: a tela gera tokens de
     * acesso à API, então fica só com o Admin (Gate::before do Shield) até
     * alguém liberar pela tela de papéis (plano da integração, D13).
     *
     * @var array<int, string>
     */
    private array $permissoes = [
        'view_any:canal_integracao', 'view:canal_integracao', 'create:canal_integracao',
        'update:canal_integracao', 'delete:canal_integracao', 'delete_any:canal_integracao',
        'restore:canal_integracao', 'restore_any:canal_integracao',
        'force_delete:canal_integracao', 'force_delete_any:canal_integracao',
        'replicate:canal_integracao', 'reorder:canal_integracao',
    ];

    public function up(): void
    {
        foreach ($this->permissoes as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::whereIn('name', $this->permissoes)->where('guard_name', 'web')->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};

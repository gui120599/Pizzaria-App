<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Permissions da IntegracaoRepassePolicy (repasses dos apps de delivery,
     * Fase 5A, D62), no formato snake do Shield. Ficam com o Gerente, o papel
     * do financeiro (como a liquidação de recebíveis), e com o Admin, que de
     * todo modo passa pelo Gate::before. Repetidas no PermissionSeeder.
     *
     * @var array<int, string>
     */
    private array $permissoes = [
        'view_any:integracao_repasse', 'view:integracao_repasse', 'create:integracao_repasse',
        'update:integracao_repasse', 'delete:integracao_repasse',
        'confirmar:integracao_repasse', 'estornar:integracao_repasse',
    ];

    public function up(): void
    {
        foreach ($this->permissoes as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        foreach (['Admin', 'Gerente'] as $papel) {
            Role::where('name', $papel)->where('guard_name', 'web')->first()?->givePermissionTo($this->permissoes);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::whereIn('name', $this->permissoes)->where('guard_name', 'web')->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};

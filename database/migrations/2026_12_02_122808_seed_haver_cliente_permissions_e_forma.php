<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * EM HAVER: gerar crédito (excedente/adiantamento) é rotina do caixa;
     * ajustar, estornar crédito e ver o relatório ficam com o Gerente.
     *
     * @var array<string, list<string>>
     */
    private array $permissionsPorRole = [
        'Gerente' => ['lancar:haver_cliente', 'ajustar:haver_cliente', 'estornar:haver_cliente', 'view_any:cliente_haver_movimento'],
        'Caixa' => ['lancar:haver_cliente'],
    ];

    public function up(): void
    {
        foreach (collect($this->permissionsPorRole)->flatten()->unique() as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        foreach ($this->permissionsPorRole as $role => $permissions) {
            Role::where('name', $role)->where('guard_name', 'web')->first()?->givePermissionTo($permissions);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // A forma "Em haver" (crédito loja, tPag 05): só no PDV, nunca no cardápio nem na Stone.
        if (! DB::table('opcoes_pagamentos')->where('opcaopag_haver_cliente', true)->exists()) {
            DB::table('opcoes_pagamentos')->insert([
                'opcaopag_nome' => 'Em haver',
                'opcaopag_aparece_cardapio' => false,
                'opcaopag_descricao' => 'Crédito pré-pago do cliente (pago a mais ou adiantamento).',
                'opcaopag_tipo_taxa' => 'N/A',
                'opcaopag_desc_nfe' => 'storeCredict',
                'opcaopag_envio_automatico_nfe' => false,
                'opcaopag_valor_percentual_taxa' => 0,
                'opcaopag_requer_bandeira' => false,
                'opcaopag_requer_autorizacao' => false,
                'opcaopag_stone_integrada' => false,
                'opcaopag_pix_cnpj' => false,
                'opcaopag_troco_padrao' => 'dinheiro',
                'opcaopag_confirmavel_no_pedido' => false,
                'opcaopag_carteira_influenciador' => false,
                'opcaopag_haver_cliente' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Permission::whereIn('name', collect($this->permissionsPorRole)->flatten()->unique())->where('guard_name', 'web')->delete();

        // A forma "Em haver" fica: pode haver pagamentos apontando para ela.
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};

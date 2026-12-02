<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * - stone_pedidos.stp_substitui_id: a ordem Listado reenviada pelo saldo aponta
     *   para a que ela substituiu (cadeia rastreável quando há pagamento parcial).
     * - pagamentos_vendas.pg_venda_stone_charge_id: chave idempotente do charge.paid;
     *   o índice único impede o mesmo charge virar dois pagamentos. Preenchida a partir
     *   de stone_webhooks.stw_pagamento_venda_id.
     */
    public function up(): void
    {
        Schema::table('stone_pedidos', function (Blueprint $table) {
            $table->foreignId('stp_substitui_id')->nullable()->after('stp_chave_pendente')
                ->constrained('stone_pedidos', indexName: 'stp_substitui_fk')->nullOnDelete();
        });

        Schema::table('pagamentos_vendas', function (Blueprint $table) {
            $table->string('pg_venda_stone_charge_id', 64)->nullable()->after('pg_venda_tipo_integracao');
        });

        $duplicados = DB::table('stone_webhooks')
            ->where('stw_evento', 'charge.paid')
            ->whereNotNull('stw_pagamento_venda_id')
            ->whereNotNull('stw_charge_id')
            ->groupBy('stw_charge_id')
            ->havingRaw('COUNT(DISTINCT stw_pagamento_venda_id) > 1')
            ->pluck('stw_charge_id');

        if ($duplicados->isNotEmpty()) {
            throw new RuntimeException('Há charge.paid com mais de um pagamento lançado (charges: '.$duplicados->implode(', ').'). Corrija antes de criar o índice único.');
        }

        DB::table('stone_webhooks')
            ->where('stw_evento', 'charge.paid')
            ->whereNotNull('stw_pagamento_venda_id')
            ->whereNotNull('stw_charge_id')
            ->select('stw_pagamento_venda_id', 'stw_charge_id')
            ->distinct()
            ->orderBy('stw_pagamento_venda_id')
            ->each(function (object $linha): void {
                DB::table('pagamentos_vendas')
                    ->where('id', $linha->stw_pagamento_venda_id)
                    ->whereNull('pg_venda_stone_charge_id')
                    ->update(['pg_venda_stone_charge_id' => $linha->stw_charge_id]);
            });

        Schema::table('pagamentos_vendas', function (Blueprint $table) {
            $table->unique('pg_venda_stone_charge_id', 'pg_venda_stone_charge_unique');
        });
    }

    public function down(): void
    {
        Schema::table('pagamentos_vendas', function (Blueprint $table) {
            $table->dropUnique('pg_venda_stone_charge_unique');
            $table->dropColumn('pg_venda_stone_charge_id');
        });

        Schema::table('stone_pedidos', function (Blueprint $table) {
            $table->dropForeign('stp_substitui_fk');
            $table->dropColumn('stp_substitui_id');
        });
    }
};

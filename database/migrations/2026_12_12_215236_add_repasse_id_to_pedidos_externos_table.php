<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Repasse do app em que o pedido entrou (Fase 5A, D57). Nulo = ainda não
     * repassado. Gravado na confirmação do repasse e solto no estorno.
     */
    public function up(): void
    {
        Schema::table('pedidos_externos', function (Blueprint $table) {
            $table->unsignedBigInteger('repasse_id')->nullable()->after('canal_id');
            $table->index('repasse_id', 'pedidos_ext_repasse_idx');
            $table->foreign('repasse_id', 'pedidos_ext_repasse_fk')
                ->references('id')->on('integracao_repasses')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('pedidos_externos', function (Blueprint $table) {
            $table->dropForeign('pedidos_ext_repasse_fk');
            $table->dropIndex('pedidos_ext_repasse_idx');
            $table->dropColumn('repasse_id');
        });
    }
};

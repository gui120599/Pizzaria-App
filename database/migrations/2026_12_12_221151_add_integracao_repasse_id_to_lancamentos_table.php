<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Títulos gerados na confirmação do repasse de app (Fase 5A, D60):
     * comissão e taxas, ajuste a favor e ajuste contra. O `repasse_id` que já
     * existe é o repasse da folha de ponto (F4). FK restrita: título que
     * movimentou conta não se apaga, e o repasse confirmado também não.
     */
    public function up(): void
    {
        Schema::table('lancamentos', function (Blueprint $table) {
            $table->unsignedBigInteger('integracao_repasse_id')->nullable()->after('repasse_id');
            $table->index('integracao_repasse_id', 'lanc_integ_repasse_idx');
            $table->foreign('integracao_repasse_id', 'lanc_integ_repasse_fk')
                ->references('id')->on('integracao_repasses');
        });
    }

    public function down(): void
    {
        Schema::table('lancamentos', function (Blueprint $table) {
            $table->dropForeign('lanc_integ_repasse_fk');
            $table->dropIndex('lanc_integ_repasse_idx');
            $table->dropColumn('integracao_repasse_id');
        });
    }
};

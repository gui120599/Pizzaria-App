<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Linha já repassada (correção da Fase 5A, receita em dobro):
     *
     * - `repasse_anterior_id`: o repasse confirmado em que o pedido da linha
     *   já entrou (pelo `repasse_id` do pedido ou por uma linha aceita como
     *   ajuste). Preenchido na conferência, marca a situação `ja_repassado`;
     * - `justificativa`: o motivo digitado ao aceitar como ajuste uma linha já
     *   repassada (por exemplo, "o app pagou de novo").
     */
    public function up(): void
    {
        Schema::table('integracao_repasse_itens', function (Blueprint $table) {
            $table->foreignId('repasse_anterior_id')->nullable()->after('pedido_externo_id')
                ->constrained('integracao_repasses', indexName: 'integ_rep_itens_rep_anterior_fk')->nullOnDelete();
            $table->string('justificativa', 500)->nullable()->after('tratamento');
        });
    }

    public function down(): void
    {
        Schema::table('integracao_repasse_itens', function (Blueprint $table) {
            $table->dropForeign('integ_rep_itens_rep_anterior_fk');
            $table->dropColumn(['repasse_anterior_id', 'justificativa']);
        });
    }
};

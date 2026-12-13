<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Saída da integração com apps de delivery (Fase 3):
     * - `catalogo_versao_avisada` e `loja_aberta_avisada`: último estado já
     *   avisado ao app, comparado a cada minuto pelo integracao:avisar-mudancas
     *   (D38). Nulos = canal ainda não verificado (a primeira execução só grava).
     * - `fechado_ate`: loja pausada à mão nos apps até esse momento (D39).
     */
    public function up(): void
    {
        Schema::table('canais_integracao', function (Blueprint $table) {
            $table->char('catalogo_versao_avisada', 64)->nullable()->after('webhook_segredo');
            $table->boolean('loja_aberta_avisada')->nullable()->after('catalogo_versao_avisada');
            $table->timestamp('fechado_ate')->nullable()->after('loja_aberta_avisada');
        });
    }

    public function down(): void
    {
        Schema::table('canais_integracao', function (Blueprint $table) {
            $table->dropColumn(['catalogo_versao_avisada', 'loja_aberta_avisada', 'fechado_ate']);
        });
    }
};

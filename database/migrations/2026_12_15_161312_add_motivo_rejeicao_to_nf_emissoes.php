<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * motivo_rejeicao: mensagem da SEFAZ/NFe.io quando a nota volta com erro
     * (lastEvents.events[].data.message), ex.: "Rejeicao: Duplicidade de
     * NF-e, com diferenca na Chave de Acesso". Antes só o status Error ficava.
     */
    public function up(): void
    {
        Schema::table('nf_emissoes', function (Blueprint $table) {
            $table->text('motivo_rejeicao')->nullable()->after('erro_envio');
        });
    }

    public function down(): void
    {
        Schema::table('nf_emissoes', function (Blueprint $table) {
            $table->dropColumn('motivo_rejeicao');
        });
    }
};

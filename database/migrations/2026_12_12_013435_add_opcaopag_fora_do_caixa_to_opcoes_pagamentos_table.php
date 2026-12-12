<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Forma "fora do caixa" (D24 da integração com apps de delivery): o
     * dinheiro foi recebido por terceiro (o app) e não passa pela gaveta nem
     * pelas maquininhas. Fica fora do esperado do fechamento e das listas de
     * recebimento manual (PDV, cardápio, entrega).
     */
    public function up(): void
    {
        Schema::table('opcoes_pagamentos', function (Blueprint $table) {
            $table->boolean('opcaopag_fora_do_caixa')->default(false)->after('opcaopag_haver_cliente');
        });
    }

    public function down(): void
    {
        Schema::table('opcoes_pagamentos', function (Blueprint $table) {
            $table->dropColumn('opcaopag_fora_do_caixa');
        });
    }
};

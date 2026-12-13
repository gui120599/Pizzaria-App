<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pedido de teste da integração com apps de delivery (Fase 4, D45): o pedido
 * enviado por um canal em modo teste grava só o `pedidos_externos`, sem
 * pedido no ERP.
 *
 * - `pedido_id` passa a nullable, mantendo o unique e a FK com
 *   cascadeOnDelete (o MySQL aceita vários NULL num unique). A FK sai e volta
 *   em volta da alteração da coluna;
 * - `teste`: gravado na criação (D49), com índice (canal_id, teste) para a
 *   lista do simulador;
 * - `itens_resumo`: as linhas traduzidas, legíveis, para mostrar na tela do
 *   simulador (o pedido de teste não tem itens no ERP).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pedidos_externos', function (Blueprint $table) {
            $table->dropForeign(['pedido_id']);
        });

        Schema::table('pedidos_externos', function (Blueprint $table) {
            $table->unsignedBigInteger('pedido_id')->nullable()->change();
            $table->foreign('pedido_id')->references('id')->on('pedidos')->cascadeOnDelete();
            $table->boolean('teste')->default(false)->after('canal_id');
            $table->json('itens_resumo')->nullable()->after('alertas');
            $table->index(['canal_id', 'teste']);
        });
    }

    /**
     * Os pedidos de teste (sem pedido no ERP) não cabem no esquema anterior e
     * são apagados antes de a coluna voltar a ser obrigatória.
     */
    public function down(): void
    {
        DB::table('pedidos_externos')->whereNull('pedido_id')->delete();

        Schema::table('pedidos_externos', function (Blueprint $table) {
            $table->dropIndex(['canal_id', 'teste']);
            $table->dropColumn(['teste', 'itens_resumo']);
            $table->dropForeign(['pedido_id']);
        });

        Schema::table('pedidos_externos', function (Blueprint $table) {
            $table->unsignedBigInteger('pedido_id')->nullable(false)->change();
            $table->foreign('pedido_id')->references('id')->on('pedidos')->cascadeOnDelete();
        });
    }
};

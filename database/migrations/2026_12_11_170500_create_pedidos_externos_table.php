<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dados do pedido recebido de um app de delivery parceiro, um por pedido do
 * ERP: o id no app (único por canal, base da idempotência do POST /pedidos),
 * o status publicado no contrato, os valores como o app mandou e o payload
 * original. Sem SoftDeletes: acompanha o pedido.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pedidos_externos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pedido_id')->unique()->constrained('pedidos')->cascadeOnDelete();
            $table->foreignId('canal_id')->constrained('canais_integracao');
            $table->string('id_externo', 100);
            $table->string('status_externo', 30)->index();
            $table->timestamp('status_atualizado_em');
            $table->string('cliente_nome', 150);
            $table->string('cliente_telefone', 30)->nullable();
            $table->decimal('valor_subtotal', 10, 2);
            $table->decimal('valor_desconto', 10, 2);
            $table->decimal('taxa_entrega_app', 10, 2);
            $table->decimal('valor_pago_online', 10, 2);
            $table->string('metodo_pagamento', 30)->nullable();
            $table->unsignedSmallInteger('tempo_estimado_minutos')->nullable();
            $table->string('motivo_externo', 255)->nullable();
            $table->timestamp('cancelamento_solicitado_em')->nullable();
            $table->json('alertas')->nullable();
            $table->json('payload_original');
            $table->timestamp('criado_no_app_em')->nullable();
            $table->timestamps();

            $table->unique(['canal_id', 'id_externo'], 'pedidos_externos_canal_id_externo_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pedidos_externos');
    }
};

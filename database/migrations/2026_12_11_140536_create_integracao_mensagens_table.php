<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registro das mensagens trocadas com os canais de integração: requisições
 * recebidas (entrada) e webhooks enviados (saida, Fase 3). `canal_id` nulo
 * quando a requisição não se autenticou. `metodo`, `rota`, `resposta` e `ip`
 * deixam a entrada auditável.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integracao_mensagens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('canal_id')->nullable()->constrained('canais_integracao')->nullOnDelete();
            $table->foreignId('pedido_id')->nullable()->constrained('pedidos')->nullOnDelete();
            $table->string('direcao', 10);
            $table->string('tipo', 60);
            $table->string('metodo', 10)->nullable();
            $table->string('rota', 255)->nullable();
            $table->json('payload')->nullable();
            $table->json('resposta')->nullable();
            $table->string('status', 20);
            $table->unsignedSmallInteger('tentativas')->default(0);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->text('ultimo_erro')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('proxima_tentativa_em')->nullable();
            $table->timestamp('enviado_em')->nullable();
            $table->timestamps();

            $table->index(['canal_id', 'created_at'], 'integracao_msg_canal_criado_idx');
            $table->index(['status', 'proxima_tentativa_em'], 'integracao_msg_status_prox_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('integracao_mensagens');
    }
};

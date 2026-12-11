<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Canal de integração com app de delivery (parceiro que consome a API
 * /api/parceiros/v1). O token fica só como hash sha256; o segredo do
 * webhook, criptografado pelo cast do model. Colunas de webhook, forma de
 * pagamento e alerta de aceite são das Fases 2/3 e já entram aqui para não
 * precisar de outra migration na mesma tabela.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('canais_integracao', function (Blueprint $table) {
            $table->id();
            $table->string('nome', 100);
            $table->string('slug', 60)->unique();
            $table->string('conector', 30)->default('api_propria');
            $table->boolean('ativo')->default(false);
            $table->boolean('modo_teste')->default(true);
            $table->char('token_hash', 64)->nullable()->unique();
            $table->timestamp('token_gerado_em')->nullable();
            $table->timestamp('ultimo_acesso_em')->nullable();
            $table->string('ultimo_ip', 45)->nullable();
            $table->string('webhook_url')->nullable();
            $table->text('webhook_segredo')->nullable();
            $table->foreignId('forma_pagamento_id')->nullable()->constrained('opcoes_pagamentos')->nullOnDelete();
            $table->unsignedSmallInteger('tempo_preparo_minutos')->default(40);
            $table->unsignedSmallInteger('minutos_alerta_aceite')->default(5);
            $table->decimal('percentual_acrescimo_opcoes', 5, 2)->default(0);
            $table->json('configuracoes')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('canais_integracao');
    }
};

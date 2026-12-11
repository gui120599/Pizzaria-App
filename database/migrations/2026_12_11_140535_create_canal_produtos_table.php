<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Produto habilitado num canal de integração, com o preço daquele canal.
 * Só vínculos ativos entram no catálogo publicado para o app.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('canal_produtos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('canal_id')->constrained('canais_integracao')->cascadeOnDelete();
            $table->foreignId('produto_id')->constrained('produtos')->cascadeOnDelete();
            $table->decimal('preco', 10, 2);
            $table->boolean('ativo')->default(true);
            $table->string('codigo_externo', 100)->nullable();
            $table->timestamps();

            $table->unique(['canal_id', 'produto_id'], 'canal_produtos_canal_produto_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('canal_produtos');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Promoção "Desconto no Pedido" (ex.: 5% em qualquer pedido): desconto
     * automático, sem código, rateado nas linhas do pedido. Onde vale, em
     * quais produtos e como convive com outras promoções e com o cupom são
     * escolhas do cadastro.
     */
    public function up(): void
    {
        Schema::create('promocoes_desconto_pedido', function (Blueprint $table) {
            $table->id();
            $table->string('pdp_nome');
            $table->string('pdp_descricao')->nullable();
            $table->string('pdp_imagem')->nullable();
            $table->string('pdp_imagem_mobile')->nullable();
            $table->boolean('pdp_ativa')->default(true);
            $table->unsignedInteger('pdp_ordem')->default(0);

            $table->boolean('pdp_recorrente')->default(false);
            $table->dateTime('pdp_inicio')->nullable();
            $table->dateTime('pdp_fim')->nullable();
            $table->json('pdp_dias_semana')->nullable();
            $table->time('pdp_hora_inicio')->nullable();
            $table->time('pdp_hora_fim')->nullable();
            $table->date('pdp_data_final_recorrencia')->nullable();

            $table->string('pdp_tipo_desconto', 20)->default('percentual');
            $table->decimal('pdp_valor_desconto', 10, 2);
            $table->decimal('pdp_teto_desconto', 10, 2)->nullable();
            $table->decimal('pdp_valor_minimo_pedido', 10, 2)->nullable();

            $table->json('pdp_canais');
            $table->json('pdp_opcoes_entrega')->nullable();

            $table->string('pdp_modo_outras_promocoes', 20)->default('ACUMULA');
            $table->string('pdp_modo_cupom', 20)->default('SUBSTITUI');
            $table->boolean('pdp_anunciar_cardapio')->default(true);

            $table->timestamps();
            $table->softDeletes();

            $table->index('pdp_ativa', 'pdp_ativa_idx');
        });

        // Formas de pagamento aceitas; sem linhas = todas.
        Schema::create('promocao_desconto_pedido_opcoes_pagamento', function (Blueprint $table) {
            $table->unsignedBigInteger('pdp_id');
            $table->unsignedBigInteger('opcaopag_id');

            $table->primary(['pdp_id', 'opcaopag_id'], 'pdpop_pk');
            $table->foreign('pdp_id', 'pdpop_pdp_fk')->references('id')->on('promocoes_desconto_pedido')->cascadeOnDelete();
            $table->foreign('opcaopag_id', 'pdpop_opcaopag_fk')->references('id')->on('opcoes_pagamentos')->cascadeOnDelete();
        });

        // Escopo de produtos: as duas tabelas vazias = todos os produtos.
        Schema::create('promocao_desconto_pedido_produtos', function (Blueprint $table) {
            $table->unsignedBigInteger('pdp_id');
            $table->unsignedBigInteger('produto_id');

            $table->primary(['pdp_id', 'produto_id'], 'pdpprod_pk');
            $table->foreign('pdp_id', 'pdpprod_pdp_fk')->references('id')->on('promocoes_desconto_pedido')->cascadeOnDelete();
            $table->foreign('produto_id', 'pdpprod_produto_fk')->references('id')->on('produtos')->cascadeOnDelete();
        });

        // Categoria vale também para as subcategorias (avaliadas no cálculo).
        Schema::create('promocao_desconto_pedido_categorias', function (Blueprint $table) {
            $table->unsignedBigInteger('pdp_id');
            $table->unsignedBigInteger('categoria_id');

            $table->primary(['pdp_id', 'categoria_id'], 'pdpcat_pk');
            $table->foreign('pdp_id', 'pdpcat_pdp_fk')->references('id')->on('promocoes_desconto_pedido')->cascadeOnDelete();
            $table->foreign('categoria_id', 'pdpcat_categoria_fk')->references('id')->on('categorias')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('promocao_desconto_pedido_categorias');
        Schema::dropIfExists('promocao_desconto_pedido_produtos');
        Schema::dropIfExists('promocao_desconto_pedido_opcoes_pagamento');
        Schema::dropIfExists('promocoes_desconto_pedido');
    }
};

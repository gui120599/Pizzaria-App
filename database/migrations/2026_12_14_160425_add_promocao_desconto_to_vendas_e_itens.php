<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Desconto no Pedido na venda direta do PDV (linhas avulsas, sem pedido):
     * a parte fica rastreada dentro de `item_venda_desconto`, como o desconto
     * percentual manual (`item_venda_desconto_percentual_aplicado`).
     */
    public function up(): void
    {
        Schema::table('vendas', function (Blueprint $table) {
            $table->foreignId('venda_promocao_desconto_id')->nullable()->after('venda_desconto_percentual')
                ->constrained('promocoes_desconto_pedido', 'id', 'vendas_pdp_fk')->nullOnDelete();
        });

        Schema::table('itens_vendas', function (Blueprint $table) {
            $table->decimal('item_venda_desconto_promo_pedido', 10, 2)->default(0)->after('item_venda_desconto_percentual_aplicado');
        });
    }

    public function down(): void
    {
        Schema::table('itens_vendas', function (Blueprint $table) {
            $table->dropColumn('item_venda_desconto_promo_pedido');
        });

        Schema::table('vendas', function (Blueprint $table) {
            $table->dropForeign('vendas_pdp_fk');
            $table->dropColumn('venda_promocao_desconto_id');
        });
    }
};

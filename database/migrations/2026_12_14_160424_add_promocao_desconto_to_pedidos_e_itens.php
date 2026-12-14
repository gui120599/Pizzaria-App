<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Desconto no Pedido: o pedido guarda qual promoção vale para ele e a
     * soma informativa; cada linha guarda a sua parte do rateio
     * (`item_pedido_valor` já sai líquido dela, como no combo e no cupom).
     */
    public function up(): void
    {
        Schema::table('pedidos', function (Blueprint $table) {
            $table->foreignId('pedido_promocao_desconto_id')->nullable()->after('pedido_valor_desconto_cupom')
                ->constrained('promocoes_desconto_pedido', 'id', 'pedidos_pdp_fk')->nullOnDelete();
            $table->decimal('pedido_valor_desconto_promocao', 10, 2)->default(0)->after('pedido_promocao_desconto_id');
        });

        Schema::table('itens_pedidos', function (Blueprint $table) {
            $table->decimal('item_pedido_desconto_promo_pedido', 10, 2)->default(0)->after('item_pedido_desconto_combo');
        });
    }

    public function down(): void
    {
        Schema::table('itens_pedidos', function (Blueprint $table) {
            $table->dropColumn('item_pedido_desconto_promo_pedido');
        });

        Schema::table('pedidos', function (Blueprint $table) {
            $table->dropForeign('pedidos_pdp_fk');
            $table->dropColumn(['pedido_promocao_desconto_id', 'pedido_valor_desconto_promocao']);
        });
    }
};

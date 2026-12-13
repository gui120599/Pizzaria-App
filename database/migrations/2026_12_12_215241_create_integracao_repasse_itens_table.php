<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Linha conferida de um repasse de app (Fase 5A, D57).
     *
     * - `pedido_externo_id` é nulo quando o pedido do extrato não existe no
     *   ERP (`nao_encontrado`); o `id_externo` fica sempre, como o app mandou;
     * - `valor_bruto`, `valor_comissao` e `valor_liquido` são os informados
     *   pelo app (nulos no modo por totais, sem valor por pedido);
     * - `valor_venda` é o retrato do valor de venda no ERP na conferência;
     * - `situacao` (App\Enums\SituacaoItemRepasse) e `tratamento` (o que a
     *   gerência decidiu para a divergência, Tarefa 2).
     */
    public function up(): void
    {
        Schema::create('integracao_repasse_itens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('repasse_id')
                ->constrained('integracao_repasses', indexName: 'integ_rep_itens_repasse_fk')->cascadeOnDelete();
            $table->foreignId('pedido_externo_id')->nullable()
                ->constrained('pedidos_externos', indexName: 'integ_rep_itens_pedido_ext_fk')->nullOnDelete();
            $table->string('id_externo', 100);
            $table->decimal('valor_bruto', 10, 2)->nullable();
            $table->decimal('valor_comissao', 10, 2)->nullable();
            $table->decimal('valor_liquido', 10, 2)->nullable();
            $table->decimal('valor_venda', 10, 2)->nullable();
            $table->string('situacao', 30);
            $table->string('tratamento', 30)->nullable();
            $table->timestamps();

            $table->index(['repasse_id', 'situacao'], 'integ_rep_itens_repasse_situacao_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('integracao_repasse_itens');
    }
};

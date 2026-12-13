<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Condições comerciais do repasse do app (Fase 5A, D56), base da previsão
     * de cada pedido concluído (PrevisaoRepasse):
     * - `comissao_percentual`: % sobre o valor da venda;
     * - `taxa_fixa_pedido`: R$ cobrado por pedido, além da comissão;
     * - `repasse_prazo_dias` e `repasse_dia_semana` (0 = domingo … 6 = sábado,
     *   como o Carbon): quando o app costuma pagar;
     * - `plano_despesa_comissao_id`: plano da despesa de comissão e taxas;
     * - `conta_destino_repasse_id`: conta onde o repasse costuma cair.
     *
     * O mapeamento das colunas da planilha do app fica em
     * `configuracoes['repasse_colunas']` (sem coluna própria).
     */
    public function up(): void
    {
        Schema::table('canais_integracao', function (Blueprint $table) {
            $table->decimal('comissao_percentual', 5, 2)->nullable()->after('percentual_acrescimo_opcoes');
            $table->decimal('taxa_fixa_pedido', 10, 2)->nullable()->after('comissao_percentual');
            $table->unsignedSmallInteger('repasse_prazo_dias')->nullable()->after('taxa_fixa_pedido');
            $table->unsignedTinyInteger('repasse_dia_semana')->nullable()->after('repasse_prazo_dias');
            $table->foreignId('plano_despesa_comissao_id')->nullable()->after('repasse_dia_semana')
                ->constrained('planos_despesas', indexName: 'canais_integ_plano_comissao_fk')->nullOnDelete();
            $table->foreignId('conta_destino_repasse_id')->nullable()->after('plano_despesa_comissao_id')
                ->constrained('contas_financeiras', indexName: 'canais_integ_conta_repasse_fk')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('canais_integracao', function (Blueprint $table) {
            $table->dropForeign('canais_integ_plano_comissao_fk');
            $table->dropForeign('canais_integ_conta_repasse_fk');
            $table->dropColumn([
                'comissao_percentual',
                'taxa_fixa_pedido',
                'repasse_prazo_dias',
                'repasse_dia_semana',
                'plano_despesa_comissao_id',
                'conta_destino_repasse_id',
            ]);
        });
    }
};

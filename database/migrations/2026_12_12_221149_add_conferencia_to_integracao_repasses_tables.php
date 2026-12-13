<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Conferência e confirmação dos repasses de app (Fase 5A, Tarefa 2).
     *
     * `integracao_repasses`:
     * - `valor_bruto_informado`: o bruto como o app informou (digitado no
     *   modo por totais; soma das linhas no modo por planilha). O
     *   `valor_bruto` passa a ser o bruto conferido = informado − ajustes
     *   aceitos, e a soma da D60 (bruto − comissão − taxas ± ajustes =
     *   líquido) fecha com ele;
     * - `transferencia_uuid`: a transferência do líquido da conta "A receber"
     *   para a conta de destino, gerada na confirmação e revertida no estorno.
     *
     * `integracao_repasse_itens`: a previsão do pedido (PrevisaoRepasse) ao lado
     * do que o app informou, para o aviso de comissão diferente da prevista.
     */
    public function up(): void
    {
        Schema::table('integracao_repasses', function (Blueprint $table) {
            $table->decimal('valor_bruto_informado', 10, 2)->nullable()->after('valor_bruto');
            $table->uuid('transferencia_uuid')->nullable()->after('status');
        });

        Schema::table('integracao_repasse_itens', function (Blueprint $table) {
            $table->decimal('comissao_prevista', 10, 2)->nullable()->after('valor_venda');
            $table->decimal('taxa_prevista', 10, 2)->nullable()->after('comissao_prevista');
            $table->decimal('liquido_previsto', 10, 2)->nullable()->after('taxa_prevista');
        });
    }

    public function down(): void
    {
        Schema::table('integracao_repasse_itens', function (Blueprint $table) {
            $table->dropColumn(['comissao_prevista', 'taxa_prevista', 'liquido_previsto']);
        });

        Schema::table('integracao_repasses', function (Blueprint $table) {
            $table->dropColumn(['valor_bruto_informado', 'transferencia_uuid']);
        });
    }
};

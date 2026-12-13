<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Repasse de um app de delivery (Fase 5A, D57): o lote conferido contra o
     * extrato do app. O nome `repasses` já é da folha de ponto.
     *
     * - os valores são os informados conforme o extrato do app;
     * - `data_credito` e `conta_destino_id` são nulos só no rascunho: a
     *   confirmação exige os dois;
     * - `modo` (App\Enums\ModoRepasseApp): `totais` ou `planilha`;
     * - `status` (App\Enums\StatusRepasseApp): rascunho, confirmado ou estornado;
     * - `arquivo`: o extrato anexado (PDF ou planilha).
     */
    public function up(): void
    {
        Schema::create('integracao_repasses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('canal_id')->constrained('canais_integracao', indexName: 'integ_repasses_canal_fk');
            $table->date('periodo_inicio');
            $table->date('periodo_fim');
            $table->date('data_credito')->nullable();
            $table->foreignId('conta_destino_id')->nullable()
                ->constrained('contas_financeiras', indexName: 'integ_repasses_conta_fk');
            $table->decimal('valor_bruto', 10, 2)->default(0);
            $table->decimal('valor_comissao', 10, 2)->default(0);
            $table->decimal('valor_taxas', 10, 2)->default(0);
            $table->decimal('valor_ajustes', 10, 2)->default(0);
            $table->decimal('valor_liquido', 10, 2)->default(0);
            $table->string('modo', 20)->default('totais');
            $table->string('status', 20)->default('rascunho');
            $table->string('arquivo')->nullable();
            $table->text('observacoes')->nullable();
            $table->foreignId('confirmado_por')->nullable()
                ->constrained('users', indexName: 'integ_repasses_confirmado_por_fk')->nullOnDelete();
            $table->timestamp('confirmado_em')->nullable();
            $table->foreignId('estornado_por')->nullable()
                ->constrained('users', indexName: 'integ_repasses_estornado_por_fk')->nullOnDelete();
            $table->timestamp('estornado_em')->nullable();
            $table->string('motivo_estorno', 500)->nullable();
            $table->timestamps();

            $table->index(['canal_id', 'status'], 'integ_repasses_canal_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('integracao_repasses');
    }
};

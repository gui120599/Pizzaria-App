<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * EM HAVER: crédito pré-pago do cliente (o estabelecimento já recebeu e o
     * cliente consome depois). Extrato append-only — saldo = soma de chm_valor
     * (crédito positivo, débito negativo); correção é sempre movimento inverso.
     * Separado do fiado (lancamentos / cliente_limite_credito): um não altera o outro.
     *
     * opcoes_pagamentos.opcaopag_haver_cliente marca a forma "Em haver" (tPag 05,
     * crédito loja) que consome o saldo no PDV — criada pelo HaverClienteSeeder.
     */
    public function up(): void
    {
        Schema::create('cliente_haver_movimentos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chm_cliente_id')->constrained('clientes', indexName: 'chm_cliente_fk')->restrictOnDelete();
            $table->string('chm_tipo', 30);
            $table->decimal('chm_valor', 10, 2);
            $table->foreignId('chm_venda_id')->nullable()->constrained('vendas', indexName: 'chm_venda_fk')->restrictOnDelete();
            $table->foreignId('chm_pagamento_venda_id')->nullable()->constrained('pagamentos_vendas', indexName: 'chm_pagamento_fk')->nullOnDelete();
            $table->foreignId('chm_sessao_caixa_id')->nullable()->constrained('sessao_caixas', indexName: 'chm_sessao_caixa_fk')->nullOnDelete();
            $table->foreignId('chm_opcaopagamento_id')->nullable()->constrained('opcoes_pagamentos', indexName: 'chm_opcao_fk')->nullOnDelete();
            $table->foreignId('chm_lancamento_id')->nullable()->constrained('lancamentos', indexName: 'chm_lancamento_fk')->nullOnDelete();
            $table->foreignId('chm_estorno_de_id')->nullable()->unique('chm_estorno_de_unique')
                ->constrained('cliente_haver_movimentos', indexName: 'chm_estorno_de_fk')->restrictOnDelete();
            $table->string('chm_chave_idempotencia', 80)->nullable()->unique('chm_chave_unique');
            $table->foreignId('chm_user_id')->nullable()->constrained('users', indexName: 'chm_user_fk')->nullOnDelete();
            $table->string('chm_observacao', 500)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['chm_cliente_id', 'created_at'], 'chm_cliente_data_idx');
            $table->index('chm_tipo', 'chm_tipo_idx');
        });

        Schema::table('opcoes_pagamentos', function (Blueprint $table) {
            $table->boolean('opcaopag_haver_cliente')->default(false)->after('opcaopag_carteira_influenciador');
        });
    }

    public function down(): void
    {
        Schema::table('opcoes_pagamentos', function (Blueprint $table) {
            $table->dropColumn('opcaopag_haver_cliente');
        });

        Schema::dropIfExists('cliente_haver_movimentos');
    }
};

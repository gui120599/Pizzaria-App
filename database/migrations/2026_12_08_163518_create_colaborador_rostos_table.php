<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Assinatura facial do colaborador para bater ponto pelo rosto: só o vetor
 * numérico (128 números) que o navegador calcula, criptografado — nenhuma
 * foto. Várias amostras por colaborador; o consentimento (LGPD, dado
 * biométrico) fica registrado com data e quem cadastrou.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('colaborador_rostos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('colaborador_id')->constrained('colaboradores')->cascadeOnDelete();
            $table->text('descritor');
            $table->timestamp('consentimento_em');
            $table->foreignId('cadastrado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('colaborador_rostos');
    }
};

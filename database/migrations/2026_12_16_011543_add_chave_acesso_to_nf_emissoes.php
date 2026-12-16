<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Chave de acesso e protocolo da NFC-e: vêm da NFe.io (authorization.accessKey)
 * ou da consulta de situação na SEFAZ, quando a nota foi autorizada lá mas a
 * NFe.io ficou com erro (ver ConferenciaSefazNfceService).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nf_emissoes', function (Blueprint $table) {
            $table->string('chave_acesso', 44)->nullable()->after('nfeio_id')->index();
            $table->string('protocolo_autorizacao', 20)->nullable()->after('chave_acesso');
        });
    }

    public function down(): void
    {
        Schema::table('nf_emissoes', function (Blueprint $table) {
            $table->dropIndex(['chave_acesso']);
            $table->dropColumn(['chave_acesso', 'protocolo_autorizacao']);
        });
    }
};

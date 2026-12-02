<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RepararEnderecosDuplicadosClientesCommandTest extends TestCase
{
    use RefreshDatabase;

    private function cliente(?string $endereco, ?string $numero, ?string $bairro): int
    {
        return DB::table('clientes')->insertGetId([
            'cliente_nome' => 'Cliente',
            'cliente_tipo' => 'Física',
            'cliente_endereco' => $endereco,
            'cliente_numero_endereco' => $numero,
            'cliente_bairro' => $bairro,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_sem_aplicar_so_relata(): void
    {
        $duplicado = $this->cliente('Rua A, 100, Centro, 100, Centro', '100', 'Centro');

        $this->artisan('clientes:reparar-enderecos-duplicados')
            ->expectsOutputToContain('1 cliente(s) com número/bairro repetido no endereço.')
            ->expectsOutputToContain('Nada foi gravado.')
            ->assertSuccessful();

        $this->assertDatabaseHas('clientes', ['id' => $duplicado, 'cliente_endereco' => 'Rua A, 100, Centro, 100, Centro']);
    }

    public function test_aplicar_tira_as_copias_de_numero_e_bairro_do_fim_e_preserva_o_resto(): void
    {
        $duplicado = $this->cliente('Rua A, 100, Centro, 100 ,  centro, 100, Centro', '100', 'Centro');
        $soBairro = $this->cliente('Rua B qd 4, Bela Vista', null, 'Bela Vista');
        $comReferencia = $this->cliente('Rua C, 100, Centro, perto da igreja', '100', 'Centro');
        $limpo = $this->cliente('Rua D', '100', 'Centro');
        $textoLivre = $this->cliente('Rua E, 7, Jardim', null, null);
        $soCopia = $this->cliente('100, Centro', '100', 'Centro');

        $this->artisan('clientes:reparar-enderecos-duplicados', ['--aplicar' => true])
            ->expectsOutputToContain('2 endereço(s) corrigido(s).')
            ->assertSuccessful();

        $this->assertDatabaseHas('clientes', ['id' => $duplicado, 'cliente_endereco' => 'Rua A', 'cliente_numero_endereco' => '100', 'cliente_bairro' => 'Centro']);
        $this->assertDatabaseHas('clientes', ['id' => $soBairro, 'cliente_endereco' => 'Rua B qd 4']);
        $this->assertDatabaseHas('clientes', ['id' => $comReferencia, 'cliente_endereco' => 'Rua C, 100, Centro, perto da igreja']);
        $this->assertDatabaseHas('clientes', ['id' => $limpo, 'cliente_endereco' => 'Rua D']);
        $this->assertDatabaseHas('clientes', ['id' => $textoLivre, 'cliente_endereco' => 'Rua E, 7, Jardim']);
        $this->assertDatabaseHas('clientes', ['id' => $soCopia, 'cliente_endereco' => '100, Centro']);
    }
}

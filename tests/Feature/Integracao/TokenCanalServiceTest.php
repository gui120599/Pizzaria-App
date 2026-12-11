<?php

namespace Tests\Feature\Integracao;

use App\Models\CanalIntegracao;
use App\Services\Integracao\TokenCanalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TokenCanalServiceTest extends TestCase
{
    use RefreshDatabase;

    private TokenCanalService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(TokenCanalService::class);
    }

    public function test_gera_token_e_encontra_o_canal_por_ele(): void
    {
        $canal = CanalIntegracao::factory()->create();

        $token = $this->service->gerar($canal);

        $this->assertSame(64, strlen($token));
        $this->assertNotNull($canal->fresh()->token_gerado_em);
        $this->assertTrue($this->service->canalDoToken($token)?->is($canal));
    }

    public function test_token_regenerado_invalida_o_anterior(): void
    {
        $canal = CanalIntegracao::factory()->create();

        $antigo = $this->service->gerar($canal);
        $novo = $this->service->gerar($canal);

        $this->assertNotSame($antigo, $novo);
        $this->assertNull($this->service->canalDoToken($antigo));
        $this->assertTrue($this->service->canalDoToken($novo)?->is($canal));
    }

    public function test_canal_inativo_ou_excluido_nao_e_encontrado(): void
    {
        $inativo = CanalIntegracao::factory()->inativo()->create();
        $excluido = CanalIntegracao::factory()->create();

        $tokenInativo = $this->service->gerar($inativo);
        $tokenExcluido = $this->service->gerar($excluido);
        $excluido->delete();

        $this->assertNull($this->service->canalDoToken($tokenInativo));
        $this->assertNull($this->service->canalDoToken($tokenExcluido));
    }

    public function test_token_vazio_ou_desconhecido_nao_encontra_canal(): void
    {
        $this->service->gerar(CanalIntegracao::factory()->create());

        $this->assertNull($this->service->canalDoToken(null));
        $this->assertNull($this->service->canalDoToken(''));
        $this->assertNull($this->service->canalDoToken('token-que-nao-existe'));
    }

    public function test_banco_guarda_so_o_hash_do_token(): void
    {
        $canal = CanalIntegracao::factory()->create();

        $token = $this->service->gerar($canal);

        $linha = (array) DB::table('canais_integracao')->where('id', $canal->id)->first();

        $this->assertSame(hash('sha256', $token), $linha['token_hash']);
        foreach ($linha as $valor) {
            $this->assertNotSame($token, $valor);
        }
    }
}

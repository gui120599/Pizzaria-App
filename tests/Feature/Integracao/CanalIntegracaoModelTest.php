<?php

namespace Tests\Feature\Integracao;

use App\Enums\EventoIntegracaoEnum;
use App\Exceptions\CanalComPedidosReaisException;
use App\Models\CanalIntegracao;
use App\Models\CanalProduto;
use App\Models\IntegracaoMensagem;
use App\Models\PedidoExterno;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class CanalIntegracaoModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_gera_slug_a_partir_do_nome_quando_vazio(): void
    {
        $canal = CanalIntegracao::factory()->create(['nome' => 'Aiqfome São Paulo']);
        $repetido = CanalIntegracao::factory()->create(['nome' => 'Aiqfome São Paulo']);
        $informado = CanalIntegracao::factory()->create(['nome' => 'iFood', 'slug' => 'ifood-loja']);

        $this->assertSame('aiqfome-sao-paulo', $canal->slug);
        $this->assertSame('aiqfome-sao-paulo-2', $repetido->slug);
        $this->assertSame('ifood-loja', $informado->slug);
    }

    public function test_token_hash_e_segredo_do_webhook_ficam_fora_do_to_array(): void
    {
        $canal = CanalIntegracao::factory()->create(['webhook_segredo' => 'segredo-super-secreto']);
        $canal->forceFill(['token_hash' => hash('sha256', 'token-qualquer')])->save();

        $array = $canal->fresh()->toArray();

        $this->assertArrayNotHasKey('token_hash', $array);
        $this->assertArrayNotHasKey('webhook_segredo', $array);
        $this->assertArrayHasKey('nome', $array);
    }

    public function test_segredo_do_webhook_e_gravado_criptografado(): void
    {
        $canal = CanalIntegracao::factory()->create(['webhook_segredo' => 'segredo-super-secreto']);

        $bruto = DB::table('canais_integracao')->where('id', $canal->id)->value('webhook_segredo');

        $this->assertNotSame('segredo-super-secreto', $bruto);
        $this->assertStringNotContainsString('segredo-super-secreto', $bruto);
        $this->assertSame('segredo-super-secreto', $canal->fresh()->webhook_segredo);
    }

    public function test_mesmo_produto_nao_pode_ser_vinculado_duas_vezes_ao_canal(): void
    {
        $vinculo = CanalProduto::factory()->create();

        $this->expectException(UniqueConstraintViolationException::class);

        CanalProduto::factory()->create([
            'canal_id' => $vinculo->canal_id,
            'produto_id' => $vinculo->produto_id,
        ]);
    }

    public function test_esta_pausado_so_com_fechado_ate_no_futuro(): void
    {
        $this->travelTo('2026-12-12 20:00:00');

        $this->assertFalse(CanalIntegracao::factory()->make(['fechado_ate' => null])->estaPausado());
        $this->assertFalse(CanalIntegracao::factory()->make(['fechado_ate' => '2026-12-12 19:59:59'])->estaPausado());
        $this->assertTrue(CanalIntegracao::factory()->make(['fechado_ate' => '2026-12-12 20:30:00'])->estaPausado());
    }

    public function test_apagar_definitivamente_leva_os_pedidos_de_teste_e_os_avisos_pendentes_deles(): void
    {
        $canal = CanalIntegracao::factory()->emTeste()->create();
        $pedidoDeTeste = PedidoExterno::factory()->deTeste()->doCanal($canal)->create(['id_externo' => 'APPX-1']);
        $avisoPendente = IntegracaoMensagem::factory()->saida(EventoIntegracaoEnum::PEDIDO_ACEITO)->pendente()->create([
            'canal_id' => $canal->id,
            'payload' => ['evento' => 'pedido.aceito', 'id_evento' => (string) Str::uuid(), 'ocorrido_em' => now()->toIso8601String(), 'dados' => ['pedido_id' => null, 'id_externo' => 'APPX-1']],
        ]);
        $canal->delete();

        $canal->forceDelete();

        $this->assertModelMissing($canal);
        $this->assertModelMissing($pedidoDeTeste);
        $this->assertModelMissing($avisoPendente);
    }

    public function test_canal_com_pedido_real_nao_e_apagado_definitivamente(): void
    {
        $canal = CanalIntegracao::factory()->create();
        $real = PedidoExterno::factory()->doCanal($canal)->create();
        $deTeste = PedidoExterno::factory()->deTeste()->doCanal($canal)->create();
        $canal->delete();

        try {
            $canal->forceDelete();
            $this->fail('Canal com pedido real não pode ser apagado definitivamente.');
        } catch (CanalComPedidosReaisException $erro) {
            $this->assertSame('Este canal tem pedidos reais e não pode ser apagado definitivamente.', $erro->getMessage());
        }

        $this->assertNotNull(CanalIntegracao::withTrashed()->find($canal->id));
        $this->assertModelExists($real);
        $this->assertModelExists($deTeste);
    }
}

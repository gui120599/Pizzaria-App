<?php

namespace Tests\Feature\Integracao;

use App\Enums\EventoIntegracaoEnum;
use App\Enums\StatusMensagemEnum;
use App\Models\CanalIntegracao;
use App\Models\IntegracaoMensagem;
use App\Services\Integracao\ChecklistHomologacao;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Fase 4, Tarefa 3 (D51): o checklist de homologação sai das mensagens
 * registradas, sem marcação manual.
 */
class ChecklistHomologacaoTest extends TestCase
{
    use RefreshDatabase;

    private CanalIntegracao $canal;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-11 20:00:00');
        $this->canal = CanalIntegracao::factory()->emTeste()->create();
    }

    private function entrada(string $tipo, int $http, ?CanalIntegracao $canal = null): IntegracaoMensagem
    {
        return IntegracaoMensagem::factory()->create([
            'canal_id' => ($canal ?? $this->canal)->id,
            'tipo' => $tipo,
            'http_status' => $http,
            'status' => $http >= 400 ? StatusMensagemEnum::REJEITADO : StatusMensagemEnum::RECEBIDO,
        ]);
    }

    private function saida(EventoIntegracaoEnum $evento): IntegracaoMensagem
    {
        return IntegracaoMensagem::factory()->saida($evento)->create(['canal_id' => $this->canal->id]);
    }

    /** @return array<string, ?string> chave => data (Y-m-d H:i:s) ou null */
    private function marcados(): array
    {
        return collect(ChecklistHomologacao::para($this->canal))
            ->mapWithKeys(fn (array $passo): array => [$passo['chave'] => $passo['feito_em']?->format('Y-m-d H:i:s')])
            ->all();
    }

    public function test_sem_mensagens_os_doze_passos_ficam_pendentes(): void
    {
        $passos = ChecklistHomologacao::para($this->canal);

        $this->assertCount(12, $passos);
        $this->assertSame(12, ChecklistHomologacao::total());
        $this->assertSame(0, ChecklistHomologacao::feitos($passos));
        $this->assertSame('consultou_loja', $passos[0]['chave']);
        $this->assertSame('recusa_webhook', $passos[11]['chave']);
        $this->assertNotEmpty($passos[0]['passo']);
    }

    public function test_marca_os_passos_comprovados_com_a_data_da_primeira_mensagem(): void
    {
        $this->entrada('loja', 200);
        $this->travel(5)->minutes();
        $this->entrada('loja', 200);
        $this->entrada('pedidos.store', 201);
        $this->entrada('pedidos.store', 422);
        $this->saida(EventoIntegracaoEnum::TESTE_PING);

        $marcados = $this->marcados();

        $this->assertSame('2026-12-11 20:00:00', $marcados['consultou_loja']);
        $this->assertSame('2026-12-11 20:05:00', $marcados['enviou_pedido']);
        $this->assertSame('2026-12-11 20:05:00', $marcados['recebeu_422']);
        $this->assertSame('2026-12-11 20:05:00', $marcados['evento_teste']);
        $this->assertNull($marcados['baixou_catalogo']);
        $this->assertNull($marcados['reenviou_pedido']);
        $this->assertNull($marcados['ciclo_webhook']);
        $this->assertSame(4, ChecklistHomologacao::feitos(ChecklistHomologacao::para($this->canal)));
    }

    public function test_nao_conta_http_errado_saida_que_nao_foi_entregue_nem_outro_canal(): void
    {
        $outro = CanalIntegracao::factory()->emTeste()->create();
        $this->entrada('loja', 200, $outro);
        $this->entrada('catalogo', 401);
        $this->entrada('pedidos.cancelar', 404);
        IntegracaoMensagem::factory()->saida(EventoIntegracaoEnum::PEDIDO_RETIRADO)->falhou()->create(['canal_id' => $this->canal->id]);
        IntegracaoMensagem::factory()->saida(EventoIntegracaoEnum::PEDIDO_RECUSADO)->pendente()->create(['canal_id' => $this->canal->id]);

        $this->assertSame(0, ChecklistHomologacao::feitos(ChecklistHomologacao::para($this->canal)));
    }

    public function test_roteiro_completo_marca_doze_de_doze_com_ate_tres_consultas(): void
    {
        $this->entrada('loja', 200);
        $this->entrada('catalogo', 200);
        $this->entrada('catalogo.versao', 200);
        $this->entrada('pedidos.store', 201);
        $this->entrada('pedidos.store', 200);
        $this->entrada('pedidos.store', 422);
        $this->entrada('pedidos.show', 200);
        $this->entrada('pedidos.cancelar', 200);
        $this->entrada('pedidos.cancelar', 409);
        $this->saida(EventoIntegracaoEnum::TESTE_PING);
        $this->saida(EventoIntegracaoEnum::PEDIDO_RETIRADO);
        $this->saida(EventoIntegracaoEnum::PEDIDO_RECUSADO);

        DB::enableQueryLog();
        $passos = ChecklistHomologacao::para($this->canal);
        $consultas = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(12, ChecklistHomologacao::feitos($passos));
        $this->assertLessThanOrEqual(3, $consultas);
    }
}

<?php

namespace Tests\Feature\Integracao;

use App\Console\Commands\IntegracaoLimparMensagens;
use App\Enums\EventoIntegracaoEnum;
use App\Enums\StatusMensagemEnum;
use App\Models\CanalIntegracao;
use App\Models\IntegracaoMensagem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Tarefa 8 da Fase 3: retenção de integracao_mensagens (D44).
 */
class LimparMensagensIntegracaoCommandTest extends TestCase
{
    use RefreshDatabase;

    private CanalIntegracao $canal;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-12 04:30:00');
        $this->canal = CanalIntegracao::factory()->create();
    }

    /** @return array<string, IntegracaoMensagem> */
    private function mensagensComIdade(int $dias): array
    {
        $criadaEm = now()->subDays($dias);
        $factory = IntegracaoMensagem::factory()->state(['canal_id' => $this->canal->id, 'created_at' => $criadaEm, 'updated_at' => $criadaEm]);

        return [
            'saida_enviado' => $factory->saida(EventoIntegracaoEnum::LOJA_FECHADA)->create(),
            'saida_pendente' => $factory->saida(EventoIntegracaoEnum::LOJA_FECHADA)->pendente()->create(),
            'saida_falhou' => $factory->saida(EventoIntegracaoEnum::LOJA_FECHADA)->falhou()->create(),
            'entrada_recebido' => $factory->create(),
            'entrada_rejeitado' => $factory->create(['status' => StatusMensagemEnum::REJEITADO, 'http_status' => 422]),
            'entrada_sem_canal' => $factory->create(['canal_id' => null, 'tipo' => 'autenticacao.falhou', 'status' => StatusMensagemEnum::REJEITADO, 'http_status' => 401]),
        ];
    }

    public function test_apaga_so_as_resolvidas_com_mais_de_90_dias(): void
    {
        $antigas = $this->mensagensComIdade(91);
        $recentes = $this->mensagensComIdade(89);

        $this->artisan('integracao:limpar-mensagens')
            ->expectsOutputToContain('4 mensagem(ns) de integração apagada(s)')
            ->assertSuccessful();

        foreach (['saida_enviado', 'entrada_recebido', 'entrada_rejeitado', 'entrada_sem_canal'] as $chave) {
            $this->assertModelMissing($antigas[$chave]);
        }

        $this->assertModelExists($antigas['saida_pendente']);
        $this->assertModelExists($antigas['saida_falhou']);

        foreach ($recentes as $mensagem) {
            $this->assertModelExists($mensagem);
        }
    }

    public function test_respeita_a_opcao_de_dias_e_apaga_em_mais_de_um_lote(): void
    {
        $criadaEm = now()->subDays(31);
        IntegracaoMensagem::factory()
            ->count(IntegracaoLimparMensagens::LOTE + 5)
            ->create(['canal_id' => $this->canal->id, 'created_at' => $criadaEm, 'updated_at' => $criadaEm]);
        $recente = IntegracaoMensagem::factory()->create(['canal_id' => $this->canal->id, 'created_at' => now()->subDays(29)]);

        $this->artisan('integracao:limpar-mensagens', ['--dias' => 30])->assertSuccessful();

        $this->assertSame(1, IntegracaoMensagem::query()->count());
        $this->assertModelExists($recente);
    }

    public function test_apaga_o_evento_de_teste_antigo_em_qualquer_status(): void
    {
        $antiga = now()->subDays(91);
        $recente = now()->subDays(89);
        $teste = IntegracaoMensagem::factory()->saida(EventoIntegracaoEnum::TESTE_PING)->state(['canal_id' => $this->canal->id]);
        $testeFalhouAntigo = $teste->falhou()->create(['created_at' => $antiga]);
        $testePendenteAntigo = $teste->pendente()->create(['created_at' => $antiga]);
        $testeFalhouRecente = $teste->falhou()->create(['created_at' => $recente]);
        $avisoFalhouAntigo = IntegracaoMensagem::factory()->saida(EventoIntegracaoEnum::LOJA_FECHADA)->falhou()->create(['canal_id' => $this->canal->id, 'created_at' => $antiga]);

        $this->artisan('integracao:limpar-mensagens')->assertSuccessful();

        $this->assertModelMissing($testeFalhouAntigo);
        $this->assertModelMissing($testePendenteAntigo);
        $this->assertModelExists($testeFalhouRecente);
        $this->assertModelExists($avisoFalhouAntigo);
    }

    public function test_mensagens_de_canal_em_modo_teste_ficam_porque_o_checklist_usa(): void
    {
        $antiga = now()->subDays(91);
        $deHomologacao = CanalIntegracao::factory()->emTeste()->create();
        $doTeste = IntegracaoMensagem::factory()->state(['canal_id' => $deHomologacao->id, 'created_at' => $antiga]);
        $consultaDaLoja = $doTeste->create();
        $pingEntregue = $doTeste->saida(EventoIntegracaoEnum::TESTE_PING)->create();
        $retiradoEntregue = $doTeste->saida(EventoIntegracaoEnum::PEDIDO_RETIRADO)->create();
        $deProducao = IntegracaoMensagem::factory()->create(['canal_id' => $this->canal->id, 'created_at' => $antiga]);

        $this->artisan('integracao:limpar-mensagens')
            ->expectsOutputToContain('1 mensagem(ns) de integração apagada(s)')
            ->assertSuccessful();

        $this->assertModelExists($consultaDaLoja);
        $this->assertModelExists($pingEntregue);
        $this->assertModelExists($retiradoEntregue);
        $this->assertModelMissing($deProducao);
    }
}

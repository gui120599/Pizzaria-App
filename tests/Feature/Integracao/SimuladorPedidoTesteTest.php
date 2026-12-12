<?php

namespace Tests\Feature\Integracao;

use App\Console\Commands\IntegracaoSimularPedidosTeste;
use App\Enums\DirecaoMensagemEnum;
use App\Enums\StatusMensagemEnum;
use App\Exceptions\SimulacaoPedidoTesteException;
use App\Models\CanalIntegracao;
use App\Models\IntegracaoMensagem;
use App\Models\PedidoExterno;
use App\Services\Integracao\Pedidos\SimuladorPedidoTeste;
use App\Services\Integracao\Pedidos\SituacaoPedidoExterno;
use App\Services\Integracao\Pedidos\StatusExternoPedido;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

/**
 * Fase 4, Tarefa 2: simulador de status dos pedidos de teste (D46) e o avanço
 * automático por comando (D47).
 */
class SimuladorPedidoTesteTest extends TestCase
{
    use RefreshDatabase;

    private CanalIntegracao $canal;

    private SimuladorPedidoTeste $simulador;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
        $this->travelTo('2026-12-11 20:00:00');
        $this->canal = CanalIntegracao::factory()->emTeste()->create([
            'nome' => 'AppX — Homologação',
            'webhook_url' => 'https://app.exemplo.com/webhook',
            'webhook_segredo' => 'segredo',
        ]);
        $this->simulador = app(SimuladorPedidoTeste::class);
    }

    /** @param  array<string, mixed>  $atributos */
    private function pedidoDeTeste(array $atributos = [], ?CanalIntegracao $canal = null): PedidoExterno
    {
        return PedidoExterno::factory()->deTeste()->doCanal($canal ?? $this->canal)->create($atributos);
    }

    /** @return list<string> tipos das mensagens de saída, na ordem de gravação */
    private function eventos(): array
    {
        return IntegracaoMensagem::query()
            ->where('direcao', DirecaoMensagemEnum::SAIDA)
            ->orderBy('id')
            ->pluck('tipo')
            ->all();
    }

    /** @return array<string, mixed> */
    private function dadosDoUltimo(): array
    {
        return IntegracaoMensagem::query()->where('direcao', DirecaoMensagemEnum::SAIDA)->latest('id')->firstOrFail()->payload['dados'];
    }

    /**
     * Roda o comando `$vezes` vezes, um minuto entre elas. Com `$entregarAvisos`,
     * os avisos gravados em cada execução viram `enviado` antes da seguinte,
     * como se o webhook do parceiro tivesse respondido 2xx.
     */
    private function simularVezes(int $vezes, bool $entregarAvisos = true): void
    {
        for ($i = 0; $i < $vezes; $i++) {
            $this->artisan('integracao:simular-pedidos-teste')->assertSuccessful();

            if ($entregarAvisos) {
                IntegracaoMensagem::query()
                    ->where('direcao', DirecaoMensagemEnum::SAIDA)
                    ->where('status', StatusMensagemEnum::PENDENTE)
                    ->update(['status' => StatusMensagemEnum::ENVIADO->value, 'tentativas' => 1, 'enviado_em' => now()]);
            }

            $this->travel(1)->minutes();
        }
    }

    public function test_aceitar_grava_o_tempo_e_publica_pedido_aceito_com_o_corpo_do_get(): void
    {
        $pedido = $this->pedidoDeTeste(['id_externo' => 'APPX-1']);
        $this->travel(2)->minutes();

        $this->simulador->aceitar($pedido, 45);

        $pedido->refresh();
        $this->assertSame(StatusExternoPedido::ACEITO, $pedido->status_externo);
        $this->assertSame(45, $pedido->tempo_estimado_minutos);
        $this->assertTrue($pedido->status_atualizado_em->equalTo(now()));
        $this->assertSame(['pedido.aceito'], $this->eventos());

        $mensagem = IntegracaoMensagem::query()->where('direcao', DirecaoMensagemEnum::SAIDA)->sole();
        $this->assertSame($this->canal->id, $mensagem->canal_id);
        $this->assertNull($mensagem->pedido_id);
        $this->assertEquals([
            'pedido_id' => null,
            'id_externo' => 'APPX-1',
            'status' => StatusExternoPedido::ACEITO,
            'status_atualizado_em' => now()->toIso8601String(),
            'tempo_estimado_minutos' => 45,
            'motivo' => null,
            'alertas' => [],
        ], $mensagem->payload['dados']);
    }

    public function test_cada_passo_do_ciclo_publica_o_evento_do_status_com_o_corpo_da_situacao(): void
    {
        $pedido = $this->pedidoDeTeste();
        $passos = [
            'pedido.aceito' => fn () => $this->simulador->aceitar($pedido, 30),
            'pedido.em_preparo' => fn () => $this->simulador->iniciarPreparo($pedido),
            'pedido.pronto' => fn () => $this->simulador->pronto($pedido),
            'pedido.retirado' => fn () => $this->simulador->retirado($pedido),
        ];

        foreach ($passos as $evento => $passo) {
            $this->travel(1)->minutes();
            $passo();

            $this->assertSame($evento, IntegracaoMensagem::query()->latest('id')->value('tipo'));
            $this->assertEquals(SituacaoPedidoExterno::de($pedido->refresh()), $this->dadosDoUltimo());
        }

        $this->assertSame(['pedido.aceito', 'pedido.em_preparo', 'pedido.pronto', 'pedido.retirado'], $this->eventos());
        $this->assertSame(StatusExternoPedido::RETIRADO, $pedido->status_externo);
    }

    public function test_recusar_publica_pedido_recusado_com_o_motivo(): void
    {
        $pedido = $this->pedidoDeTeste();

        $this->simulador->recusar($pedido, 'Produto indisponível (Acabou a calabresa)');

        $this->assertSame(StatusExternoPedido::RECUSADO, $pedido->refresh()->status_externo);
        $this->assertSame(['pedido.recusado'], $this->eventos());
        $this->assertSame('Produto indisponível (Acabou a calabresa)', $this->dadosDoUltimo()['motivo']);
        $this->assertEquals(SituacaoPedidoExterno::de($pedido), $this->dadosDoUltimo());
    }

    public function test_cancelar_vale_depois_do_aceite_inclusive_retirado_e_publica_pedido_cancelado(): void
    {
        $emPreparo = $this->pedidoDeTeste(['status_externo' => StatusExternoPedido::EM_PREPARO]);
        $retirado = $this->pedidoDeTeste(['status_externo' => StatusExternoPedido::RETIRADO]);

        $this->simulador->cancelar($emPreparo, 'Demora no atendimento');
        $this->simulador->cancelar($retirado, 'Erro no lançamento');

        $this->assertSame(StatusExternoPedido::CANCELADO, $emPreparo->refresh()->status_externo);
        $this->assertSame(StatusExternoPedido::CANCELADO, $retirado->refresh()->status_externo);
        $this->assertSame(['pedido.cancelado', 'pedido.cancelado'], $this->eventos());
        $this->assertSame('Erro no lançamento', $this->dadosDoUltimo()['motivo']);
    }

    public function test_transicao_invalida_e_recusada_sem_gravar_nem_publicar(): void
    {
        $aguardando = $this->pedidoDeTeste();
        $aceito = $this->pedidoDeTeste(['status_externo' => StatusExternoPedido::ACEITO]);
        $concluido = $this->pedidoDeTeste(['status_externo' => StatusExternoPedido::CONCLUIDO]);

        $tentativas = [
            fn () => $this->simulador->iniciarPreparo($aguardando),
            fn () => $this->simulador->cancelar($aguardando, 'motivo'),
            fn () => $this->simulador->recusar($aceito, 'motivo'),
            fn () => $this->simulador->retirado($aceito),
            fn () => $this->simulador->cancelar($concluido, 'motivo'),
            fn () => $this->simulador->aceitar($aguardando, 3),
            fn () => $this->simulador->aceitar($aguardando, 241),
        ];

        foreach ($tentativas as $tentativa) {
            try {
                $tentativa();
                $this->fail('A transição inválida deveria ter sido recusada.');
            } catch (SimulacaoPedidoTesteException $erro) {
                $this->assertNotSame('', $erro->getMessage());
            }
        }

        $this->assertSame(StatusExternoPedido::AGUARDANDO_ACEITE, $aguardando->refresh()->status_externo);
        $this->assertSame(StatusExternoPedido::ACEITO, $aceito->refresh()->status_externo);
        $this->assertSame([], $this->eventos());
    }

    public function test_mensagem_da_transicao_invalida_diz_o_status_atual(): void
    {
        $pedido = $this->pedidoDeTeste(['id_externo' => 'APPX-9', 'status_externo' => StatusExternoPedido::PRONTO]);

        $this->expectException(SimulacaoPedidoTesteException::class);
        $this->expectExceptionMessage('O pedido APPX-9 não pode ser aceito: o status atual é "Pronto".');

        $this->simulador->aceitar($pedido, 30);
    }

    public function test_pedido_real_nao_e_simulado(): void
    {
        $real = PedidoExterno::factory()->doCanal($this->canal)->create();

        try {
            $this->simulador->aceitar($real, 30);
            $this->fail('O pedido real não pode ser simulado.');
        } catch (SimulacaoPedidoTesteException) {
        }

        $this->expectException(SimulacaoPedidoTesteException::class);
        $this->simulador->avancarUmPasso($real);
    }

    public function test_comando_leva_do_aguardando_ao_concluido_em_cinco_execucoes_e_para(): void
    {
        $pedido = $this->pedidoDeTeste();
        $esperados = [
            StatusExternoPedido::ACEITO,
            StatusExternoPedido::EM_PREPARO,
            StatusExternoPedido::PRONTO,
            StatusExternoPedido::RETIRADO,
            StatusExternoPedido::CONCLUIDO,
        ];

        foreach ($esperados as $status) {
            $this->simularVezes(1);
            $this->assertSame($status, $pedido->refresh()->status_externo);
        }

        $this->assertSame(30, $pedido->tempo_estimado_minutos);
        $this->assertSame(['pedido.aceito', 'pedido.em_preparo', 'pedido.pronto', 'pedido.retirado'], $this->eventos());

        $this->simularVezes(2);

        $this->assertSame(StatusExternoPedido::CONCLUIDO, $pedido->refresh()->status_externo);
        $this->assertCount(4, $this->eventos());
    }

    public function test_comando_nao_avanca_o_pedido_com_aviso_pendente_ate_o_aviso_sair(): void
    {
        $pedido = $this->pedidoDeTeste(['id_externo' => 'APPX-20']);
        $outro = $this->pedidoDeTeste(['id_externo' => 'APPX-21']);

        $this->simularVezes(1, entregarAvisos: false);
        $aceitoDoPedido = IntegracaoMensagem::query()->where('payload->dados->id_externo', 'APPX-20')->sole();
        IntegracaoMensagem::query()->where('payload->dados->id_externo', 'APPX-21')->update(['status' => StatusMensagemEnum::ENVIADO->value]);
        $aceitoDoPedido->update(['tentativas' => 1, 'proxima_tentativa_em' => now()->addMinute(), 'ultimo_erro' => 'O app respondeu HTTP 500.']);

        $this->simularVezes(2, entregarAvisos: false);

        $this->assertSame(StatusExternoPedido::ACEITO, $pedido->refresh()->status_externo, 'Espera o pedido.aceito sair.');
        $this->assertSame(StatusExternoPedido::EM_PREPARO, $outro->refresh()->status_externo, 'O aviso pendente de um pedido não segura o outro.');

        $aceitoDoPedido->update(['status' => StatusMensagemEnum::FALHOU->value, 'tentativas' => 5]);
        $this->simularVezes(1, entregarAvisos: false);

        $this->assertSame(StatusExternoPedido::EM_PREPARO, $pedido->refresh()->status_externo, 'Depois que o aviso falha de vez, o pedido volta a andar.');
    }

    public function test_comando_avanca_no_maximo_50_pedidos_por_execucao_os_mais_antigos_primeiro(): void
    {
        $pedidos = PedidoExterno::factory()->deTeste()->doCanal($this->canal)->count(IntegracaoSimularPedidosTeste::LIMITE_POR_EXECUCAO + 1)->create();

        $this->artisan('integracao:simular-pedidos-teste')
            ->expectsOutput('Pedidos de teste avançados: 50. Com erro: 0.')
            ->assertSuccessful();

        $this->assertSame(StatusExternoPedido::ACEITO, $pedidos->first()->refresh()->status_externo);
        $this->assertSame(StatusExternoPedido::AGUARDANDO_ACEITE, $pedidos->last()->refresh()->status_externo);
    }

    public function test_pedido_com_aviso_pendente_nao_ocupa_lugar_no_lote(): void
    {
        $pedidos = PedidoExterno::factory()->deTeste()->doCanal($this->canal)->count(IntegracaoSimularPedidosTeste::LIMITE_POR_EXECUCAO + 1)->create();
        $this->simulador->aceitar($pedidos->first(), 30);

        $this->artisan('integracao:simular-pedidos-teste')
            ->expectsOutput('Pedidos de teste avançados: 50. Com erro: 0.')
            ->assertSuccessful();

        $this->assertSame(StatusExternoPedido::ACEITO, $pedidos->first()->refresh()->status_externo, 'Espera o pedido.aceito sair.');
        $this->assertSame(StatusExternoPedido::ACEITO, $pedidos->last()->refresh()->status_externo);
    }

    public function test_recusar_na_observacao_do_pedido_ou_do_item_recusa_no_primeiro_passo(): void
    {
        $noPedido = $this->pedidoDeTeste(['payload_original' => ['observacao' => 'Teste #RECUSAR por favor', 'itens' => []]]);
        $noItem = $this->pedidoDeTeste(['payload_original' => ['itens' => [['observacao' => null], ['observacao' => 'sem cebola #recusar']]]]);
        $normal = $this->pedidoDeTeste(['payload_original' => ['observacao' => 'sem cebola', 'itens' => [['observacao' => 'recusar']]]]);

        $this->simularVezes(1);

        $this->assertSame(StatusExternoPedido::RECUSADO, $noPedido->refresh()->status_externo);
        $this->assertSame('Teste de recusa', $noPedido->motivo_externo);
        $this->assertSame(StatusExternoPedido::RECUSADO, $noItem->refresh()->status_externo);
        $this->assertSame(StatusExternoPedido::ACEITO, $normal->refresh()->status_externo);
        $this->assertSame(['pedido.recusado', 'pedido.recusado', 'pedido.aceito'], $this->eventos());

        $this->simularVezes(1);

        $this->assertSame(StatusExternoPedido::RECUSADO, $noPedido->refresh()->status_externo, 'Recusado é terminal.');
    }

    public function test_simulacao_desligada_nao_avanca(): void
    {
        $this->canal->update(['configuracoes' => [CanalIntegracao::CONFIG_SIMULACAO_AUTOMATICA => false]]);
        $pedido = $this->pedidoDeTeste();

        $this->simularVezes(2);

        $this->assertSame(StatusExternoPedido::AGUARDANDO_ACEITE, $pedido->refresh()->status_externo);
        $this->assertSame([], $this->eventos());
    }

    public function test_simulacao_ligada_por_padrao_e_quando_a_configuracao_diz_que_sim(): void
    {
        $semChave = $this->pedidoDeTeste();
        $ligado = CanalIntegracao::factory()->emTeste()->create(['configuracoes' => [CanalIntegracao::CONFIG_SIMULACAO_AUTOMATICA => true]]);
        $doLigado = $this->pedidoDeTeste(canal: $ligado);

        $this->simularVezes(1);

        $this->assertSame(StatusExternoPedido::ACEITO, $semChave->refresh()->status_externo);
        $this->assertSame(StatusExternoPedido::ACEITO, $doLigado->refresh()->status_externo);
    }

    public function test_canal_fora_do_modo_teste_ou_inativo_nao_e_tocado(): void
    {
        $deProducao = CanalIntegracao::factory()->create();
        $inativo = CanalIntegracao::factory()->emTeste()->inativo()->create();
        $testeDeCanalQueSaiuDoModoTeste = $this->pedidoDeTeste(canal: $deProducao);
        $doInativo = $this->pedidoDeTeste(canal: $inativo);

        $this->simularVezes(2);

        $this->assertSame(StatusExternoPedido::AGUARDANDO_ACEITE, $testeDeCanalQueSaiuDoModoTeste->refresh()->status_externo);
        $this->assertSame(StatusExternoPedido::AGUARDANDO_ACEITE, $doInativo->refresh()->status_externo);
    }

    public function test_pedido_real_nunca_e_tocado_pelo_comando(): void
    {
        $real = PedidoExterno::factory()->doCanal($this->canal)->create();

        $this->simularVezes(2);

        $this->assertSame(StatusExternoPedido::AGUARDANDO_ACEITE, $real->refresh()->status_externo);
        $this->assertSame('INICIADO', $real->pedido->pedido_status);
        $this->assertSame([], $this->eventos());
    }

    public function test_comando_esta_agendado_a_cada_minuto_sem_sobreposicao(): void
    {
        $evento = collect(app(Schedule::class)->events())
            ->first(fn ($evento): bool => str_contains((string) $evento->command, 'integracao:simular-pedidos-teste'));

        $this->assertNotNull($evento);
        $this->assertSame('* * * * *', $evento->expression);
        $this->assertTrue($evento->withoutOverlapping);
        $this->assertTrue($evento->onOneServer);
        $this->assertTrue($evento->runInBackground);
    }
}

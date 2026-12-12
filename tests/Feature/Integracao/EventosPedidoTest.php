<?php

namespace Tests\Feature\Integracao;

use App\Enums\DirecaoMensagemEnum;
use App\Enums\MotivoCancelamentoEnum;
use App\Enums\PedidoOrigemEnum;
use App\Enums\StatusPedidoEnum;
use App\Filament\Pages\PainelPedidos;
use App\Models\CanalIntegracao;
use App\Models\IntegracaoMensagem;
use App\Models\OpcoesPagamento;
use App\Models\Pedido;
use App\Models\PedidoExterno;
use App\Models\Produto;
use App\Models\User;
use App\Services\Integracao\Pedidos\CriadorDePedidoExterno;
use App\Services\Integracao\Pedidos\StatusExternoPedido;
use App\Services\Integracao\TokenCanalService;
use App\Services\PedidoStatusService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\Support\CenarioPedidoExterno;
use Tests\TestCase;

/**
 * D34 e D35: a troca do status do contrato de um pedido de app grava o evento
 * `pedido.*` no outbox, com `dados` igual ao GET do pedido; o cancelamento
 * pedido pelo app e o `concluido` não geram evento.
 */
class EventosPedidoTest extends TestCase
{
    use CenarioPedidoExterno, RefreshDatabase;

    private Produto $calabresa;

    private PedidoStatusService $status;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
        $this->seed(PermissionSeeder::class);
        Carbon::setTestNow('2026-12-11 20:00:00');

        $formaDoCanal = OpcoesPagamento::create([
            'opcaopag_nome' => 'Online – AppX',
            'opcaopag_desc_nfe' => 'others',
            'opcaopag_tipo_taxa' => 'N/A',
            'opcaopag_envio_automatico_nfe' => false,
        ]);
        $this->canal = CanalIntegracao::factory()->create([
            'nome' => 'AppX',
            'forma_pagamento_id' => $formaDoCanal->id,
            'tempo_preparo_minutos' => 35,
            'webhook_url' => 'https://app.exemplo.com/webhook',
            'webhook_segredo' => 'segredo',
        ]);
        $this->calabresa = $this->produto($this->categoria('Pizza Grande'), 'Calabresa');
        $this->publicar($this->calabresa, 50.00);
        $this->status = app(PedidoStatusService::class);

        $this->actingAs($this->gerente());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function gerente(): User
    {
        $user = User::factory()->create(['name_first' => 'Gerente']);
        $user->assignRole('Gerente');
        $user->givePermissionTo([
            Permission::findOrCreate('view_any:pedido'),
            Permission::findOrCreate('cancel:pedido'),
        ]);

        return $user;
    }

    private function pedidoDoApp(string $idExterno = 'APPX-1'): Pedido
    {
        $dados = $this->pedido([$this->item($this->calabresa, 50.00)], subtotal: 50.00);
        $dados['id_externo'] = $idExterno;

        return app(CriadorDePedidoExterno::class)->criar($this->canal->refresh(), $dados)->pedido;
    }

    private function aceitarNoPainel(Pedido $pedido, int $tempoEstimado = 50): void
    {
        Livewire::test(PainelPedidos::class)
            ->callAction('aceitarDoApp', data: ['tempo_estimado' => $tempoEstimado], arguments: ['pedido' => $pedido->id])
            ->assertHasNoActionErrors();
    }

    /** @return list<string> tipos das mensagens de saída do pedido, na ordem de gravação */
    private function eventos(?Pedido $pedido = null): array
    {
        return IntegracaoMensagem::query()
            ->where('direcao', DirecaoMensagemEnum::SAIDA)
            ->when($pedido, fn ($query) => $query->where('pedido_id', $pedido->id))
            ->orderBy('id')
            ->pluck('tipo')
            ->all();
    }

    /** @return array<string, mixed> `dados` do último evento de saída gravado */
    private function dadosDoUltimo(): array
    {
        return IntegracaoMensagem::where('direcao', DirecaoMensagemEnum::SAIDA)->latest('id')->firstOrFail()->payload['dados'];
    }

    public function test_aceitar_no_painel_gera_pedido_aceito_com_o_tempo_estimado(): void
    {
        $pedido = $this->pedidoDoApp();

        $this->aceitarNoPainel($pedido, 50);

        $this->assertSame(['pedido.aceito'], $this->eventos($pedido));
        $mensagem = IntegracaoMensagem::where('direcao', DirecaoMensagemEnum::SAIDA)->sole();
        $this->assertSame($this->canal->id, $mensagem->canal_id);
        $this->assertSame('pedido.aceito', $mensagem->payload['evento']);
        $this->assertEquals([
            'pedido_id' => $pedido->id,
            'id_externo' => 'APPX-1',
            'status' => StatusExternoPedido::ACEITO,
            'status_atualizado_em' => now()->toIso8601String(),
            'tempo_estimado_minutos' => 50,
            'motivo' => null,
            'alertas' => [],
        ], $mensagem->payload['dados']);
    }

    public function test_ciclo_completo_gera_os_quatro_eventos_em_ordem_e_a_venda_nao_gera_concluido(): void
    {
        $pedido = $this->pedidoDoApp();

        $this->aceitarNoPainel($pedido);
        Livewire::test(PainelPedidos::class)
            ->callAction('aceitar', arguments: ['pedido' => $pedido->id])
            ->callAction('avancar', arguments: ['pedido' => $pedido->id])
            ->callAction('avancar', arguments: ['pedido' => $pedido->id]);

        $pedido->refresh();
        $this->assertSame(StatusPedidoEnum::FINALIZADO->value, $pedido->pedido_status, 'O "Retirado" cria a venda, que finaliza o pedido.');
        $this->assertSame(StatusExternoPedido::CONCLUIDO, PedidoExterno::where('pedido_id', $pedido->id)->value('status_externo'));
        $this->assertSame(['pedido.aceito', 'pedido.em_preparo', 'pedido.pronto', 'pedido.retirado'], $this->eventos($pedido));
        $this->assertSame(StatusExternoPedido::RETIRADO, $this->dadosDoUltimo()['status']);
    }

    public function test_recusar_no_painel_gera_pedido_recusado_com_o_motivo(): void
    {
        $pedido = $this->pedidoDoApp();

        Livewire::test(PainelPedidos::class)
            ->callAction('rejeitar', data: ['motivo' => 'produto_indisponivel', 'observacao' => 'Acabou a calabresa'], arguments: ['pedido' => $pedido->id])
            ->assertHasNoActionErrors();

        $this->assertSame(['pedido.recusado'], $this->eventos($pedido));
        $this->assertSame(StatusExternoPedido::RECUSADO, $this->dadosDoUltimo()['status']);
        $this->assertSame('Produto indisponível (Acabou a calabresa)', $this->dadosDoUltimo()['motivo']);
    }

    public function test_cancelar_depois_do_aceite_gera_pedido_cancelado_com_o_motivo(): void
    {
        $pedido = $this->pedidoDoApp();
        $this->aceitarNoPainel($pedido);
        $this->status->aceitar($pedido->refresh());

        Livewire::test(PainelPedidos::class)
            ->callAction('cancelar', data: ['motivo' => 'demora'], arguments: ['pedido' => $pedido->id])
            ->assertHasNoActionErrors();

        $this->assertSame(StatusPedidoEnum::CANCELADO->value, $pedido->refresh()->pedido_status);
        $this->assertSame(['pedido.aceito', 'pedido.em_preparo', 'pedido.cancelado'], $this->eventos($pedido));
        $this->assertSame(StatusExternoPedido::CANCELADO, $this->dadosDoUltimo()['status']);
        $this->assertSame('Demora no atendimento', $this->dadosDoUltimo()['motivo']);
    }

    public function test_cancelamento_pedido_pelo_app_nao_gera_evento(): void
    {
        $token = app(TokenCanalService::class)->gerar($this->canal);
        $aguardando = $this->pedidoDoApp('APPX-1');
        $aceito = $this->pedidoDoApp('APPX-2');
        $this->aceitarNoPainel($aceito);

        $this->withToken($token)->postJson('/api/parceiros/v1/pedidos/APPX-1/cancelamento', ['motivo' => 'desisti'])->assertOk();
        $this->withToken($token)->postJson('/api/parceiros/v1/pedidos/APPX-2/cancelamento', ['motivo' => 'desisti'])->assertOk();

        $this->assertSame(StatusPedidoEnum::CANCELADO->value, $aguardando->refresh()->pedido_status);
        $this->assertSame(StatusPedidoEnum::CANCELADO->value, $aceito->refresh()->pedido_status);
        $this->assertSame([], $this->eventos($aguardando));
        $this->assertSame(['pedido.aceito'], $this->eventos($aceito));
    }

    public function test_cancelamento_negado_ao_app_e_feito_depois_pela_equipe_gera_evento(): void
    {
        $token = app(TokenCanalService::class)->gerar($this->canal);
        $pedido = $this->pedidoDoApp();
        $this->aceitarNoPainel($pedido);
        $this->status->aceitar($pedido->refresh());

        $this->withToken($token)->postJson('/api/parceiros/v1/pedidos/APPX-1/cancelamento', ['motivo' => 'demorou'])->assertStatus(409);
        $this->status->cancelar($pedido->refresh(), null, MotivoCancelamentoEnum::CLIENTE_DESISTIU, 'A pedido do app');

        $this->assertSame(['pedido.aceito', 'pedido.em_preparo', 'pedido.cancelado'], $this->eventos($pedido));
    }

    public function test_desfazer_o_retirado_gera_pedido_cancelado(): void
    {
        $this->canal->update(['forma_pagamento_id' => null]);
        $pedido = $this->pedidoDoApp();
        $this->aceitarNoPainel($pedido);
        $this->status->aceitar($pedido->refresh());
        $this->status->avancar($pedido->refresh());
        $this->status->marcarEntregue($pedido->refresh());
        $this->assertSame(StatusPedidoEnum::ENTREGUE->value, $pedido->refresh()->pedido_status, 'Sem forma do canal a venda não sai.');

        $this->status->cancelarEntregue($pedido, null, MotivoCancelamentoEnum::OUTRO, 'Retirado por engano');

        $this->assertSame(['pedido.aceito', 'pedido.em_preparo', 'pedido.pronto', 'pedido.retirado', 'pedido.cancelado'], $this->eventos($pedido));
        $this->assertSame('Outro (Retirado por engano)', $this->dadosDoUltimo()['motivo']);
    }

    public function test_pedido_que_nao_e_de_app_nao_gera_evento(): void
    {
        $pedido = Pedido::create([
            'pedido_status' => StatusPedidoEnum::INICIADO->value,
            'pedido_origem' => PedidoOrigemEnum::CARDAPIO,
            'pedido_datahora_abertura' => now(),
        ]);

        $this->status->confirmar($pedido);
        $this->status->aceitar($pedido->refresh());
        $this->status->cancelar($pedido->refresh(), null, MotivoCancelamentoEnum::DEMORA);

        $this->assertSame([], $this->eventos());
    }

    public function test_canal_sem_webhook_nao_gera_evento(): void
    {
        $this->canal->update(['webhook_url' => null]);
        $pedido = $this->pedidoDoApp();

        $this->aceitarNoPainel($pedido);
        $this->status->aceitar($pedido->refresh());

        $this->assertSame(StatusExternoPedido::EM_PREPARO, PedidoExterno::where('pedido_id', $pedido->id)->value('status_externo'));
        $this->assertSame([], $this->eventos());
    }
}

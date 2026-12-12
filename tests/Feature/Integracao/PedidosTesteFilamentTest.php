<?php

namespace Tests\Feature\Integracao;

use App\Enums\DirecaoMensagemEnum;
use App\Enums\EventoIntegracaoEnum;
use App\Enums\StatusMensagemEnum;
use App\Filament\Resources\CanaisIntegracao\Pages\EditCanalIntegracao;
use App\Filament\Resources\CanaisIntegracao\RelationManagers\PedidosTesteRelationManager;
use App\Filament\Resources\CanaisIntegracao\Schemas\CanalIntegracaoForm;
use App\Models\CanalIntegracao;
use App\Models\IntegracaoMensagem;
use App\Models\PedidoExterno;
use App\Models\User;
use App\Services\Integracao\Pedidos\SimuladorPedidoTeste;
use App\Services\Integracao\Pedidos\StatusExternoPedido;
use Database\Seeders\PermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Fase 4, Tarefa 3: aba "Pedidos de teste" do canal (D46), aviso ao desligar
 * o modo teste (D49) e a seção "Homologação" (D51).
 */
class PedidosTesteFilamentTest extends TestCase
{
    use RefreshDatabase;

    private CanalIntegracao $canal;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
        $this->travelTo('2026-12-11 20:00:00');
        $this->actingAs(User::factory()->admin()->create(['name_first' => 'Admin']));
        $this->canal = CanalIntegracao::factory()->emTeste()->create([
            'nome' => 'AppX — Homologação',
            'webhook_url' => 'https://app.exemplo.com/webhook',
            'webhook_segredo' => 'segredo',
        ]);
    }

    /** @param  array<string, mixed>  $atributos */
    private function pedidoDeTeste(array $atributos = [], ?CanalIntegracao $canal = null): PedidoExterno
    {
        return PedidoExterno::factory()->deTeste()->doCanal($canal ?? $this->canal)->create($atributos);
    }

    private function relationManager(?CanalIntegracao $canal = null): Testable
    {
        return Livewire::test(PedidosTesteRelationManager::class, [
            'ownerRecord' => $canal ?? $this->canal,
            'pageClass' => EditCanalIntegracao::class,
        ]);
    }

    /** @return list<string> */
    private function eventos(): array
    {
        return IntegracaoMensagem::query()->where('direcao', DirecaoMensagemEnum::SAIDA)->orderBy('id')->pluck('tipo')->all();
    }

    public function test_aba_aparece_em_modo_teste_ou_com_pedidos_de_teste(): void
    {
        $deProducao = CanalIntegracao::factory()->create();

        $this->assertTrue(PedidosTesteRelationManager::canViewForRecord($this->canal, EditCanalIntegracao::class));
        $this->assertFalse(PedidosTesteRelationManager::canViewForRecord($deProducao, EditCanalIntegracao::class));
        $this->get(EditCanalIntegracao::getUrl(['record' => $this->canal]))->assertOk()->assertSee('Pedidos de teste');
        $this->get(EditCanalIntegracao::getUrl(['record' => $deProducao]))->assertOk()->assertDontSee('Pedidos de teste');

        $this->pedidoDeTeste(canal: $deProducao);

        $this->assertTrue(PedidosTesteRelationManager::canViewForRecord($deProducao, EditCanalIntegracao::class));
        $this->get(EditCanalIntegracao::getUrl(['record' => $deProducao]))->assertSee('Pedidos de teste');
    }

    public function test_lista_so_os_pedidos_de_teste_do_canal(): void
    {
        $teste = $this->pedidoDeTeste(['id_externo' => 'APPX-1']);
        $real = PedidoExterno::factory()->doCanal($this->canal)->create();
        $deOutroCanal = $this->pedidoDeTeste(canal: CanalIntegracao::factory()->emTeste()->create());

        $this->relationManager()
            ->assertCanSeeTableRecords([$teste])
            ->assertCanNotSeeTableRecords([$real, $deOutroCanal]);
    }

    public function test_aceitar_grava_o_tempo_e_publica_pedido_aceito(): void
    {
        $pedido = $this->pedidoDeTeste();

        $this->relationManager()
            ->callAction(TestAction::make(SimuladorPedidoTeste::ACEITAR)->table($pedido), ['tempo_estimado' => 45])
            ->assertHasNoActionErrors()
            ->assertNotified();

        $pedido->refresh();
        $this->assertSame(StatusExternoPedido::ACEITO, $pedido->status_externo);
        $this->assertSame(45, $pedido->tempo_estimado_minutos);
        $this->assertSame(['pedido.aceito'], $this->eventos());
    }

    public function test_aceitar_exige_tempo_entre_5_e_240(): void
    {
        $pedido = $this->pedidoDeTeste();

        $this->relationManager()
            ->callAction(TestAction::make(SimuladorPedidoTeste::ACEITAR)->table($pedido), ['tempo_estimado' => 3])
            ->assertHasActionErrors(['tempo_estimado']);

        $this->assertSame(StatusExternoPedido::AGUARDANDO_ACEITE, $pedido->refresh()->status_externo);
    }

    public function test_preparo_pronto_retirado_e_cancelar_mudam_o_status_e_publicam_os_eventos(): void
    {
        $pedido = $this->pedidoDeTeste(['status_externo' => StatusExternoPedido::ACEITO]);

        $this->relationManager()
            ->callAction(TestAction::make(SimuladorPedidoTeste::INICIAR_PREPARO)->table($pedido))
            ->callAction(TestAction::make(SimuladorPedidoTeste::PRONTO)->table($pedido))
            ->callAction(TestAction::make(SimuladorPedidoTeste::RETIRADO)->table($pedido))
            ->callAction(TestAction::make(SimuladorPedidoTeste::CANCELAR)->table($pedido), ['motivo' => 'erro_lancamento'])
            ->assertHasNoActionErrors();

        $this->assertSame(StatusExternoPedido::CANCELADO, $pedido->refresh()->status_externo);
        $this->assertSame('Erro no lançamento', $pedido->motivo_externo);
        $this->assertSame(['pedido.em_preparo', 'pedido.pronto', 'pedido.retirado', 'pedido.cancelado'], $this->eventos());
    }

    public function test_recusar_usa_os_motivos_da_recusa_real(): void
    {
        $pedido = $this->pedidoDeTeste();

        $this->relationManager()
            ->callAction(TestAction::make(SimuladorPedidoTeste::RECUSAR)->table($pedido), ['motivo' => 'produto_indisponivel', 'observacao' => 'Acabou a calabresa'])
            ->assertHasNoActionErrors();

        $this->assertSame(StatusExternoPedido::RECUSADO, $pedido->refresh()->status_externo);
        $this->assertSame('Produto indisponível (Acabou a calabresa)', $pedido->motivo_externo);
        $this->assertSame(['pedido.recusado'], $this->eventos());
    }

    public function test_recusar_exige_o_motivo(): void
    {
        $pedido = $this->pedidoDeTeste();

        $this->relationManager()
            ->callAction(TestAction::make(SimuladorPedidoTeste::RECUSAR)->table($pedido), ['motivo' => null])
            ->assertHasActionErrors(['motivo']);

        $this->assertSame(StatusExternoPedido::AGUARDANDO_ACEITE, $pedido->refresh()->status_externo);
    }

    public function test_so_aparecem_as_acoes_que_valem_para_o_status(): void
    {
        $aguardando = $this->pedidoDeTeste();
        $concluido = $this->pedidoDeTeste(['status_externo' => StatusExternoPedido::CONCLUIDO]);
        $retirado = $this->pedidoDeTeste(['status_externo' => StatusExternoPedido::RETIRADO]);

        $this->relationManager()
            ->assertActionVisible(TestAction::make(SimuladorPedidoTeste::ACEITAR)->table($aguardando))
            ->assertActionVisible(TestAction::make(SimuladorPedidoTeste::RECUSAR)->table($aguardando))
            ->assertActionHidden(TestAction::make(SimuladorPedidoTeste::INICIAR_PREPARO)->table($aguardando))
            ->assertActionHidden(TestAction::make(SimuladorPedidoTeste::PRONTO)->table($aguardando))
            ->assertActionHidden(TestAction::make(SimuladorPedidoTeste::RETIRADO)->table($aguardando))
            ->assertActionHidden(TestAction::make(SimuladorPedidoTeste::CANCELAR)->table($aguardando))
            ->assertActionVisible(TestAction::make(SimuladorPedidoTeste::CANCELAR)->table($retirado))
            ->assertActionHidden(TestAction::make(SimuladorPedidoTeste::RECUSAR)->table($retirado))
            ->assertActionHidden(TestAction::make(SimuladorPedidoTeste::ACEITAR)->table($concluido))
            ->assertActionHidden(TestAction::make(SimuladorPedidoTeste::CANCELAR)->table($concluido))
            ->assertActionVisible(TestAction::make('ver')->table($concluido));
    }

    public function test_ver_mostra_itens_alertas_e_payload(): void
    {
        $pedido = $this->pedidoDeTeste([
            'itens_resumo' => [[
                'produto' => 'Pizza Grande',
                'sabores' => ['1/2 Calabresa', '1/2 Portuguesa'],
                'opcoes' => ['Borda catupiry'],
                'quantidade' => 2,
                'valor' => 100,
                'observacao' => 'sem cebola',
            ]],
            'alertas' => [['tipo' => 'divergencia_preco', 'mensagem' => 'Preço diferente do canal.']],
            'payload_original' => ['id_externo' => 'APPX-77'],
        ]);

        $this->relationManager()
            ->mountAction(TestAction::make('ver')->table($pedido))
            ->assertMountedActionModalSee([
                '2× Pizza Grande: 1/2 Calabresa, 1/2 Portuguesa + Borda catupiry — R$ 100,00 (obs.: sem cebola)',
                'Preço diferente do canal.',
                'APPX-77',
            ]);
    }

    public function test_apagar_remove_so_os_pedidos_de_teste_deste_canal(): void
    {
        $teste = $this->pedidoDeTeste();
        $real = PedidoExterno::factory()->doCanal($this->canal)->create();
        $deOutroCanal = $this->pedidoDeTeste(canal: CanalIntegracao::factory()->emTeste()->create());
        $mensagem = IntegracaoMensagem::factory()->create(['canal_id' => $this->canal->id, 'tipo' => 'pedidos.store', 'http_status' => 201]);

        $this->relationManager()
            ->callAction(TestAction::make('apagarPedidosTeste')->table())
            ->assertNotified('1 pedido(s) de teste apagado(s)');

        $this->assertModelMissing($teste);
        $this->assertModelExists($real);
        $this->assertModelExists($deOutroCanal);
        $this->assertModelExists($mensagem);
    }

    public function test_apagar_remove_os_avisos_pendentes_dos_pedidos_apagados(): void
    {
        $teste = $this->pedidoDeTeste(['id_externo' => 'APPX-1']);
        $outroCanal = CanalIntegracao::factory()->emTeste()->create(['webhook_url' => 'https://app.exemplo.com/webhook']);
        $this->pedidoDeTeste(['id_externo' => 'APPX-1'], $outroCanal);
        $real = PedidoExterno::factory()->doCanal($this->canal)->create(['id_externo' => 'APPX-REAL']);
        $aviso = fn (CanalIntegracao $canal, string $idExterno, array $atributos = []): IntegracaoMensagem => IntegracaoMensagem::factory()
            ->saida(EventoIntegracaoEnum::PEDIDO_ACEITO)
            ->create($atributos + [
                'canal_id' => $canal->id,
                'payload' => ['evento' => 'pedido.aceito', 'id_evento' => (string) Str::uuid(), 'ocorrido_em' => now()->toIso8601String(), 'dados' => ['pedido_id' => null, 'id_externo' => $idExterno]],
            ]);
        $pendenteDoApagado = $aviso($this->canal, 'APPX-1', ['status' => StatusMensagemEnum::PENDENTE, 'tentativas' => 1, 'proxima_tentativa_em' => now()->addMinute()]);
        $enviadoDoApagado = $aviso($this->canal, 'APPX-1');
        $pendenteDeOutroCanal = $aviso($outroCanal, 'APPX-1', ['status' => StatusMensagemEnum::PENDENTE]);
        $pendenteDoReal = $aviso($this->canal, 'APPX-REAL', ['status' => StatusMensagemEnum::PENDENTE, 'pedido_id' => $real->pedido_id]);

        $this->relationManager()
            ->callAction(TestAction::make('apagarPedidosTeste')->table())
            ->assertNotified('1 pedido(s) de teste apagado(s)');

        $this->assertModelMissing($teste);
        $this->assertModelMissing($pendenteDoApagado);
        $this->assertModelExists($enviadoDoApagado);
        $this->assertModelExists($pendenteDeOutroCanal);
        $this->assertModelExists($pendenteDoReal);
    }

    public function test_chave_da_simulacao_automatica_parte_da_configuracao_atual_do_banco(): void
    {
        $tela = $this->relationManager();
        CanalIntegracao::query()->whereKey($this->canal->id)->update(['configuracoes' => json_encode(['gravada_por_outra_tela' => true])]);

        $tela->callAction(TestAction::make('simulacaoAutomatica')->table());

        $this->canal->refresh();
        $this->assertFalse($this->canal->configuracoes[CanalIntegracao::CONFIG_SIMULACAO_AUTOMATICA]);
        $this->assertTrue($this->canal->configuracoes['gravada_por_outra_tela']);
    }

    public function test_chave_da_simulacao_automatica_grava_a_configuracao(): void
    {
        $this->canal->update(['configuracoes' => ['outra' => 'mantida']]);
        $this->assertTrue($this->canal->simulacaoAutomaticaLigada());

        $this->relationManager()->callAction(TestAction::make('simulacaoAutomatica')->table());

        $this->canal->refresh();
        $this->assertFalse($this->canal->configuracoes[CanalIntegracao::CONFIG_SIMULACAO_AUTOMATICA]);
        $this->assertSame('mantida', $this->canal->configuracoes['outra']);

        $this->relationManager()->callAction(TestAction::make('simulacaoAutomatica')->table());

        $this->assertTrue($this->canal->refresh()->simulacaoAutomaticaLigada());
    }

    public function test_sem_permissao_de_editar_o_canal_nao_ve_a_pagina_nem_as_acoes(): void
    {
        $this->seed(PermissionSeeder::class);
        $usuario = User::factory()->gerente()->create(['name_first' => 'Gerente']);
        $usuario->givePermissionTo([
            Permission::firstOrCreate(['name' => 'view_any:canal_integracao', 'guard_name' => 'web']),
            Permission::firstOrCreate(['name' => 'view:canal_integracao', 'guard_name' => 'web']),
        ]);
        $this->actingAs($usuario);
        $pedido = $this->pedidoDeTeste();

        $this->get(EditCanalIntegracao::getUrl(['record' => $this->canal]))->assertForbidden();
        $this->assertFalse(PedidosTesteRelationManager::canViewForRecord($this->canal, EditCanalIntegracao::class));

        $this->relationManager()
            ->assertActionHidden(TestAction::make(SimuladorPedidoTeste::ACEITAR)->table($pedido))
            ->assertActionHidden(TestAction::make(SimuladorPedidoTeste::RECUSAR)->table($pedido))
            ->assertActionHidden(TestAction::make('ver')->table($pedido))
            ->assertActionHidden(TestAction::make('apagarPedidosTeste')->table())
            ->assertActionHidden(TestAction::make('simulacaoAutomatica')->table());

        $this->assertSame(StatusExternoPedido::AGUARDANDO_ACEITE, $pedido->refresh()->status_externo);
    }

    public function test_desligar_o_modo_teste_com_pedidos_de_teste_avisa_sem_impedir(): void
    {
        $this->pedidoDeTeste();

        Livewire::test(EditCanalIntegracao::class, ['record' => $this->canal->getRouteKey()])
            ->fillForm(['modo_teste' => false])
            ->assertSee(CanalIntegracaoForm::AVISO_DESLIGAR_MODO_TESTE)
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Modo teste desligado');

        $this->assertFalse($this->canal->refresh()->modo_teste);
        $this->assertSame(1, PedidoExterno::query()->teste()->count(), 'O pedido continua de teste (D49).');
    }

    public function test_desligar_o_modo_teste_sem_pedidos_de_teste_nao_avisa(): void
    {
        Livewire::test(EditCanalIntegracao::class, ['record' => $this->canal->getRouteKey()])
            ->fillForm(['modo_teste' => false])
            ->assertDontSee(CanalIntegracaoForm::AVISO_DESLIGAR_MODO_TESTE)
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotNotified('Modo teste desligado');
    }

    public function test_secao_de_homologacao_mostra_o_progresso_so_em_modo_teste(): void
    {
        IntegracaoMensagem::factory()->create(['canal_id' => $this->canal->id, 'tipo' => 'loja', 'http_status' => 200]);

        $this->get(EditCanalIntegracao::getUrl(['record' => $this->canal]))
            ->assertOk()
            ->assertSee('Homologação')
            ->assertSee('1 de 12 passos concluídos')
            ->assertSee('✓ 11/12/2026 20:00')
            ->assertSee('pendente');

        $this->canal->update(['modo_teste' => false]);

        $this->get(EditCanalIntegracao::getUrl(['record' => $this->canal]))
            ->assertOk()
            ->assertDontSee('passos concluídos');
    }
}

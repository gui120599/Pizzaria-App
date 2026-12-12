<?php

namespace Tests\Feature\Integracao;

use App\Enums\DirecaoMensagemEnum;
use App\Enums\EventoIntegracaoEnum;
use App\Enums\StatusMensagemEnum;
use App\Filament\Resources\CanaisIntegracao\Pages\EditCanalIntegracao;
use App\Filament\Resources\MensagensIntegracao\IntegracaoMensagemResource;
use App\Filament\Resources\MensagensIntegracao\Pages\ListMensagensIntegracao;
use App\Filament\Resources\MensagensIntegracao\Pages\ViewIntegracaoMensagem;
use App\Models\CanalIntegracao;
use App\Models\IntegracaoMensagem;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Tarefa 7 da Fase 3: tela "Mensagens de integração" com reenvio (D40),
 * evento de teste do canal (D42) e validação da URL do webhook (D43).
 */
class MensagensIntegracaoFilamentTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://app.exemplo.com/webhook';

    private CanalIntegracao $canal;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Notification::fake();
        $this->actingAs(User::factory()->admin()->create(['name_first' => 'Admin']));
        $this->canal = CanalIntegracao::factory()->create([
            'nome' => 'AppX',
            'slug' => 'appx',
            'webhook_url' => self::URL,
            'webhook_segredo' => 'segredo',
        ]);
    }

    private function falhou(array $atributos = []): IntegracaoMensagem
    {
        return IntegracaoMensagem::factory()
            ->saida(EventoIntegracaoEnum::PEDIDO_ACEITO)
            ->falhou()
            ->create($atributos + ['canal_id' => $this->canal->id]);
    }

    private function enviado(array $atributos = []): IntegracaoMensagem
    {
        return IntegracaoMensagem::factory()
            ->saida(EventoIntegracaoEnum::LOJA_ABERTA)
            ->create($atributos + ['canal_id' => $this->canal->id]);
    }

    private function entrada(array $atributos = []): IntegracaoMensagem
    {
        return IntegracaoMensagem::factory()->create($atributos + ['canal_id' => $this->canal->id]);
    }

    /** Corpo da última notificação do Filament na sessão. */
    private function corpoNotificado(): string
    {
        $notificacoes = session('filament.claimed_notifications') ?? session('filament.notifications') ?? [];

        return (string) (collect($notificacoes)->last()['body'] ?? '');
    }

    public function test_lista_mostra_as_mensagens_e_filtra_por_status(): void
    {
        $falhou = $this->falhou();
        $enviado = $this->enviado();
        $entrada = $this->entrada();
        $semCanal = $this->entrada(['canal_id' => null, 'tipo' => 'autenticacao.falhou', 'status' => StatusMensagemEnum::REJEITADO, 'http_status' => 401]);

        Livewire::test(ListMensagensIntegracao::class)
            ->assertCanSeeTableRecords([$falhou, $enviado, $entrada, $semCanal])
            ->assertSee('Sem canal')
            ->assertSee('Pedido aceito')
            ->filterTable('status', [StatusMensagemEnum::FALHOU->value])
            ->assertCanSeeTableRecords([$falhou])
            ->assertCanNotSeeTableRecords([$enviado, $entrada, $semCanal]);
    }

    public function test_lista_filtra_por_canal_direcao_tipo_e_periodo(): void
    {
        $outroCanal = CanalIntegracao::factory()->create(['nome' => 'AppY']);
        $antiga = $this->enviado(['created_at' => now()->subDays(10)]);
        $recente = $this->falhou();
        $doOutro = $this->entrada(['canal_id' => $outroCanal->id]);

        Livewire::test(ListMensagensIntegracao::class)
            ->filterTable('canal_id', $outroCanal->id)
            ->assertCanSeeTableRecords([$doOutro])
            ->assertCanNotSeeTableRecords([$antiga, $recente])
            ->resetTableFilters()
            ->filterTable('direcao', DirecaoMensagemEnum::SAIDA->value)
            ->assertCanSeeTableRecords([$antiga, $recente])
            ->assertCanNotSeeTableRecords([$doOutro])
            ->resetTableFilters()
            ->filterTable('tipo', EventoIntegracaoEnum::PEDIDO_ACEITO->value)
            ->assertCanSeeTableRecords([$recente])
            ->assertCanNotSeeTableRecords([$antiga, $doOutro])
            ->resetTableFilters()
            ->filterTable('periodo', ['de' => now()->subDays(2)->toDateString(), 'ate' => now()->toDateString()])
            ->assertCanSeeTableRecords([$recente, $doOutro])
            ->assertCanNotSeeTableRecords([$antiga]);
    }

    public function test_pagina_da_mensagem_mostra_payload_resposta_e_erro(): void
    {
        $mensagem = $this->falhou(['resposta' => ['erro' => 'indisponível'], 'ultimo_erro' => 'O app respondeu HTTP 500.']);

        $this->get(ViewIntegracaoMensagem::getUrl(['record' => $mensagem]))
            ->assertOk()
            ->assertSee('<pre', false)
            ->assertSee($mensagem->payload['id_evento'])
            ->assertSee('indisponível')
            ->assertSee('O app respondeu HTTP 500.');
    }

    public function test_gerente_sem_permission_recebe_403_na_listagem(): void
    {
        $this->seed(PermissionSeeder::class);
        $this->actingAs(User::factory()->gerente()->create(['name_first' => 'Gerente']));

        $this->get(ListMensagensIntegracao::getUrl())->assertForbidden();
    }

    public function test_quem_so_ve_o_canal_ve_a_lista_mas_nao_reenvia(): void
    {
        $this->seed(PermissionSeeder::class);
        $usuario = User::factory()->gerente()->create(['name_first' => 'Gerente']);
        $usuario->givePermissionTo(Permission::firstOrCreate(['name' => 'view_any:canal_integracao', 'guard_name' => 'web']));
        $this->actingAs($usuario);
        $falhou = $this->falhou();

        $this->get(ListMensagensIntegracao::getUrl())->assertOk();

        Livewire::test(ListMensagensIntegracao::class)
            ->assertCanSeeTableRecords([$falhou])
            ->assertActionHidden(TestAction::make('reenviar')->table($falhou))
            ->assertActionHidden(TestAction::make('reenviarFalhas')->table()->bulk());
    }

    public function test_badge_conta_so_as_saidas_que_falharam(): void
    {
        $this->assertNull(IntegracaoMensagemResource::getNavigationBadge());

        $this->falhou();
        $this->falhou();
        $this->enviado();
        $this->entrada(['status' => StatusMensagemEnum::REJEITADO, 'http_status' => 422]);
        IntegracaoMensagem::factory()->pendente()->create(['canal_id' => $this->canal->id]);

        $this->assertSame('2', IntegracaoMensagemResource::getNavigationBadge());
    }

    public function test_badge_e_reenviar_falhas_deixam_de_fora_o_evento_de_teste_que_falhou(): void
    {
        Http::fake([self::URL => Http::response('', 200)]);
        $testeQueFalhou = IntegracaoMensagem::factory()->saida(EventoIntegracaoEnum::TESTE_PING)->falhou()->create(['canal_id' => $this->canal->id]);

        $this->assertNull(IntegracaoMensagemResource::getNavigationBadge());

        $falhou = $this->falhou();
        $this->assertSame('1', IntegracaoMensagemResource::getNavigationBadge());

        Livewire::test(ListMensagensIntegracao::class)
            ->selectTableRecords([$testeQueFalhou->id, $falhou->id])
            ->callAction(TestAction::make('reenviarFalhas')->table()->bulk())
            ->assertNotified('Avisos reenviados');

        $this->assertSame(StatusMensagemEnum::ENVIADO, $falhou->refresh()->status);
        $this->assertSame(StatusMensagemEnum::FALHOU, $testeQueFalhou->refresh()->status);
        Http::assertSentCount(1);
    }

    public function test_titulo_e_breadcrumb_da_lista_comecam_com_maiuscula(): void
    {
        $lista = Livewire::test(ListMensagensIntegracao::class)->instance();

        $this->assertSame('Mensagens de integração', $lista->getTitle());
        $this->assertContains('Mensagens de integração', $lista->getBreadcrumbs());
    }

    public function test_reenviar_uma_falhou_envia_de_novo_com_o_mesmo_id_evento(): void
    {
        Http::fake([self::URL => Http::response(['ok' => true], 200)]);
        $mensagem = $this->falhou();
        $idEvento = $mensagem->payload['id_evento'];

        Livewire::test(ListMensagensIntegracao::class)
            ->callAction(TestAction::make('reenviar')->table($mensagem))
            ->assertHasNoActionErrors()
            ->assertNotified('Aviso reenviado');

        $mensagem->refresh();
        $this->assertSame(StatusMensagemEnum::ENVIADO, $mensagem->status);
        $this->assertSame(1, $mensagem->tentativas);
        $this->assertSame(200, $mensagem->http_status);
        $this->assertNull($mensagem->ultimo_erro);
        $this->assertSame($idEvento, $mensagem->payload['id_evento']);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->header('X-Id-Evento')[0] === $idEvento
            && json_decode($request->body(), true)['id_evento'] === $idEvento);
    }

    public function test_reenviar_que_falha_de_novo_fica_nas_retentativas(): void
    {
        Http::fake([self::URL => Http::response('', 500)]);
        $mensagem = $this->falhou();

        Livewire::test(ListMensagensIntegracao::class)
            ->callAction(TestAction::make('reenviar')->table($mensagem))
            ->assertNotified('Falhou de novo: nova tentativa agendada');

        $mensagem->refresh();
        $this->assertSame(StatusMensagemEnum::PENDENTE, $mensagem->status);
        $this->assertSame(1, $mensagem->tentativas);
        $this->assertNotNull($mensagem->proxima_tentativa_em);
    }

    public function test_reenviar_so_aparece_para_saida_falhou_ou_enviado(): void
    {
        $entrada = $this->entrada();
        $rejeitada = $this->entrada(['status' => StatusMensagemEnum::REJEITADO, 'http_status' => 422]);
        $pendente = IntegracaoMensagem::factory()->pendente()->create(['canal_id' => $this->canal->id]);
        $falhou = $this->falhou();
        $enviado = $this->enviado();

        Livewire::test(ListMensagensIntegracao::class)
            ->assertActionHidden(TestAction::make('reenviar')->table($entrada))
            ->assertActionHidden(TestAction::make('reenviar')->table($rejeitada))
            ->assertActionHidden(TestAction::make('reenviar')->table($pendente))
            ->assertActionVisible(TestAction::make('reenviar')->table($falhou))
            ->assertActionVisible(TestAction::make('reenviar')->table($enviado));
    }

    public function test_reenviar_falhas_em_lote_so_mexe_nas_saidas_que_falharam(): void
    {
        Http::fake([self::URL => Http::response('', 200)]);
        $primeira = $this->falhou();
        $segunda = $this->falhou();
        $this->freezeTime();
        $enviado = $this->enviado(['enviado_em' => now()->subHour()]);
        $entrada = $this->entrada();

        Livewire::test(ListMensagensIntegracao::class)
            ->selectTableRecords([$primeira->id, $segunda->id, $enviado->id, $entrada->id])
            ->callAction(TestAction::make('reenviarFalhas')->table()->bulk())
            ->assertHasNoActionErrors()
            ->assertNotified('Avisos reenviados');

        $this->assertSame(StatusMensagemEnum::ENVIADO, $primeira->refresh()->status);
        $this->assertSame(StatusMensagemEnum::ENVIADO, $segunda->refresh()->status);
        $this->assertSame(now()->subHour()->format('Y-m-d H:i'), $enviado->refresh()->enviado_em->format('Y-m-d H:i'));
        $this->assertSame(StatusMensagemEnum::RECEBIDO, $entrada->refresh()->status);
        Http::assertSentCount(2);
    }

    public function test_evento_de_teste_mostra_o_http_e_grava_a_mensagem_enviada(): void
    {
        Http::fake([self::URL => Http::response(['pong' => true], 200)]);

        Livewire::test(EditCanalIntegracao::class, ['record' => $this->canal->getRouteKey()])
            ->callAction('enviarEventoTeste')
            ->assertHasNoActionErrors();

        $this->assertStringContainsString('Resposta HTTP 200 em', $this->corpoNotificado());

        $mensagem = IntegracaoMensagem::sole();
        $this->assertSame(DirecaoMensagemEnum::SAIDA, $mensagem->direcao);
        $this->assertSame(EventoIntegracaoEnum::TESTE_PING->value, $mensagem->tipo);
        $this->assertSame(StatusMensagemEnum::ENVIADO, $mensagem->status);
        $this->assertSame(['canal' => 'appx'], $mensagem->payload['dados']);
        $this->assertTrue(str()->isUuid($mensagem->payload['id_evento']));
        $this->assertSame(['pong' => true], $mensagem->resposta);
        Http::assertSent(fn (Request $request): bool => $request->header('X-Evento')[0] === 'teste.ping'
            && $request->hasHeader('X-Assinatura'));
    }

    public function test_evento_de_teste_que_falha_mostra_o_erro_sem_retentativa(): void
    {
        Http::fake([self::URL => Http::response('', 503)]);

        $pagina = Livewire::test(EditCanalIntegracao::class, ['record' => $this->canal->getRouteKey()])
            ->callAction('enviarEventoTeste')
            ->assertHasNoActionErrors();

        // Lido antes do assertNotified, que consome as notificações da sessão.
        $corpo = $this->corpoNotificado();
        $pagina->assertNotified('O envio falhou');
        $this->assertStringContainsString('Resposta HTTP 503 em', $corpo);
        $this->assertStringContainsString('O app respondeu HTTP 503.', $corpo);
        $mensagem = IntegracaoMensagem::sole();
        $this->assertSame(StatusMensagemEnum::FALHOU, $mensagem->status);
        $this->assertNull($mensagem->proxima_tentativa_em);
    }

    public function test_evento_de_teste_funciona_com_o_canal_inativo(): void
    {
        Http::fake([self::URL => Http::response('', 204)]);
        $this->canal->update(['ativo' => false]);

        Livewire::test(EditCanalIntegracao::class, ['record' => $this->canal->getRouteKey()])
            ->callAction('enviarEventoTeste')
            ->assertNotified('Evento de teste entregue');

        $this->assertSame(StatusMensagemEnum::ENVIADO, IntegracaoMensagem::sole()->status);
        Http::assertSentCount(1);
    }

    public function test_evento_de_teste_nao_aparece_sem_url(): void
    {
        $semUrl = CanalIntegracao::factory()->create();

        Livewire::test(EditCanalIntegracao::class, ['record' => $semUrl->getRouteKey()])
            ->assertActionHidden('enviarEventoTeste');

        Livewire::test(EditCanalIntegracao::class, ['record' => $this->canal->getRouteKey()])
            ->assertActionVisible('enviarEventoTeste');
    }

    public function test_url_http_e_recusada_fora_do_modo_teste_e_aceita_em_modo_teste(): void
    {
        $canal = CanalIntegracao::factory()->create(['modo_teste' => false]);

        Livewire::test(EditCanalIntegracao::class, ['record' => $canal->getRouteKey()])
            ->fillForm(['webhook_url' => 'http://homologacao.exemplo.com/webhook'])
            ->call('save')
            ->assertHasFormErrors(['webhook_url']);

        $this->assertNull($canal->refresh()->webhook_url);

        Livewire::test(EditCanalIntegracao::class, ['record' => $canal->getRouteKey()])
            ->fillForm(['webhook_url' => 'http://homologacao.exemplo.com/webhook', 'webhook_segredo' => 'segredo', 'modo_teste' => true])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('http://homologacao.exemplo.com/webhook', $canal->refresh()->webhook_url);

        Livewire::test(EditCanalIntegracao::class, ['record' => $canal->getRouteKey()])
            ->fillForm(['webhook_url' => 'https://parceiro.exemplo.com/webhook', 'modo_teste' => false])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('https://parceiro.exemplo.com/webhook', $canal->refresh()->webhook_url);
    }

    public function test_url_com_outro_esquema_e_recusada_mesmo_em_modo_teste(): void
    {
        $canal = CanalIntegracao::factory()->emTeste()->create();

        Livewire::test(EditCanalIntegracao::class, ['record' => $canal->getRouteKey()])
            ->fillForm(['webhook_url' => 'ftp://homologacao.exemplo.com/webhook', 'webhook_segredo' => 'segredo'])
            ->call('save')
            ->assertHasFormErrors(['webhook_url']);

        $this->assertNull($canal->refresh()->webhook_url);
    }

    public function test_segredo_e_obrigatorio_com_url_ate_o_canal_ter_um_salvo(): void
    {
        $canal = CanalIntegracao::factory()->create();

        Livewire::test(EditCanalIntegracao::class, ['record' => $canal->getRouteKey()])
            ->fillForm(['webhook_url' => 'https://parceiro.exemplo.com/webhook'])
            ->call('save')
            ->assertHasFormErrors(['webhook_segredo' => 'required']);

        $this->assertNull($canal->refresh()->webhook_url);

        Livewire::test(EditCanalIntegracao::class, ['record' => $canal->getRouteKey()])
            ->fillForm(['webhook_url' => 'https://parceiro.exemplo.com/webhook', 'webhook_segredo' => 'segredo-novo'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('segredo-novo', $canal->refresh()->webhook_segredo);

        Livewire::test(EditCanalIntegracao::class, ['record' => $canal->getRouteKey()])
            ->assertFormSet(['webhook_segredo' => null])
            ->fillForm(['webhook_url' => 'https://parceiro.exemplo.com/outro'])
            ->call('save')
            ->assertHasNoFormErrors();

        $canal->refresh();
        $this->assertSame('https://parceiro.exemplo.com/outro', $canal->webhook_url);
        $this->assertSame('segredo-novo', $canal->webhook_segredo);
    }
}

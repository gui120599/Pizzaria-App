<?php

namespace Tests\Feature\Integracao;

use App\Enums\DirecaoMensagemEnum;
use App\Enums\EventoIntegracaoEnum;
use App\Filament\Pages\PainelPedidos;
use App\Filament\Resources\CanaisIntegracao\Pages\EditCanalIntegracao;
use App\Filament\Resources\CanaisIntegracao\Support\PausarAppsAction;
use App\Models\CanalIntegracao;
use App\Models\HorarioFuncionamento;
use App\Models\IntegracaoMensagem;
use App\Models\Pedido;
use App\Models\User;
use App\Services\Integracao\PausaDosApps;
use App\Services\Integracao\Saida\VigiaDoCanal;
use App\Services\Integracao\SituacaoLojaService;
use App\Services\Integracao\TokenCanalService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\Support\CenarioPedidoExterno;
use Tests\TestCase;

/**
 * D39: "Pausar apps" e "Retomar apps" no Painel de Pedidos e na página do
 * canal fecham e reabrem a loja nos apps de delivery (GET /loja, 409 no
 * POST /pedidos) e avisam loja.fechada/loja.aberta na hora.
 */
class PausaDosAppsTest extends TestCase
{
    use CenarioPedidoExterno, RefreshDatabase;

    /** Sexta-feira (dia_semana 5), dentro do horário das 18:00 às 23:30. */
    private const SEXTA_ABERTA = '2026-12-11 20:00:00';

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
        $this->seed(PermissionSeeder::class);
        $this->travelTo(self::SEXTA_ABERTA);
        HorarioFuncionamento::create([
            'horario_dia_semana' => 5,
            'horario_abertura' => '18:00:00',
            'horario_fechamento' => '23:30:00',
            'horario_ativo' => true,
        ]);

        $this->canal = CanalIntegracao::factory()->create([
            'nome' => 'AppX',
            'webhook_url' => 'https://app.exemplo.com/webhook',
            'webhook_segredo' => 'segredo',
        ]);
        $this->token = app(TokenCanalService::class)->gerar($this->canal);
        $this->publicar($this->produto($this->categoria('Pizza Grande'), 'Calabresa'), 50.00);
        $this->verificarComoOCron($this->canal);

        $this->actingAs($this->operador(['view_any:pedido', 'accept:pedido']));
    }

    private function canalComWebhook(string $nome): CanalIntegracao
    {
        $canal = CanalIntegracao::factory()->create([
            'nome' => $nome,
            'webhook_url' => 'https://outro.exemplo.com/webhook',
            'webhook_segredo' => 'segredo',
        ]);
        $this->verificarComoOCron($canal);

        return $canal;
    }

    /** Primeira verificação do cron: grava catálogo e loja aberta sem avisar (D38). */
    private function verificarComoOCron(CanalIntegracao $canal): void
    {
        app(VigiaDoCanal::class)->verificar($canal);
    }

    /** @param  list<string>  $permissions */
    private function operador(array $permissions): User
    {
        $user = User::factory()->create(['name_first' => 'Operador']);

        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }

        return $user;
    }

    private function loja(): TestResponse
    {
        return $this->withToken($this->token)->getJson('/api/parceiros/v1/loja');
    }

    /** @return list<string> */
    private function eventosGravados(): array
    {
        return IntegracaoMensagem::query()->where('direcao', DirecaoMensagemEnum::SAIDA)->orderBy('id')->pluck('tipo')->all();
    }

    private function pausarNoPainel(string $canal = 'todos', string $duracao = '30'): void
    {
        Livewire::test(PainelPedidos::class)
            ->callAction('pausarApps', ['canal' => $canal, 'duracao' => $duracao])
            ->assertHasNoFormErrors();
    }

    public function test_pausar_30_minutos_fecha_a_loja_no_app_recusa_pedido_e_avisa_loja_fechada(): void
    {
        Livewire::test(PainelPedidos::class)
            ->callAction('pausarApps', ['canal' => 'todos', 'duracao' => '30'])
            ->assertHasNoFormErrors()
            ->assertNotified('Apps pausados até 20:30');

        $fimDaPausa = Carbon::parse('2026-12-11 20:30:00')->toIso8601String();
        $this->loja()
            ->assertOk()
            ->assertJsonPath('aberta', false)
            ->assertJsonPath('fechada_ate', $fimDaPausa)
            ->assertJsonPath('proxima_abertura', 'hoje às 20:30')
            ->assertJsonPath('proxima_abertura_em', $fimDaPausa);

        $this->withToken($this->token)
            ->postJson('/api/parceiros/v1/pedidos', $this->pedido([$this->item($this->canal->produtos()->first()->produto, 50.00)], subtotal: 50.00))
            ->assertConflict()
            ->assertExactJson([
                'erro' => 'loja_fechada',
                'mensagem' => 'A loja está fechada e não recebe pedidos agora. Próxima abertura: hoje às 20:30.',
            ]);
        $this->assertSame(0, Pedido::count());

        $aviso = IntegracaoMensagem::query()->where('direcao', DirecaoMensagemEnum::SAIDA)->sole();
        $this->assertSame(EventoIntegracaoEnum::LOJA_FECHADA->value, $aviso->tipo);
        $this->assertFalse($aviso->payload['dados']['aberta']);
        $this->assertSame($fimDaPausa, $aviso->payload['dados']['fechada_ate']);
    }

    public function test_pausar_canal_que_o_cron_nunca_verificou_avisa_loja_fechada_e_retomar_avisa_loja_aberta(): void
    {
        $novo = CanalIntegracao::factory()->create([
            'nome' => 'AppNovo',
            'webhook_url' => 'https://novo.exemplo.com/webhook',
            'webhook_segredo' => 'segredo',
        ]);
        $this->assertNull($novo->loja_aberta_avisada);

        app(PausaDosApps::class)->pausar(new Collection([$novo]), now()->addMinutes(30));

        $this->assertSame([EventoIntegracaoEnum::LOJA_FECHADA->value], $this->eventosGravados());
        $this->assertFalse($novo->fresh()->loja_aberta_avisada);

        app(PausaDosApps::class)->retomar(new Collection([$novo->fresh()]));

        $this->assertSame([EventoIntegracaoEnum::LOJA_FECHADA->value, EventoIntegracaoEnum::LOJA_ABERTA->value], $this->eventosGravados());
        $this->assertSame([$novo->id], IntegracaoMensagem::query()->distinct()->pluck('canal_id')->all());
    }

    public function test_pausar_um_app_so_fecha_aquele_canal(): void
    {
        $outro = $this->canalComWebhook('AppY');

        $this->pausarNoPainel((string) $outro->id, '60');

        $this->assertTrue($outro->fresh()->fechado_ate->equalTo(Carbon::parse('2026-12-11 21:00:00')));
        $this->assertNull($this->canal->fresh()->fechado_ate);
        $this->loja()->assertJsonPath('aberta', true);
    }

    public function test_retomar_no_painel_reabre_a_loja_e_avisa_loja_aberta(): void
    {
        $this->pausarNoPainel();

        Livewire::test(PainelPedidos::class)
            ->callAction('retomarApps')
            ->assertNotified('AppX retomado');

        $this->assertNull($this->canal->fresh()->fechado_ate);
        $this->loja()->assertJsonPath('aberta', true)->assertJsonPath('fechada_ate', null);
        $this->assertSame([EventoIntegracaoEnum::LOJA_FECHADA->value, EventoIntegracaoEnum::LOJA_ABERTA->value], $this->eventosGravados());
    }

    public function test_pausa_vencida_reabre_sozinha_e_o_comando_avisa_loja_aberta(): void
    {
        $this->pausarNoPainel();

        $this->travelTo('2026-12-11 20:31:00');

        $this->loja()->assertJsonPath('aberta', true)->assertJsonPath('fechada_ate', null);
        $this->artisan('integracao:avisar-mudancas')->assertSuccessful();
        $this->assertSame([EventoIntegracaoEnum::LOJA_FECHADA->value, EventoIntegracaoEnum::LOJA_ABERTA->value], $this->eventosGravados());
    }

    public function test_pausa_que_termina_fora_do_horario_aponta_a_abertura_seguinte(): void
    {
        HorarioFuncionamento::create(['horario_dia_semana' => 6, 'horario_abertura' => '18:00:00', 'horario_fechamento' => '23:30:00', 'horario_ativo' => true]);
        $this->travelTo('2026-12-11 23:00:00');

        $this->pausarNoPainel(duracao: PausarAppsAction::FIM_DO_EXPEDIENTE);

        $situacao = app(SituacaoLojaService::class)->para($this->canal->fresh());
        $this->assertFalse($situacao['aberta']);
        $this->assertSame('amanhã às 18:00', $situacao['proxima_abertura']);
        $this->assertSame(Carbon::parse('2026-12-12 18:00:00')->toIso8601String(), $situacao['proxima_abertura_em']);
        $this->assertSame(Carbon::parse('2026-12-11 23:30:00')->toIso8601String(), $situacao['fechada_ate']);
    }

    public function test_fim_do_expediente_e_o_fechamento_do_horario_aberto_agora(): void
    {
        $this->assertSame('Até o fim do expediente', PausarAppsAction::DURACOES[PausarAppsAction::FIM_DO_EXPEDIENTE]);

        Livewire::test(PainelPedidos::class)
            ->callAction('pausarApps', ['canal' => 'todos', 'duracao' => PausarAppsAction::FIM_DO_EXPEDIENTE])
            ->assertNotified('Apps pausados até 23:30');

        $this->assertTrue($this->canal->fresh()->fechado_ate->equalTo(Carbon::parse('2026-12-11 23:30:00')));
    }

    public function test_fim_do_expediente_que_fecha_depois_da_meia_noite_cai_no_dia_seguinte(): void
    {
        HorarioFuncionamento::create(['horario_dia_semana' => 6, 'horario_abertura' => '18:00:00', 'horario_fechamento' => '01:00:00', 'horario_ativo' => true]);
        $this->travelTo('2026-12-12 23:00:00');

        Livewire::test(PainelPedidos::class)
            ->callAction('pausarApps', ['canal' => 'todos', 'duracao' => PausarAppsAction::FIM_DO_EXPEDIENTE])
            ->assertNotified('Apps pausados até 13/12 01:00');

        $this->assertTrue($this->canal->fresh()->fechado_ate->equalTo(Carbon::parse('2026-12-13 01:00:00')));
        $this->assertTrue(PausarAppsAction::fimDaPausa(PausarAppsAction::FIM_DO_EXPEDIENTE)->equalTo(Carbon::parse('2026-12-13 01:00:00')));

        $this->travelTo('2026-12-13 00:30:00');
        $this->assertTrue(PausarAppsAction::fimDaPausa(PausarAppsAction::FIM_DO_EXPEDIENTE)->equalTo(Carbon::parse('2026-12-13 01:00:00')));
    }

    public function test_fim_do_expediente_sem_horario_aberto_agora_vai_ate_o_fim_do_dia(): void
    {
        $this->travelTo('2026-12-11 17:00:00');

        Livewire::test(PainelPedidos::class)
            ->callAction('pausarApps', ['canal' => 'todos', 'duracao' => PausarAppsAction::FIM_DO_EXPEDIENTE])
            ->assertNotified('Apps pausados até o fim do dia');

        $this->assertTrue($this->canal->fresh()->fechado_ate->equalTo(Carbon::parse('2026-12-11 23:59:59')));
    }

    public function test_sem_permissao_de_aceitar_pedido_nao_pausa_nem_retoma_no_painel(): void
    {
        $this->canal->update(['fechado_ate' => now()->addHour()]);
        $this->actingAs($this->operador(['view_any:pedido']));

        Livewire::test(PainelPedidos::class)
            ->assertActionHidden('pausarApps')
            ->assertActionHidden('retomarApps');
    }

    public function test_pausar_aparece_so_com_app_ativo_e_retomar_so_com_app_pausado(): void
    {
        Livewire::test(PainelPedidos::class)
            ->assertActionVisible('pausarApps')
            ->assertActionHidden('retomarApps');

        $this->canal->update(['fechado_ate' => now()->addHour()]);
        Livewire::test(PainelPedidos::class)->assertActionVisible('retomarApps');

        $this->canal->update(['ativo' => false]);
        Livewire::test(PainelPedidos::class)
            ->assertActionHidden('pausarApps')
            ->assertActionHidden('retomarApps');
    }

    public function test_painel_mostra_o_aviso_enquanto_houver_app_pausado(): void
    {
        Livewire::test(PainelPedidos::class)->assertDontSee('Apps pausados');

        $this->pausarNoPainel();
        Livewire::test(PainelPedidos::class)->assertSee('Apps pausados até 20:30');

        $this->canalComWebhook('AppY');
        Livewire::test(PainelPedidos::class)->assertSee('Apps pausados: AppX até 20:30');
    }

    public function test_pagina_do_canal_pausa_e_retoma_so_aquele_canal(): void
    {
        $outro = $this->canalComWebhook('AppY');
        $this->actingAs(User::factory()->admin()->create(['name_first' => 'Admin']));

        Livewire::test(EditCanalIntegracao::class, ['record' => $this->canal->id])
            ->callAction('pausarApps', ['duracao' => PausarAppsAction::FIM_DO_EXPEDIENTE])
            ->assertNotified('AppX pausado até 23:30');

        $this->assertTrue($this->canal->fresh()->fechado_ate->equalTo(Carbon::parse('2026-12-11 23:30:00')));
        $this->assertNull($outro->fresh()->fechado_ate);
        $this->assertSame([EventoIntegracaoEnum::LOJA_FECHADA->value], $this->eventosGravados());

        Livewire::test(EditCanalIntegracao::class, ['record' => $this->canal->id])
            ->assertActionVisible('retomarApps')
            ->callAction('retomarApps');

        $this->assertNull($this->canal->fresh()->fechado_ate);
        $this->loja()->assertJsonPath('aberta', true);
    }

    public function test_gerente_pausa_pelo_painel_mas_nao_abre_a_pagina_do_canal(): void
    {
        $gerente = User::factory()->gerente()->create(['name_first' => 'Gerente']);
        $gerente->givePermissionTo(Permission::firstOrCreate(['name' => 'view_any:pedido', 'guard_name' => 'web']));
        $this->actingAs($gerente);

        $this->pausarNoPainel();

        $this->assertNotNull($this->canal->fresh()->fechado_ate);
        $this->get(EditCanalIntegracao::getUrl(['record' => $this->canal]))->assertForbidden();
    }
}

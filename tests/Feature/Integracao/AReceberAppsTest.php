<?php

namespace Tests\Feature\Integracao;

use App\Filament\Pages\AReceberApps;
use App\Filament\Resources\RepassesApps\IntegracaoRepasseResource;
use App\Models\CanalIntegracao;
use App\Models\IntegracaoRepasse;
use App\Models\User;
use App\Notifications\Integracao\RepassesAtrasadosNotification;
use App\Services\Integracao\Repasses\QuadroAReceberApps;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Support\CenarioRepasseApp;
use Tests\TestCase;

/**
 * Fase 5A, D61: quadro "A receber dos apps" e o aviso diário de repasse
 * atrasado.
 *
 * Cenário: hoje é 14/12/2026; AppX com prazo de 2 dias e 12% de comissão;
 * A-1 (R$ 100) e A-2 (R$ 50) em 08/12 (previstos para 10/12, 4 dias de
 * atraso) e C-3 (R$ 30) em 13/12 (previsto para 15/12). Só a sessão dos dois
 * primeiros foi contabilizada (R$ 150 na conta "A receber").
 */
class AReceberAppsTest extends TestCase
{
    use CenarioRepasseApp, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-14 07:00:00');
        $this->montarCenarioRepasse();
        $this->canal->update(['repasse_prazo_dias' => 2]);
        $this->pedidoRetirado(100.00, 'A-1');
        $this->pedidoRetirado(50.00, 'A-2');
        $this->pedidoRetirado(30.00, 'C-3', criadoEm: '2026-12-13 20:00:00', sessao: $this->novaSessao());
        $this->contabilizar(150.00);
    }

    /**
     * Outro canal com um pedido antigo (de 01/12), criado pelo mesmo
     * cenário.
     *
     * @param  array<string, mixed>  $atributos
     */
    private function outroCanal(array $atributos): CanalIntegracao
    {
        $principal = $this->canal;
        $this->canal = CanalIntegracao::factory()->create($atributos);
        $this->pedidoRetirado(80.00, criadoEm: '2026-12-01 20:00:00');
        $outro = $this->canal;
        $this->canal = $principal;

        return $outro;
    }

    public function test_quadro_mostra_pendentes_atraso_ultimo_repasse_e_a_diferenca_do_saldo(): void
    {
        IntegracaoRepasse::factory()->doCanal($this->canal)->confirmado()->create(['data_credito' => '2026-12-07']);
        IntegracaoRepasse::factory()->doCanal($this->canal)->create(['data_credito' => '2026-12-12']);
        $deTeste = $this->outroCanal(['nome' => 'AppTeste', 'modo_teste' => true, 'repasse_prazo_dias' => 1]);

        $this->get(AReceberApps::getUrl())->assertOk()->assertSee('A receber dos apps');

        Livewire::test(AReceberApps::class)
            ->assertCanSeeTableRecords([$this->canal])
            ->assertCanNotSeeTableRecords([$deTeste])
            ->assertTableColumnStateSet('pedidos_pendentes', 3, $this->canal)
            ->assertTableColumnStateSet('bruto_pendente', 180.0, $this->canal)
            ->assertTableColumnStateSet('liquido_previsto', 158.4, $this->canal)
            ->assertTableColumnStateSet('bruto_atrasado', 150.0, $this->canal)
            ->assertTableColumnStateSet('ultimo_repasse', '07/12/2026', $this->canal)
            ->assertTableColumnStateSet('saldo_a_receber', 150.0, $this->canal)
            ->assertTableColumnStateSet('diferenca', -30.0, $this->canal)
            ->assertSee('2 pedidos, até 4 dias de atraso')
            ->assertActionHasUrl(TestAction::make('novoRepasse')->table($this->canal), IntegracaoRepasseResource::getUrl('create', ['canal' => $this->canal->id]));
    }

    public function test_quadro_faz_as_mesmas_consultas_com_um_ou_varios_canais(): void
    {
        $quadro = app(QuadroAReceberApps::class);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $quadro->linhas();
        $comUm = count(DB::getQueryLog());

        $this->outroCanal(['nome' => 'AppY', 'repasse_prazo_dias' => 1]);
        $this->outroCanal(['nome' => 'AppZ']);

        DB::flushQueryLog();
        $linhas = $quadro->linhas();
        $comTres = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertCount(3, $linhas);
        $this->assertSame($comUm, $comTres);
        $this->assertSame(80.0, $linhas->firstWhere('canal', 'AppY')->bruto);
        $this->assertFalse($linhas->firstWhere('canal', 'AppZ')->temPrazo);
        $this->assertSame(0, $linhas->firstWhere('canal', 'AppZ')->pedidosAtrasados);
    }

    public function test_aviso_de_atraso_notifica_uma_vez_por_canal_por_dia_e_ignora_teste_e_sem_prazo(): void
    {
        Notification::fake();
        $gerente = User::factory()->gerente()->create(['name_first' => 'Gerente']);
        $this->outroCanal(['nome' => 'AppTeste', 'modo_teste' => true, 'repasse_prazo_dias' => 1]);
        $this->outroCanal(['nome' => 'AppSemPrazo']);

        $this->artisan('integracao:avisar-repasses-atrasados')->assertSuccessful();
        $this->artisan('integracao:avisar-repasses-atrasados')->assertSuccessful();

        foreach ([$this->usuario, $gerente] as $gestor) {
            Notification::assertSentToTimes($gestor, RepassesAtrasadosNotification::class, 1);
            Notification::assertSentTo($gestor, RepassesAtrasadosNotification::class, fn (RepassesAtrasadosNotification $aviso): bool => $aviso->canal === 'AppX'
                && $aviso->pedidos === 2
                && $aviso->bruto === 150.0
                && $aviso->diasAtrasoMaximo === 4);
        }

        $mensagem = (new RepassesAtrasadosNotification('AppX', 2, 150.0, 4, 3))->toDatabase($this->usuario);
        $this->assertStringContainsString('2 pedidos (R$ 150,00) passaram mais de 3 dias da data prevista', $mensagem['body']);
        $this->assertSame(AReceberApps::getUrl(panel: 'admin'), $mensagem['actions'][0]['url']);
        $this->assertStringContainsString('1 pedido (R$ 30,00) passou mais de 3 dias', (new RepassesAtrasadosNotification('AppX', 1, 30.0, 4, 3))->toDatabase($this->usuario)['body']);

        $this->travelTo('2026-12-15 07:00:00');
        $this->artisan('integracao:avisar-repasses-atrasados')->assertSuccessful();

        Notification::assertSentToTimes($this->usuario, RepassesAtrasadosNotification::class, 2);
    }

    public function test_sem_gestores_nao_avisa_nem_marca_o_dia_como_avisado(): void
    {
        Notification::fake();
        $this->usuario->syncRoles([]);

        $this->artisan('integracao:avisar-repasses-atrasados')
            ->expectsOutput('Há canal com repasse atrasado, mas nenhum gestor para avisar.')
            ->assertSuccessful();

        Notification::assertNothingSent();

        $gerente = User::factory()->gerente()->create(['name_first' => 'Gerente']);
        $this->artisan('integracao:avisar-repasses-atrasados')->assertSuccessful();

        Notification::assertSentToTimes($gerente, RepassesAtrasadosNotification::class, 1);
    }

    public function test_sem_atraso_alem_da_tolerancia_nao_avisa(): void
    {
        Notification::fake();
        $this->travelTo('2026-12-13 07:00:00');

        $this->artisan('integracao:avisar-repasses-atrasados')
            ->expectsOutput('Nenhum canal com repasse atrasado.')
            ->assertSuccessful();

        Notification::assertNothingSent();
    }

    public function test_quadro_exige_ver_os_repasses(): void
    {
        $this->actingAs(User::factory()->atendente()->create(['name_first' => 'Atendente']));

        $this->get(AReceberApps::getUrl())->assertForbidden();
    }
}

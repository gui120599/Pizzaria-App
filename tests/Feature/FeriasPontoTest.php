<?php

namespace Tests\Feature;

use App\Enums\Ponto\MotivoAjuste;
use App\Enums\Ponto\PeriodicidadeRepasse;
use App\Enums\Ponto\SituacaoDia;
use App\Enums\Ponto\TipoAjuste;
use App\Filament\Pages\EspelhoPonto;
use App\Models\Colaborador;
use App\Models\Escala;
use App\Models\PontoAjuste;
use App\Models\PontoDia;
use App\Models\PontoMarcacao;
use App\Models\PontoPeriodo;
use App\Models\User;
use App\Notifications\Ponto\PontoCorrigidoEmLoteNotification;
use App\Notifications\Ponto\PontoCorrigidoNotification;
use App\Services\Ponto\CorrecaoPontoService;
use App\Services\Ponto\LancamentoPelaEscalaService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class FeriasPontoTest extends TestCase
{
    use RefreshDatabase;

    private const JUSTIFICATIVA = 'Férias do período aquisitivo 2025/2026.';

    private Colaborador $colaborador;

    private User $gerente;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-08 12:00:00');
        // Noite pizzaria: qua–dom 17:30–00:30; seg e ter de folga.
        $this->colaborador = Colaborador::factory()->comUsuario()->comEscala(Escala::factory()->noitePizzaria()->create())
            ->create(['data_admissao' => '2026-01-01']);
        $this->gerente = User::factory()->gerente()->create(['name_first' => 'Gerente']);
    }

    public function test_dias_de_ferias_nao_viram_falta_nem_folga_e_o_colaborador_recebe_um_aviso(): void
    {
        Notification::fake();

        $resultado = $this->lancarFerias('2026-09-28', '2026-10-04');

        $this->assertCount(7, $resultado['lancados']);
        $this->assertSame(7, PontoAjuste::query()->where('tipo', TipoAjuste::Ferias)->count());
        foreach (['2026-09-28', '2026-10-01'] as $data) {
            $dia = $this->diaApurado($data);
            $this->assertSame(SituacaoDia::Ferias, $dia->situacao, "Dia {$data}");
            $this->assertSame(0, $dia->minutos_previstos);
            $this->assertSame(0, $dia->minutos_falta);
        }
        Notification::assertSentToTimes($this->colaborador->user, PontoCorrigidoEmLoteNotification::class, 1);
        Notification::assertNotSentTo($this->colaborador->user, PontoCorrigidoNotification::class);
    }

    public function test_ferias_pulam_dia_com_batida_e_lancar_pela_escala_pula_as_ferias(): void
    {
        PontoMarcacao::factory()->for($this->colaborador)->em('2026-10-01 17:35')->create();

        $ferias = $this->lancarFerias('2026-09-30', '2026-10-02');
        $escala = app(LancamentoPelaEscalaService::class)->lancar($this->colaborador, Carbon::parse('2026-09-30'), Carbon::parse('2026-10-04'), MotivoAjuste::Outro, 'Lançado pela escala.', $this->gerente);

        $this->assertSame(['2026-09-30', '2026-10-02'], $ferias['lancados']);
        $this->assertSame(['2026-10-01'], array_keys($ferias['pulados']));
        $this->assertSame(['2026-10-03', '2026-10-04'], $escala['lancados']);
        $this->assertSame(LancamentoPelaEscalaService::PULO_FERIAS, $escala['pulados']['2026-09-30']);
    }

    public function test_desfazer_correcoes_tira_as_ferias(): void
    {
        $this->lancarFerias('2026-09-30', '2026-10-01');

        app(CorrecaoPontoService::class)->desfazerCorrecoesDoGestor($this->colaborador, Carbon::parse('2026-09-30'), Carbon::parse('2026-10-01'), 'Férias lançadas no colaborador errado.', $this->gerente);

        $this->assertSame(SituacaoDia::Falta, $this->diaApurado('2026-09-30')->situacao);
    }

    public function test_gestor_lanca_ferias_pelo_espelho(): void
    {
        $this->colaborador->update(['periodicidade_repasse' => 'mensal']);
        PontoPeriodo::factory()->entre('2026-09-01', '2026-09-30', PeriodicidadeRepasse::Mensal)->create();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->gerente);

        Livewire::test(EspelhoPonto::class)
            ->callAction('lancarFerias', [
                'colaborador' => $this->colaborador->id,
                'de' => '2026-09-01',
                'ate' => '2026-09-30',
                'justificativa' => self::JUSTIFICATIVA,
            ])
            ->assertHasNoErrors()
            ->assertNotified("30 dia(s) de férias lançado(s) para {$this->colaborador->nome}");

        $this->assertSame(30, PontoDia::query()->where('situacao', SituacaoDia::Ferias)->count());
    }

    /** @return array{lancados: list<string>, pulados: array<string, string>} */
    private function lancarFerias(string $de, string $ate): array
    {
        return app(CorrecaoPontoService::class)->lancarFerias($this->colaborador, Carbon::parse($de), Carbon::parse($ate), self::JUSTIFICATIVA, $this->gerente);
    }

    private function diaApurado(string $data): PontoDia
    {
        return PontoDia::query()->where('colaborador_id', $this->colaborador->id)->whereDate('data_referencia', $data)->sole();
    }
}

<?php

namespace Tests\Feature;

use App\Enums\Ponto\MotivoAjuste;
use App\Enums\Ponto\PeriodicidadeRepasse;
use App\Enums\Ponto\StatusAjuste;
use App\Exceptions\PontoException;
use App\Filament\Resources\PontoPeriodos\Pages\EditPontoPeriodo;
use App\Models\Colaborador;
use App\Models\Escala;
use App\Models\PontoAjuste;
use App\Models\PontoPeriodo;
use App\Models\Repasse;
use App\Models\User;
use App\Services\Ponto\LancamentoPelaEscalaService;
use App\Services\Ponto\PeriodosPonto;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PeriodosPontoTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{PeriodicidadeRepasse, string, string, string}> */
    public static function limites(): array
    {
        return [
            'semana de segunda a domingo' => [PeriodicidadeRepasse::Semanal, '2026-10-08', '2026-10-05', '2026-10-11'],
            'primeira quinzena' => [PeriodicidadeRepasse::Quinzenal, '2026-10-15', '2026-10-01', '2026-10-15'],
            'segunda quinzena até o fim do mês' => [PeriodicidadeRepasse::Quinzenal, '2026-02-16', '2026-02-16', '2026-02-28'],
            'mês civil' => [PeriodicidadeRepasse::Mensal, '2026-10-31', '2026-10-01', '2026-10-31'],
        ];
    }

    #[DataProvider('limites')]
    public function test_limites_do_periodo_que_contem_o_dia(PeriodicidadeRepasse $periodicidade, string $dia, string $inicio, string $fim): void
    {
        [$de, $ate] = app(PeriodosPonto::class)->limites($periodicidade, Carbon::parse($dia));

        $this->assertSame([$inicio, $fim], [$de->toDateString(), $ate->toDateString()]);
    }

    public function test_abre_o_periodo_atual_e_o_proximo_das_periodicidades_em_uso_sem_duplicar(): void
    {
        $this->travelTo('2026-10-08 00:10:00');
        Colaborador::factory()->create(['periodicidade_repasse' => PeriodicidadeRepasse::Semanal]);
        Colaborador::factory()->desligado()->create(['periodicidade_repasse' => PeriodicidadeRepasse::Mensal]);

        app(PeriodosPonto::class)->abrirPeriodos(now());
        $segundaVez = app(PeriodosPonto::class)->abrirPeriodos(now());

        $periodos = PontoPeriodo::orderBy('data_inicio')->get();
        $this->assertSame(
            [['2026-10-05', '2026-10-11', '2026-10-16'], ['2026-10-12', '2026-10-18', '2026-10-23']],
            $periodos->map(fn (PontoPeriodo $p): array => [$p->data_inicio->toDateString(), $p->data_fim->toDateString(), $p->data_pagamento->toDateString()])->all(),
        );
        $this->assertTrue($periodos->every(fn (PontoPeriodo $p): bool => $p->periodicidade === PeriodicidadeRepasse::Semanal));
        $this->assertCount(0, $segundaVez);
    }

    public function test_nao_abre_periodo_que_sobrepoe_outro_da_mesma_periodicidade(): void
    {
        PontoPeriodo::factory()->entre('2026-10-03', '2026-10-09')->create();

        $periodo = app(PeriodosPonto::class)->abrir(PeriodicidadeRepasse::Semanal, Carbon::parse('2026-10-08'));

        $this->assertNull($periodo);
        $this->assertSame(1, PontoPeriodo::count());
    }

    public function test_excluir_periodo_desfaz_as_correcoes_do_gestor_e_reabrir_traz_o_mesmo_periodo(): void
    {
        $this->travelTo('2026-10-08 12:00:00');
        $gerente = User::factory()->gerente()->create(['name_first' => 'Gerente']);
        $colaborador = Colaborador::factory()->comEscala(Escala::factory()->noitePizzaria()->create())
            ->create(['data_admissao' => '2026-01-01', 'periodicidade_repasse' => PeriodicidadeRepasse::Mensal]);
        $periodo = PontoPeriodo::factory()->entre('2026-09-01', '2026-09-30', PeriodicidadeRepasse::Mensal)->create();
        app(LancamentoPelaEscalaService::class)->lancar($colaborador, Carbon::parse('2026-09-01'), Carbon::parse('2026-09-30'), MotivoAjuste::Outro, 'Lançado pela escala.', $gerente);
        $pedidoAprovado = PontoAjuste::factory()->inclusao('2026-09-02 18:10')->aprovado()
            ->create(['colaborador_id' => $colaborador->id, 'data_referencia' => '2026-09-02']);

        $desfeitos = app(PeriodosPonto::class)->excluir($periodo, $gerente, desfazerCorrecoes: true, justificativa: 'Lançado antes de cadastrar o intervalo.');

        $this->assertSoftDeleted($periodo);
        $this->assertCount(21, $desfeitos[$colaborador->nome]);
        $this->assertSame(0, PontoAjuste::query()->where('origem', 'gestor')->where('status', StatusAjuste::Aprovado)->count());
        $this->assertSame(StatusAjuste::Aprovado, $pedidoAprovado->fresh()->status);

        $reaberto = app(PeriodosPonto::class)->abrir(PeriodicidadeRepasse::Mensal, Carbon::parse('2026-09-15'));

        $this->assertSame($periodo->id, $reaberto->id);
        $this->assertFalse($reaberto->fresh()->trashed());
    }

    public function test_nao_exclui_periodo_com_repasse(): void
    {
        $periodo = PontoPeriodo::factory()->create();
        Repasse::factory()->create(['ponto_periodo_id' => $periodo->id]);

        try {
            app(PeriodosPonto::class)->excluir($periodo, User::factory()->admin()->create(['name_first' => 'Admin']));
            $this->fail('Excluiu período com repasse.');
        } catch (PontoException) {
        }

        $this->assertNotSoftDeleted($periodo);
    }

    public function test_gestor_exclui_periodo_pela_tela(): void
    {
        $periodo = PontoPeriodo::factory()->create();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->admin()->create(['name_first' => 'Admin']));

        Livewire::test(EditPontoPeriodo::class, ['record' => $periodo->id])
            ->callAction('excluir', ['desfazer_correcoes' => false])
            ->assertHasNoActionErrors()
            ->assertNotified('Período excluído')
            ->assertRedirect();

        $this->assertSoftDeleted($periodo);
    }
}

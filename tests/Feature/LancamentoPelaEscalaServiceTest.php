<?php

namespace Tests\Feature;

use App\Enums\Ponto\MotivoAjuste;
use App\Enums\Ponto\SituacaoDia;
use App\Enums\Ponto\TipoAjuste;
use App\Exceptions\PontoException;
use App\Models\Colaborador;
use App\Models\Escala;
use App\Models\Feriado;
use App\Models\PontoAjuste;
use App\Models\PontoDia;
use App\Models\PontoMarcacao;
use App\Models\User;
use App\Notifications\Ponto\PontoCorrigidoEmLoteNotification;
use App\Notifications\Ponto\PontoCorrigidoNotification;
use App\Services\Ponto\LancamentoPelaEscalaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class LancamentoPelaEscalaServiceTest extends TestCase
{
    use RefreshDatabase;

    private const JUSTIFICATIVA = 'Ponto retroativo lançado pelos horários da escala.';

    public function test_lanca_os_dias_de_trabalho_com_o_intervalo_no_meio_e_avisa_uma_vez(): void
    {
        $this->travelTo('2026-10-08 12:00:00');
        Notification::fake();
        // Noite pizzaria: qua–dom 17:30–00:30 com 60 min de intervalo; seg e ter de folga.
        $colaborador = Colaborador::factory()->comUsuario()->comEscala(Escala::factory()->noitePizzaria()->create())
            ->create(['data_admissao' => '2026-01-01']);

        $resultado = $this->lancar($colaborador, '2026-09-28', '2026-10-04');

        $this->assertSame(['2026-09-30', '2026-10-01', '2026-10-02', '2026-10-03', '2026-10-04'], $resultado['lancados']);
        $this->assertSame([], $resultado['recusados']);
        $this->assertSame(
            ['2026-10-01 17:30', '2026-10-01 20:30', '2026-10-01 21:30', '2026-10-02 00:30'],
            PontoAjuste::query()->whereDate('data_referencia', '2026-10-01')->orderBy('data_hora')->get()
                ->map(fn (PontoAjuste $ajuste): string => $ajuste->data_hora->format('Y-m-d H:i'))->all(),
        );
        $this->assertSame(20, PontoAjuste::query()->where('tipo', TipoAjuste::Inclusao)->count());
        $this->assertSame(SituacaoDia::Normal, $this->diaApurado($colaborador, '2026-10-01')->situacao);
        $this->assertSame(SituacaoDia::Folga, $this->diaApurado($colaborador, '2026-09-28')->situacao);
        Notification::assertSentToTimes($colaborador->user, PontoCorrigidoEmLoteNotification::class, 1);
        Notification::assertNotSentTo($colaborador->user, PontoCorrigidoNotification::class);
    }

    public function test_nao_mexe_em_dia_com_batida_feriado_antes_da_admissao_nem_de_hoje_em_diante(): void
    {
        $this->travelTo('2026-10-08 12:00:00');
        Notification::fake();
        $colaborador = Colaborador::factory()->comUsuario()->comEscala(Escala::factory()->noitePizzaria()->create())
            ->create(['data_admissao' => '2026-10-01']);
        PontoMarcacao::factory()->for($colaborador)->em('2026-10-03 17:40')->create();
        Feriado::factory()->create(['data' => '2026-10-04']);

        $resultado = $this->lancar($colaborador, '2026-09-30', '2026-10-10');

        $this->assertSame(['2026-10-01', '2026-10-02', '2026-10-07'], $resultado['lancados']);
        $this->assertSame([
            '2026-09-30' => LancamentoPelaEscalaService::PULO_FORA_DO_CONTRATO,
            '2026-10-03' => LancamentoPelaEscalaService::PULO_JA_LANCADO,
            '2026-10-04' => LancamentoPelaEscalaService::PULO_FERIADO,
            '2026-10-05' => LancamentoPelaEscalaService::PULO_FOLGA,
            '2026-10-06' => LancamentoPelaEscalaService::PULO_FOLGA,
        ], $resultado['pulados']);
        $this->assertSame(0, PontoAjuste::query()->whereDate('data_referencia', '2026-10-03')->count());
        $this->assertSame(SituacaoDia::Feriado, $this->diaApurado($colaborador, '2026-10-04')->situacao);
    }

    public function test_rodar_de_novo_nao_duplica_os_dias_ja_lancados(): void
    {
        $this->travelTo('2026-10-08 12:00:00');
        $colaborador = Colaborador::factory()->comEscala(Escala::factory()->noitePizzaria()->create())
            ->create(['data_admissao' => '2026-01-01']);

        $this->lancar($colaborador, '2026-10-01', '2026-10-02');
        $segunda = $this->lancar($colaborador, '2026-10-01', '2026-10-02');

        $this->assertSame([], $segunda['lancados']);
        $this->assertSame(8, PontoAjuste::count());
    }

    public function test_gestor_nao_lanca_o_proprio_ponto_pela_escala(): void
    {
        $this->travelTo('2026-10-08 12:00:00');
        $gerente = $this->gerente();
        $colaborador = Colaborador::factory()->for($gerente, 'user')->comEscala()->create(['data_admissao' => '2026-01-01']);

        try {
            $this->lancar($colaborador, '2026-10-01', '2026-10-02', $gerente);
            $this->fail('O gerente lançou o próprio ponto pela escala.');
        } catch (PontoException) {
        }

        $this->assertSame(0, PontoAjuste::count());
    }

    /** @return array{lancados: list<string>, pulados: array<string, string>, recusados: array<string, string>} */
    private function lancar(Colaborador $colaborador, string $de, string $ate, ?User $gestor = null): array
    {
        return app(LancamentoPelaEscalaService::class)->lancar(
            $colaborador,
            Carbon::parse($de),
            Carbon::parse($ate),
            MotivoAjuste::Outro,
            self::JUSTIFICATIVA,
            $gestor ?? $this->gerente(),
        );
    }

    private function diaApurado(Colaborador $colaborador, string $data): PontoDia
    {
        return PontoDia::query()->where('colaborador_id', $colaborador->id)->whereDate('data_referencia', $data)->sole();
    }

    private function gerente(): User
    {
        return User::factory()->gerente()->create(['name_first' => 'Gerente']);
    }
}

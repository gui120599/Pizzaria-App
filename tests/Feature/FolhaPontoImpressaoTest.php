<?php

namespace Tests\Feature;

use App\Models\Colaborador;
use App\Models\Empresa;
use App\Models\Escala;
use App\Models\PontoAjuste;
use App\Models\PontoMarcacao;
use App\Models\PontoPeriodo;
use App\Models\User;
use App\Services\Ponto\ApuracaoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Impressão do espelho no modelo da folha de ponto individual (horários batidos dia a dia). */
class FolhaPontoImpressaoTest extends TestCase
{
    use RefreshDatabase;

    public function test_folha_mostra_os_horarios_do_dia_o_descanso_e_os_dados_do_colaborador(): void
    {
        $this->travelTo('2026-10-14 12:00:00');
        Empresa::create(['empresa_razao_social' => 'EMPORIO DA PIZZA LTDA', 'empresa_cnpj' => '23077901000187']);
        $periodo = PontoPeriodo::factory()->entre('2026-10-05', '2026-10-11')->create();
        // Noite pizzaria: qua–dom 17:30–00:30 com 60 min de intervalo; seg e ter de descanso.
        $colaborador = Colaborador::factory()->comEscala(Escala::factory()->noitePizzaria()->create())
            ->create(['nome' => 'Marlene Borges Fernandes', 'ctps' => '976998/02187-GO', 'cargo' => 'Auxiliar de Cozinha', 'data_admissao' => '2026-01-01']);
        foreach (['2026-10-07 17:31', '2026-10-07 20:30', '2026-10-07 21:30'] as $momento) {
            PontoMarcacao::factory()->for($colaborador)->em($momento)->create();
        }
        PontoAjuste::factory()->doGestor()->inclusao('2026-10-08 00:30:00')
            ->create(['colaborador_id' => $colaborador->id, 'data_referencia' => '2026-10-07']);
        app(ApuracaoService::class)->apurarPeriodo($periodo);
        $this->actingAs(User::factory()->admin()->create(['name_first' => 'Admin']));

        $this->get(route('ponto.espelho.imprimir', ['periodo' => $periodo->id]))
            ->assertOk()
            ->assertSee('CNPJ: 23.077.901/0001-87')
            ->assertSee('MARLENE BORGES FERNANDES')
            ->assertSee('976998/02187-GO')
            ->assertSee('Auxiliar de Cozinha')
            ->assertSeeInOrder(['Entrada:', '17:30', 'Saída:', '00:30', 'Intervalo:', '1:00', 'Descanso Semanal:', 'Segunda e Terça'])
            ->assertSeeInOrder(['05', 'DESCANSO REMUNERADO', '06', 'DESCANSO REMUNERADO', '07', '17:31', '20:30', '21:30', '00:30*']);
    }
}

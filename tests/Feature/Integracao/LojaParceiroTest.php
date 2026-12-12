<?php

namespace Tests\Feature\Integracao;

use App\Models\CanalIntegracao;
use App\Models\HorarioFuncionamento;
use App\Services\Integracao\SituacaoLojaService;
use App\Services\Integracao\TokenCanalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class LojaParceiroTest extends TestCase
{
    use RefreshDatabase;

    private const URL_LOJA = '/api/parceiros/v1/loja';

    /** Sexta-feira (dia_semana 5). */
    private const SEXTA = '2026-12-11';

    protected function setUp(): void
    {
        parent::setUp();

        HorarioFuncionamento::create([
            'horario_dia_semana' => 5,
            'horario_abertura' => '18:00:00',
            'horario_fechamento' => '23:30:00',
            'horario_ativo' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function tokenDo(CanalIntegracao $canal): string
    {
        return app(TokenCanalService::class)->gerar($canal);
    }

    public function test_dentro_do_horario_a_loja_esta_aberta_sem_proxima_abertura(): void
    {
        Carbon::setTestNow(self::SEXTA.' 20:00:00');
        $token = $this->tokenDo(CanalIntegracao::factory()->create());

        $this->withToken($token)->getJson(self::URL_LOJA)
            ->assertOk()
            ->assertJsonPath('aberta', true)
            ->assertJsonPath('proxima_abertura', null)
            ->assertJsonPath('proxima_abertura_em', null);
    }

    public function test_fora_do_horario_a_loja_esta_fechada_com_texto_da_proxima_abertura(): void
    {
        Carbon::setTestNow(self::SEXTA.' 15:00:00');
        $token = $this->tokenDo(CanalIntegracao::factory()->create());

        $this->withToken($token)->getJson(self::URL_LOJA)
            ->assertOk()
            ->assertJsonPath('aberta', false)
            ->assertJsonPath('proxima_abertura', 'hoje às 18:00')
            ->assertJsonPath('proxima_abertura_em', Carbon::parse(self::SEXTA.' 18:00:00')->toIso8601String());
    }

    public function test_tempo_estimado_vem_do_canal(): void
    {
        Carbon::setTestNow(self::SEXTA.' 20:00:00');
        $token = $this->tokenDo(CanalIntegracao::factory()->create(['tempo_preparo_minutos' => 55]));

        $this->withToken($token)->getJson(self::URL_LOJA)
            ->assertOk()
            ->assertJsonPath('tempo_estimado_minutos', 55);
    }

    public function test_horarios_ativos_ordenados_por_dia_e_abertura_no_formato_do_contrato(): void
    {
        Carbon::setTestNow(self::SEXTA.' 20:00:00');
        HorarioFuncionamento::create(['horario_dia_semana' => 5, 'horario_abertura' => '11:00:00', 'horario_fechamento' => '14:00:00', 'horario_ativo' => true]);
        HorarioFuncionamento::create(['horario_dia_semana' => 0, 'horario_abertura' => '18:30:00', 'horario_fechamento' => '22:00:00', 'horario_ativo' => true]);
        HorarioFuncionamento::create(['horario_dia_semana' => 3, 'horario_abertura' => '18:00:00', 'horario_fechamento' => '23:00:00', 'horario_ativo' => false]);
        $token = $this->tokenDo(CanalIntegracao::factory()->create(['tempo_preparo_minutos' => 40]));

        $this->withToken($token)->getJson(self::URL_LOJA)
            ->assertOk()
            ->assertExactJson([
                'aberta' => true,
                'tempo_estimado_minutos' => 40,
                'proxima_abertura' => null,
                'proxima_abertura_em' => null,
                'fechada_ate' => null,
                'horarios' => [
                    ['dia_semana' => 0, 'abre' => '18:30', 'fecha' => '22:00'],
                    ['dia_semana' => 5, 'abre' => '11:00', 'fecha' => '14:00'],
                    ['dia_semana' => 5, 'abre' => '18:00', 'fecha' => '23:30'],
                ],
            ]);
    }

    public function test_service_com_canal_inativo_considera_a_loja_fechada_mesmo_no_horario(): void
    {
        Carbon::setTestNow(self::SEXTA.' 20:00:00');

        $situacao = app(SituacaoLojaService::class)->para(CanalIntegracao::factory()->inativo()->create());

        $this->assertFalse($situacao['aberta']);
        $this->assertSame('na Sexta-feira às 18:00', $situacao['proxima_abertura']);
        $this->assertSame(Carbon::parse('2026-12-18 18:00:00')->toIso8601String(), $situacao['proxima_abertura_em']);
    }
}

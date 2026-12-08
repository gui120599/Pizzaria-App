<?php

namespace Tests\Feature;

use App\Enums\Ponto\OrigemMarcacao;
use App\Filament\Pages\RegistrarPonto;
use App\Models\Colaborador;
use App\Models\ColaboradorRosto;
use App\Models\PontoHistorico;
use App\Models\PontoMarcacao;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/** Página "Registrar ponto" do admin: o rosto identifica (assinatura comparada no servidor), o código é a alternativa. */
class RegistrarPontoTest extends TestCase
{
    use RefreshDatabase;

    private User $operador;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake((string) config('ponto.disco'));
        config(['ponto.facial.exigir_selfie' => true, 'ponto.facial.limiar' => 0.5, 'ponto.facial.margem' => 0.06, 'ponto.facial.amostras' => 3]);
        $this->travelTo('2026-10-14 18:00:00');
        $this->operador = User::factory()->gerente()->create(['name_first' => 'Balcão']);
        $this->actingAs($this->operador);
    }

    public function test_rosto_reconhecido_registra_o_ponto_como_facial_com_selfie(): void
    {
        $ana = $this->comRosto('Ana', 0.0);
        $this->comRosto('Bruno', 0.1);

        Livewire::test(RegistrarPonto::class)
            ->call('reconhecer', self::vetor(0.01))
            ->assertSet('colaboradorId', $ana->id)
            ->assertSeeText('Ana')
            ->assertSeeText('Reconhecido pelo rosto')
            ->call('confirmar', $this->selfie())
            ->assertSet('comprovante.nome', 'Ana')
            ->assertSet('colaboradorId', null);

        $marcacao = PontoMarcacao::query()->sole();
        $this->assertSame($ana->id, $marcacao->colaborador_id);
        $this->assertSame(OrigemMarcacao::Facial, $marcacao->origem);
        $this->assertSame($this->operador->id, $marcacao->registrada_por);
        Storage::disk((string) config('ponto.disco'))->assertExists($marcacao->foto_caminho);
    }

    public function test_rosto_distante_de_todos_nao_identifica(): void
    {
        $this->comRosto('Ana', 0.0);

        Livewire::test(RegistrarPonto::class)
            ->call('reconhecer', self::vetor(0.05))
            ->assertSet('colaboradorId', null)
            ->assertSet('erro', 'Rosto não reconhecido. Use o seu código.');
    }

    public function test_rosto_parecido_com_dois_colaboradores_pede_o_codigo(): void
    {
        $this->comRosto('Ana', 0.0);
        $this->comRosto('Bruna', 0.02);

        Livewire::test(RegistrarPonto::class)
            ->call('reconhecer', self::vetor(0.01))
            ->assertSet('colaboradorId', null)
            ->assertSet('erro', 'Não deu para ter certeza de quem é. Use o seu código.');
    }

    public function test_rosto_de_colaborador_desligado_nao_registra(): void
    {
        $this->comRosto('Ana', 0.0)->update(['data_desligamento' => '2026-10-01']);

        Livewire::test(RegistrarPonto::class)
            ->call('reconhecer', self::vetor(0.0))
            ->assertSet('colaboradorId', null);
    }

    public function test_leitura_incompleta_e_recusada(): void
    {
        $this->comRosto('Ana', 0.0);

        Livewire::test(RegistrarPonto::class)
            ->call('reconhecer', [0.1, 0.2])
            ->assertSet('colaboradorId', null)
            ->assertSet('erro', 'A leitura do rosto veio incompleta. Tente de novo.');
    }

    public function test_codigo_identifica_e_registra_como_quiosque(): void
    {
        $colaborador = Colaborador::factory()->comPin('4821')->comEscala()->create(['nome' => 'Carla']);

        Livewire::test(RegistrarPonto::class)
            ->call('mudarModo', RegistrarPonto::MODO_CODIGO)
            ->set('pin', '4821')
            ->call('identificarPin')
            ->assertSet('colaboradorId', $colaborador->id)
            ->call('confirmar', $this->selfie());

        $this->assertSame(OrigemMarcacao::Quiosque, PontoMarcacao::query()->sole()->origem);
    }

    public function test_cadastro_exige_consentimento_e_substitui_as_amostras(): void
    {
        $colaborador = $this->comRosto('Ana', 0.3);
        $amostras = [self::vetor(0.0), self::vetor(0.01), self::vetor(0.02)];

        $pagina = Livewire::withQueryParams(['cadastrar' => $colaborador->id])->test(RegistrarPonto::class)
            ->assertSet('modo', RegistrarPonto::MODO_CADASTRO)
            ->call('salvarRosto', $amostras, false)
            ->assertNotified('Rosto não cadastrado');
        $this->assertSame(1, $colaborador->rostos()->count());

        $pagina->call('salvarRosto', $amostras, true)->assertNotified('Rosto de Ana cadastrado');

        $this->assertSame(3, $colaborador->rostos()->count());
        $this->assertEquals(self::vetor(0.0), $colaborador->rostos()->orderBy('id')->first()->descritor);
        $this->assertSame($this->operador->id, $colaborador->rostos()->first()->cadastrado_por);
        $this->assertTrue(PontoHistorico::query()->where('evento', 'rosto_cadastrado')->exists());
    }

    public function test_cadastro_com_poucas_amostras_e_recusado(): void
    {
        $colaborador = Colaborador::factory()->comEscala()->create();

        Livewire::withQueryParams(['cadastrar' => $colaborador->id])->test(RegistrarPonto::class)
            ->call('salvarRosto', [self::vetor(0.0)], true)
            ->assertNotified('Rosto não cadastrado');

        $this->assertSame(0, ColaboradorRosto::count());
    }

    /**
     * Se o x-data da raiz mudar entre respostas, o Alpine recria o componente
     * e a câmera (wire:ignore) fica com as mensagens congeladas.
     */
    public function test_configuracao_da_camera_nao_muda_entre_respostas(): void
    {
        $this->comRosto('Ana', 0.0);
        $pagina = Livewire::test(RegistrarPonto::class);
        $antes = self::xDataDaRaiz($pagina->html());
        $this->assertStringContainsString('urlModelos', $antes);

        $this->travel(5)->seconds();
        $pagina->call('reconhecer', self::vetor(0.01))->call('reiniciar');

        $this->assertSame($antes, self::xDataDaRaiz($pagina->html()));
    }

    public function test_usuario_sem_permissao_nao_abre_a_pagina(): void
    {
        $this->actingAs(User::factory()->create(['name_first' => 'Sem acesso']));

        $this->get(RegistrarPonto::getUrl())->assertForbidden();
    }

    public function test_gerente_abre_a_pagina(): void
    {
        $this->get(RegistrarPonto::getUrl())->assertOk()->assertSeeText('Registrar ponto');
    }

    private function comRosto(string $nome, float $valor): Colaborador
    {
        $colaborador = Colaborador::factory()->comEscala()->create(['nome' => $nome]);
        ColaboradorRosto::factory()->for($colaborador)->descritor(self::vetor($valor))->create();

        return $colaborador;
    }

    /** @return list<float> assinatura com os 128 números iguais (distância fácil de calcular) */
    private static function vetor(float $valor): array
    {
        return array_fill(0, 128, $valor);
    }

    private static function xDataDaRaiz(string $html): string
    {
        preg_match('/data-agora-ms="\d+"\s+x-data="(.*?)"\s+x-on:keydown/s', $html, $partes);

        return $partes[1] ?? '';
    }

    private function selfie(): string
    {
        $imagem = imagecreatetruecolor(64, 64);
        ob_start();
        imagejpeg($imagem, null, 70);

        return 'data:image/jpeg;base64,'.base64_encode((string) ob_get_clean());
    }
}

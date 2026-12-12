<?php

namespace Tests\Feature\Integracao;

use App\Enums\EventoIntegracaoEnum;
use App\Models\CanalIntegracao;
use App\Models\HorarioFuncionamento;
use App\Models\IntegracaoMensagem;
use App\Models\Produto;
use App\Models\ProdutoPausa;
use App\Services\Gestao\PausaProdutoService;
use App\Services\Integracao\Catalogo\CatalogoPublicado;
use App\Services\Integracao\Saida\VigiaDoCanal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Mockery\MockInterface;
use RuntimeException;
use Tests\Support\CenarioPedidoExterno;
use Tests\TestCase;

/**
 * D38: catálogo e loja avisados ao app por comparação com o último estado
 * avisado, pelo VigiaDoCanal e pelo comando integracao:avisar-mudancas.
 */
class VigiaDoCanalTest extends TestCase
{
    use CenarioPedidoExterno, RefreshDatabase;

    /** Sexta-feira (dia_semana 5), dentro do horário das 18:00 às 23:30. */
    private const SEXTA_ABERTA = '2026-12-11 20:00:00';

    private const SEXTA_FECHADA = '2026-12-11 23:45:00';

    private Produto $calabresa;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
        $this->travelTo(self::SEXTA_ABERTA);
        HorarioFuncionamento::create([
            'horario_dia_semana' => 5,
            'horario_abertura' => '18:00:00',
            'horario_fechamento' => '23:30:00',
            'horario_ativo' => true,
        ]);

        $this->canal = CanalIntegracao::factory()->create([
            'webhook_url' => 'https://app.exemplo.com/webhook',
            'webhook_segredo' => 'segredo',
        ]);
        $this->calabresa = $this->produto($this->categoria('Pizza Grande'), 'Calabresa');
        $this->publicar($this->calabresa, 50.00);
    }

    private function verificar(?CanalIntegracao $canal = null): void
    {
        app(VigiaDoCanal::class)->verificar($canal ?? $this->canal);
    }

    /** @return list<string> */
    private function eventosGravados(): array
    {
        return IntegracaoMensagem::query()->orderBy('id')->pluck('tipo')->all();
    }

    public function test_primeira_verificacao_so_grava_o_estado_atual_sem_avisar(): void
    {
        $this->verificar();

        $canal = $this->canal->fresh();
        $this->assertSame(app(CatalogoPublicado::class)->para($canal)['versao'], $canal->catalogo_versao_avisada);
        $this->assertTrue($canal->loja_aberta_avisada);
        $this->assertSame([], $this->eventosGravados());
    }

    public function test_pausar_produto_do_canal_avisa_catalogo_atualizado_com_a_nova_versao(): void
    {
        $this->verificar();
        $versaoAntes = $this->canal->fresh()->catalogo_versao_avisada;

        app(PausaProdutoService::class)->pausar($this->calabresa, [ProdutoPausa::CANAL_ONLINE], null, 'Acabou a calabresa', null);
        $this->verificar();

        $mensagem = IntegracaoMensagem::sole();
        $versaoNova = $this->canal->fresh()->catalogo_versao_avisada;
        $this->assertNotSame($versaoAntes, $versaoNova);
        $this->assertSame(EventoIntegracaoEnum::CATALOGO_ATUALIZADO->value, $mensagem->tipo);
        $this->assertSame(['versao' => $versaoNova], $mensagem->payload['dados']);
        $this->assertSame($versaoNova, app(CatalogoPublicado::class)->para($this->canal)['versao']);
    }

    public function test_verificar_de_novo_sem_mudanca_nao_avisa(): void
    {
        $this->verificar();
        $this->verificar();
        $this->verificar();

        $this->assertSame([], $this->eventosGravados());
    }

    public function test_fechar_pelo_horario_avisa_loja_fechada_e_reabrir_avisa_loja_aberta(): void
    {
        $this->verificar();

        $this->travelTo(self::SEXTA_FECHADA);
        $this->verificar();

        $fechada = IntegracaoMensagem::sole();
        $this->assertSame(EventoIntegracaoEnum::LOJA_FECHADA->value, $fechada->tipo);
        $this->assertFalse($fechada->payload['dados']['aberta']);
        $this->assertSame('na Sexta-feira às 18:00', $fechada->payload['dados']['proxima_abertura']);
        $this->assertSame(now()->setDateTime(2026, 12, 18, 18, 0)->toIso8601String(), $fechada->payload['dados']['proxima_abertura_em']);
        $this->assertFalse($this->canal->fresh()->loja_aberta_avisada);

        $this->travelTo('2026-12-18 19:00:00');
        $this->verificar();

        $this->assertSame([EventoIntegracaoEnum::LOJA_FECHADA->value, EventoIntegracaoEnum::LOJA_ABERTA->value], $this->eventosGravados());
        $this->assertTrue(IntegracaoMensagem::query()->latest('id')->first()->payload['dados']['aberta']);
        $this->assertTrue($this->canal->fresh()->loja_aberta_avisada);
    }

    /**
     * A versão é calculada com o canal já travado: calculada antes da trava,
     * um cron e uma ação na tela ao mesmo tempo podiam publicar uma versão
     * velha por cima da que o outro acabou de avisar.
     */
    public function test_versao_do_catalogo_e_calculada_dentro_da_transacao_com_o_canal_travado(): void
    {
        $nivelFora = DB::transactionLevel();
        $nivelNoCalculo = null;
        $this->mock(CatalogoPublicado::class, function (MockInterface $mock) use (&$nivelNoCalculo): void {
            $mock->shouldReceive('atualizar')->once()->andReturnUsing(function () use (&$nivelNoCalculo): array {
                $nivelNoCalculo = DB::transactionLevel();

                return ['versao' => 'v1', 'gerado_em' => now()->toIso8601String(), 'catalogo' => []];
            });
        });

        $this->verificar();

        $this->assertSame($nivelFora + 1, $nivelNoCalculo);
        $this->assertSame('v1', $this->canal->fresh()->catalogo_versao_avisada);
    }

    public function test_canal_sem_webhook_nao_grava_nada(): void
    {
        $this->canal->update(['webhook_url' => null]);

        $this->verificar();

        $canal = $this->canal->fresh();
        $this->assertNull($canal->catalogo_versao_avisada);
        $this->assertNull($canal->loja_aberta_avisada);
        $this->assertSame([], $this->eventosGravados());
    }

    public function test_canal_inativo_nao_grava_nada(): void
    {
        $this->canal->update(['ativo' => false]);

        $this->verificar();

        $this->assertNull($this->canal->fresh()->catalogo_versao_avisada);
        $this->assertSame([], $this->eventosGravados());
    }

    public function test_comando_avisa_os_canais_ativos_com_webhook(): void
    {
        $this->artisan('integracao:avisar-mudancas')->assertSuccessful();
        $this->travelTo(self::SEXTA_FECHADA);

        $this->artisan('integracao:avisar-mudancas')->assertSuccessful();

        $this->assertSame([EventoIntegracaoEnum::LOJA_FECHADA->value], $this->eventosGravados());
    }

    public function test_comando_reporta_o_erro_de_um_canal_e_segue_com_os_outros(): void
    {
        Exceptions::fake();
        $outro = CanalIntegracao::factory()->create(['webhook_url' => 'https://outro.exemplo.com/webhook']);
        CanalIntegracao::factory()->inativo()->create(['webhook_url' => 'https://inativo.exemplo.com/webhook']);
        CanalIntegracao::factory()->create(['webhook_url' => null]);
        $verificados = [];
        $this->mock(VigiaDoCanal::class, function (MockInterface $mock) use (&$verificados): void {
            $mock->shouldReceive('verificar')->andReturnUsing(function (CanalIntegracao $canal) use (&$verificados): void {
                $verificados[] = $canal->id;

                if ($canal->is($this->canal)) {
                    throw new RuntimeException('Catálogo quebrado');
                }
            });
        });

        $this->artisan('integracao:avisar-mudancas')->assertSuccessful();

        $this->assertSame([$this->canal->id, $outro->id], $verificados);
        Exceptions::assertReported(fn (RuntimeException $erro): bool => $erro->getMessage() === 'Catálogo quebrado');
    }
}

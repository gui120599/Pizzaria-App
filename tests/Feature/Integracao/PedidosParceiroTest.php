<?php

namespace Tests\Feature\Integracao;

use App\Enums\MotivoCancelamentoEnum;
use App\Models\CanalIntegracao;
use App\Models\HorarioFuncionamento;
use App\Models\IntegracaoMensagem;
use App\Models\Pedido;
use App\Models\PedidoExterno;
use App\Models\Produto;
use App\Services\Integracao\TokenCanalService;
use App\Services\PedidoStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Support\CenarioPedidoExterno;
use Tests\TestCase;

class PedidosParceiroTest extends TestCase
{
    use CenarioPedidoExterno, RefreshDatabase;

    private const URL = '/api/parceiros/v1/pedidos';

    /** Sexta-feira, 20h, dentro do horário. */
    private const ABERTA = '2026-12-11 20:00:00';

    private string $token;

    private Produto $calabresa;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(self::ABERTA);
        HorarioFuncionamento::create([
            'horario_dia_semana' => 5,
            'horario_abertura' => '18:00:00',
            'horario_fechamento' => '23:30:00',
            'horario_ativo' => true,
        ]);

        $this->canal = CanalIntegracao::factory()->create(['nome' => 'AppX']);
        $this->token = app(TokenCanalService::class)->gerar($this->canal);
        $this->calabresa = $this->produto($this->categoria('Pizza Grande'), 'Calabresa');
        $this->publicar($this->calabresa, 50.00);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function umaPizza(float $preco = 50.00): array
    {
        return $this->pedido([$this->item($this->calabresa, $preco)], subtotal: $preco);
    }

    /** @param  array<string, mixed>  $dados */
    private function enviar(array $dados, ?string $token = null): TestResponse
    {
        return $this->withToken($token ?? $this->token)->postJson(self::URL, $dados);
    }

    private function consultar(string $idExterno = 'APPX-1', ?string $token = null): TestResponse
    {
        return $this->withToken($token ?? $this->token)->getJson(self::URL.'/'.$idExterno);
    }

    /** @param  array<string, mixed>  $corpo */
    private function cancelar(string $idExterno = 'APPX-1', array $corpo = [], ?string $token = null): TestResponse
    {
        return $this->withToken($token ?? $this->token)->postJson(self::URL.'/'.$idExterno.'/cancelamento', $corpo);
    }

    private function pedidoCriado(): Pedido
    {
        $this->enviar($this->umaPizza())->assertCreated();

        return Pedido::sole();
    }

    private function ultimaMensagem(): IntegracaoMensagem
    {
        return IntegracaoMensagem::latest('id')->firstOrFail();
    }

    public function test_cria_o_pedido_e_responde_201_com_status_do_contrato_e_alertas(): void
    {
        $resposta = $this->enviar($this->umaPizza(preco: 52.00));

        $pedido = Pedido::sole();
        $resposta->assertCreated()->assertExactJson([
            'pedido_id' => $pedido->id,
            'id_externo' => 'APPX-1',
            'status' => 'aguardando_aceite',
            'alertas' => [[
                'tipo' => 'divergencia_preco',
                'mensagem' => 'Calabresa: preço enviado R$ 52,00, preço do canal R$ 50,00.',
                'item' => 0,
            ]],
        ]);
        $this->assertSame('52.00', $pedido->pedido_valor_total);
        $this->assertTrue(PedidoExterno::sole()->canal->is($this->canal));

        $mensagem = $this->ultimaMensagem();
        $this->assertSame('pedidos.store', $mensagem->tipo);
        $this->assertSame($pedido->id, $mensagem->pedido_id);
    }

    public function test_mesmo_id_externo_responde_200_com_o_pedido_existente_sem_comparar_o_corpo(): void
    {
        $pedido = $this->pedidoCriado();

        $this->enviar($this->umaPizza(preco: 99.00))
            ->assertOk()
            ->assertJsonPath('pedido_id', $pedido->id)
            ->assertJsonPath('status', 'aguardando_aceite');

        $this->assertSame(1, Pedido::count());
        $this->assertSame($pedido->id, $this->ultimaMensagem()->pedido_id);
    }

    public function test_corpo_fora_do_formato_responde_422_com_o_caminho_de_cada_erro(): void
    {
        $dados = $this->umaPizza();
        unset($dados['cliente']['nome']);
        $dados['itens'][0]['quantidade'] = 0;
        $dados['pagamento']['pago_online'] = false;

        $resposta = $this->enviar($dados)
            ->assertUnprocessable()
            ->assertJsonPath('erro', 'pedido_invalido')
            ->assertJsonPath('mensagem', 'O pedido tem campos ausentes ou em formato inválido.');

        $this->assertEquals([
            'cliente.nome' => ['O campo nome do cliente é obrigatório.'],
            'itens.0.quantidade' => ['O campo quantidade do item deve ser pelo menos 1.'],
            'pagamento.pago_online' => ['Só são aceitos pedidos pagos online (pago_online = true).'],
        ], $resposta->json('erros'));

        $this->assertSame(0, Pedido::count());
        $this->assertNull($this->ultimaMensagem()->pedido_id);
    }

    public function test_item_recusado_pelo_cadastro_responde_422_no_mesmo_formato(): void
    {
        $dados = $this->pedido([$this->item($this->calabresa, 50.00, [['adicional:999', 0]])], subtotal: 50.00);

        $this->enviar($dados)
            ->assertUnprocessable()
            ->assertJsonPath('erro', 'pedido_invalido')
            ->assertJsonPath('erros', ['itens.0.opcoes.0.opcao_id' => ['O adicional adicional:999 não é vinculado a este produto.']]);

        $this->assertSame(0, Pedido::count());
    }

    public function test_loja_fechada_responde_409_sem_criar_o_pedido(): void
    {
        Carbon::setTestNow('2026-12-11 15:00:00');

        $this->enviar($this->umaPizza())
            ->assertConflict()
            ->assertExactJson([
                'erro' => 'loja_fechada',
                'mensagem' => 'A loja está fechada e não recebe pedidos agora. Próxima abertura: hoje às 18:00.',
            ]);

        $this->assertSame(0, Pedido::count());
    }

    public function test_reenvio_de_pedido_ja_recebido_responde_200_mesmo_com_a_loja_fechada(): void
    {
        $pedido = $this->pedidoCriado();
        Carbon::setTestNow('2026-12-12 02:00:00');

        $this->enviar($this->umaPizza())->assertOk()->assertJsonPath('pedido_id', $pedido->id);
    }

    public function test_pedido_de_outro_canal_responde_404(): void
    {
        $this->pedidoCriado();
        $outro = CanalIntegracao::factory()->create();
        $tokenDoOutro = app(TokenCanalService::class)->gerar($outro);

        $this->consultar(token: $tokenDoOutro)->assertNotFound()->assertJsonPath('erro', 'nao_encontrado');
        $this->cancelar(token: $tokenDoOutro)->assertNotFound()->assertJsonPath('erro', 'nao_encontrado');

        $this->assertSame('INICIADO', Pedido::sole()->pedido_status);
    }

    public function test_consulta_devolve_o_status_mapeado_do_pedido(): void
    {
        $pedido = $this->pedidoCriado();
        Carbon::setTestNow(self::ABERTA.' +5 minutes');
        app(PedidoStatusService::class)->confirmar($pedido);

        $this->consultar()->assertOk()->assertExactJson([
            'pedido_id' => $pedido->id,
            'id_externo' => 'APPX-1',
            'status' => 'aceito',
            'status_atualizado_em' => '2026-12-11T20:05:00-03:00',
            'tempo_estimado_minutos' => null,
            'motivo' => null,
            'alertas' => [],
        ]);
    }

    public function test_cancelamento_de_pedido_ainda_nao_aceito_aparece_ao_app_como_cancelado(): void
    {
        $pedido = $this->pedidoCriado();

        $this->cancelar(corpo: ['motivo' => 'cliente desistiu'])
            ->assertOk()
            ->assertJsonPath('status', 'cancelado')
            ->assertJsonPath('motivo', 'Cliente desistiu (Solicitado pelo app: cliente desistiu)');

        $pedido->refresh();
        $this->assertSame('CANCELADO', $pedido->pedido_status);
        $this->assertSame(MotivoCancelamentoEnum::CLIENTE_DESISTIU, $pedido->pedido_motivo_cancelamento);
        $this->assertSame('cliente desistiu', PedidoExterno::sole()->motivo_externo);
        $this->assertSame('cancelado', PedidoExterno::sole()->status_externo);
        $this->consultar()->assertOk()->assertJsonPath('status', 'cancelado');

        $mensagem = $this->ultimaMensagem();
        $this->assertSame('pedidos.cancelar', $mensagem->tipo);
        $this->assertSame($pedido->id, $mensagem->pedido_id);
    }

    public function test_cancelamento_de_pedido_aceito_cancela_sem_motivo_informado(): void
    {
        $pedido = $this->pedidoCriado();
        app(PedidoStatusService::class)->confirmar($pedido);

        $this->cancelar()
            ->assertOk()
            ->assertJsonPath('status', 'cancelado')
            ->assertJsonPath('motivo', 'Cliente desistiu (Solicitado pelo app)');

        $this->assertSame('CANCELADO', $pedido->fresh()->pedido_status);
        $this->assertNull(PedidoExterno::sole()->motivo_externo);
    }

    public function test_cancelamento_em_preparo_responde_409_e_avisa_a_loja(): void
    {
        $pedido = $this->pedidoCriado();
        app(PedidoStatusService::class)->confirmar($pedido);
        app(PedidoStatusService::class)->aceitar($pedido);

        $this->cancelar(corpo: ['motivo' => 'demorou'])
            ->assertConflict()
            ->assertJsonPath('erro', 'cancelamento_nao_permitido');

        $this->assertSame('PREPARANDO', $pedido->fresh()->pedido_status);
        $externo = PedidoExterno::sole();
        $this->assertSame('demorou', $externo->motivo_externo);
        $this->assertEquals(now(), $externo->cancelamento_solicitado_em);
        $this->assertSame([[
            'tipo' => 'cancelamento_solicitado',
            'mensagem' => 'O app pediu o cancelamento depois do início do preparo (motivo: demorou).',
        ]], $externo->alertas);
        $this->assertSame($pedido->id, $this->ultimaMensagem()->pedido_id);

        $this->cancelar()->assertConflict();
        $this->assertCount(1, PedidoExterno::sole()->alertas, 'O alerta não se repete.');
        $this->consultar()->assertJsonPath('status', 'em_preparo')->assertJsonPath('alertas.0.tipo', 'cancelamento_solicitado');
    }

    public function test_cancelamento_com_o_pedido_pronto_avisa_a_loja_com_o_status_real(): void
    {
        $pedido = $this->pedidoCriado();
        app(PedidoStatusService::class)->confirmar($pedido);
        app(PedidoStatusService::class)->aceitar($pedido);
        app(PedidoStatusService::class)->avancar($pedido->refresh());

        $this->cancelar()->assertConflict()->assertJsonPath('erro', 'cancelamento_nao_permitido');

        $this->assertSame('PRONTO', $pedido->fresh()->pedido_status);
        $this->assertSame('O app pediu o cancelamento com o pedido já pronto.', PedidoExterno::sole()->alertas[0]['mensagem']);
    }

    public function test_payload_original_guarda_so_os_campos_validados(): void
    {
        $dados = $this->umaPizza();
        $dados['campo_extra'] = 'não documentado';
        $dados['cliente']['cpf'] = '52998224725';
        $dados['itens'][0]['sku_do_app'] = 'X-1';

        $this->enviar($dados)->assertCreated();

        $payload = PedidoExterno::sole()->payload_original;
        $this->assertArrayNotHasKey('campo_extra', $payload);
        $this->assertArrayNotHasKey('cpf', $payload['cliente']);
        $this->assertArrayNotHasKey('sku_do_app', $payload['itens'][0]);
        $this->assertSame('Maria', $payload['cliente']['nome']);
        $this->assertSame($this->calabresa->id, $payload['itens'][0]['produto_id']);
    }

    public function test_pedido_excluido_no_erp_responde_409_nas_tres_rotas(): void
    {
        $pedido = $this->pedidoCriado();
        $pedido->delete();

        $esperado = ['erro' => 'pedido_indisponivel', 'mensagem' => 'Este pedido foi excluído no ERP.'];
        $this->enviar($this->umaPizza())->assertConflict()->assertExactJson($esperado);
        $this->consultar()->assertConflict()->assertExactJson($esperado);
        $this->cancelar()->assertConflict()->assertExactJson($esperado);

        $this->assertSame(1, Pedido::withTrashed()->count());
        $this->assertSame(1, PedidoExterno::count());
    }

    public function test_cancelamento_de_pedido_ja_cancelado_responde_200_sem_mudar_nada(): void
    {
        $pedido = $this->pedidoCriado();
        app(PedidoStatusService::class)->rejeitar($pedido, null, MotivoCancelamentoEnum::PRODUTO_INDISPONIVEL);

        $this->cancelar(corpo: ['motivo' => 'cliente desistiu'])
            ->assertOk()
            ->assertJsonPath('status', 'recusado')
            ->assertJsonPath('motivo', 'Produto indisponível');

        $this->assertSame(MotivoCancelamentoEnum::PRODUTO_INDISPONIVEL, $pedido->fresh()->pedido_motivo_cancelamento);
        $this->assertNull(PedidoExterno::sole()->motivo_externo);
    }
}

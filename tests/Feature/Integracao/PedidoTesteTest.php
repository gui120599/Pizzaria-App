<?php

namespace Tests\Feature\Integracao;

use App\Enums\DirecaoMensagemEnum;
use App\Filament\Pages\PainelPedidos;
use App\Models\CanalIntegracao;
use App\Models\Cliente;
use App\Models\Comissao;
use App\Models\HistoricoStatusPedido;
use App\Models\HorarioFuncionamento;
use App\Models\IntegracaoMensagem;
use App\Models\ItensPedido;
use App\Models\MovimentacaoProduto;
use App\Models\Pedido;
use App\Models\PedidoExterno;
use App\Models\Pergunta;
use App\Models\ProducaoItem;
use App\Models\Produto;
use App\Models\User;
use App\Services\Integracao\Pedidos\StatusExternoPedido;
use App\Services\Integracao\TokenCanalService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\Support\CenarioPedidoExterno;
use Tests\TestCase;

/**
 * Fase 4, Tarefa 1: pedido de canal em modo teste fica só em pedidos_externos
 * (D45), a loja do canal de teste ignora o horário (D48) e toda requisição do
 * canal de teste vira mensagem (D50).
 */
class PedidoTesteTest extends TestCase
{
    use CenarioPedidoExterno, RefreshDatabase;

    private const URL = '/api/parceiros/v1/pedidos';

    /** Sexta-feira, 20h, dentro do horário das 18:00 às 23:30. */
    private const ABERTA = '2026-12-11 20:00:00';

    /** Sexta-feira, 9h, fora do horário. */
    private const FECHADA = '2026-12-11 09:00:00';

    private string $token;

    private Produto $calabresa;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
        $this->travelTo(self::ABERTA);
        HorarioFuncionamento::create([
            'horario_dia_semana' => 5,
            'horario_abertura' => '18:00:00',
            'horario_fechamento' => '23:30:00',
            'horario_ativo' => true,
        ]);

        $this->canal = CanalIntegracao::factory()->emTeste()->create([
            'nome' => 'AppX — Homologação',
            'webhook_url' => 'https://app.exemplo.com/webhook',
            'webhook_segredo' => 'segredo',
        ]);
        $this->token = app(TokenCanalService::class)->gerar($this->canal);
        $this->calabresa = $this->produto($this->categoria('Pizza Grande'), 'Calabresa');
        $this->publicar($this->calabresa, 50.00);
    }

    /** @return array<string, mixed> */
    private function umaPizza(float $preco = 50.00): array
    {
        return $this->pedido([$this->item($this->calabresa, $preco)], subtotal: $preco);
    }

    /** @param  array<string, mixed>  $dados */
    private function enviar(array $dados): TestResponse
    {
        return $this->withToken($this->token)->postJson(self::URL, $dados);
    }

    private function consultar(string $idExterno = 'APPX-1'): TestResponse
    {
        return $this->withToken($this->token)->getJson(self::URL.'/'.$idExterno);
    }

    /** @param  array<string, mixed>  $corpo */
    private function cancelar(array $corpo = [], string $idExterno = 'APPX-1'): TestResponse
    {
        return $this->withToken($this->token)->postJson(self::URL.'/'.$idExterno.'/cancelamento', $corpo);
    }

    private function ultimaMensagem(): IntegracaoMensagem
    {
        return IntegracaoMensagem::query()->where('direcao', DirecaoMensagemEnum::ENTRADA)->latest('id')->firstOrFail();
    }

    /** @return list<string> */
    private function eventosGravados(): array
    {
        return IntegracaoMensagem::query()->where('direcao', DirecaoMensagemEnum::SAIDA)->pluck('tipo')->all();
    }

    /** @param  list<string>  $permissions */
    private function entrarComo(array $permissions): void
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create(['name_first' => 'Operador']);

        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }

        $this->actingAs($user);
    }

    public function test_pedido_de_canal_em_modo_teste_responde_201_sem_pedido_no_erp(): void
    {
        $this->enviar($this->umaPizza(preco: 52.00))->assertCreated()->assertExactJson([
            'pedido_id' => null,
            'id_externo' => 'APPX-1',
            'status' => 'aguardando_aceite',
            'alertas' => [[
                'tipo' => 'divergencia_preco',
                'mensagem' => 'Calabresa: preço enviado R$ 52,00, preço do canal R$ 50,00.',
                'item' => 0,
            ]],
        ]);

        $externo = PedidoExterno::sole();
        $this->assertTrue($externo->ehTeste());
        $this->assertNull($externo->pedido_id);
        $this->assertSame(StatusExternoPedido::AGUARDANDO_ACEITE, $externo->status_externo);
        $this->assertEquals(now(), $externo->status_atualizado_em);
        $this->assertSame('Maria', $externo->cliente_nome);
        $this->assertSame('52.00', $externo->valor_pago_online);
        $this->assertSame('APPX-1', $externo->payload_original['id_externo']);
        $this->assertCount(1, $externo->alertas);

        $this->assertSame(0, Pedido::withTrashed()->count());
        $this->assertSame(0, ItensPedido::count());
        $this->assertSame(0, Cliente::count());
        $this->assertSame(0, HistoricoStatusPedido::count());
        $this->assertSame(0, ProducaoItem::count());
        $this->assertSame(0, Comissao::count());
        $this->assertSame(0, MovimentacaoProduto::count());
        $this->assertSame([], $this->eventosGravados(), 'aguardando_aceite não tem evento.');

        $mensagem = $this->ultimaMensagem();
        $this->assertSame('pedidos.store', $mensagem->tipo);
        $this->assertNull($mensagem->pedido_id);
    }

    public function test_itens_resumo_traz_produto_sabores_opcoes_quantidade_e_valor(): void
    {
        $grande = $this->categoriaDeSabores('Pizza Média', [1, 2]);
        $frango = $this->produto($grande, 'Frango');
        $portuguesa = $this->produto($grande, 'Portuguesa');
        $borda = Pergunta::factory()->daCategoria($grande)->comOpcoes(['Catupiry' => 10.00])
            ->create(['pergunta_texto' => 'Escolha a borda']);
        $bacon = $this->adicional([$frango, $portuguesa], 'Bacon', 5.00);
        $this->publicar($frango, 60.00);
        $this->publicar($portuguesa, 60.00);

        $this->enviar($this->pedido([
            $this->item($frango, 60.00, [
                ['sabor:'.$portuguesa->id],
                ['pergunta_opcao:'.$this->opcao($borda, 'Catupiry')->id, 10.00],
                ['adicional:'.$bacon->id, 5.00],
            ], quantidade: 2, observacao: 'bem assada'),
            $this->item($this->calabresa, 50.00),
        ], subtotal: 200.00, desconto: 20.00))->assertCreated();

        $this->assertEquals([
            [
                'produto' => 'Frango',
                'sabores' => ['Frango (MEIA)', 'Portuguesa (MEIA)'],
                'opcoes' => ['Escolha a borda: Catupiry', 'Adicional: Bacon'],
                'quantidade' => 2,
                'valor' => 150,
                'observacao' => 'bem assada',
            ],
            [
                'produto' => 'Calabresa',
                'sabores' => [],
                'opcoes' => [],
                'quantidade' => 1,
                'valor' => 50,
                'observacao' => null,
            ],
        ], PedidoExterno::sole()->itens_resumo, 'O JSON do MySQL reordena as chaves: compara sem a ordem.');
    }

    public function test_pedido_invalido_responde_422_igual_ao_real_sem_gravar(): void
    {
        $dados = $this->umaPizza();
        $dados['itens'][0]['produto_id'] = 999999;

        $this->enviar($dados)
            ->assertUnprocessable()
            ->assertJsonPath('erro', 'pedido_invalido')
            ->assertJsonPath('erros', ['itens.0.produto_id' => ['O produto 999999 não existe ou não está habilitado neste canal.']]);

        $this->assertSame(0, PedidoExterno::count());
    }

    public function test_reenvio_responde_200_com_o_mesmo_registro(): void
    {
        $this->enviar($this->umaPizza())->assertCreated();

        $this->enviar($this->umaPizza(preco: 99.00))
            ->assertOk()
            ->assertJsonPath('pedido_id', null)
            ->assertJsonPath('id_externo', 'APPX-1')
            ->assertJsonPath('status', 'aguardando_aceite');

        $this->assertSame(1, PedidoExterno::count());
        $this->assertSame('50.00', PedidoExterno::sole()->valor_pago_online);
    }

    public function test_desligar_o_modo_teste_nao_transforma_o_pedido_de_teste_em_real(): void
    {
        $this->enviar($this->umaPizza())->assertCreated();
        $this->canal->update(['modo_teste' => false]);

        $this->enviar($this->umaPizza())->assertOk()->assertJsonPath('pedido_id', null);
        $this->consultar()->assertOk()->assertJsonPath('pedido_id', null)->assertJsonPath('status', 'aguardando_aceite');

        $this->assertSame(0, Pedido::count());
        $this->assertTrue(PedidoExterno::sole()->ehTeste());
    }

    public function test_consulta_devolve_o_status_gravado_e_registra_a_mensagem_sem_pedido(): void
    {
        $this->enviar($this->umaPizza())->assertCreated();
        $externo = PedidoExterno::sole();
        $externo->update(['status_externo' => StatusExternoPedido::ACEITO, 'tempo_estimado_minutos' => 30]);

        $this->consultar()->assertOk()->assertExactJson([
            'pedido_id' => null,
            'id_externo' => 'APPX-1',
            'status' => 'aceito',
            'status_atualizado_em' => '2026-12-11T20:00:00-03:00',
            'tempo_estimado_minutos' => 30,
            'motivo' => null,
            'alertas' => [],
        ]);

        $this->assertSame(StatusExternoPedido::ACEITO, $externo->fresh()->status_externo, 'O status do pedido de teste não é recalculado.');
        $mensagem = $this->ultimaMensagem();
        $this->assertSame('pedidos.show', $mensagem->tipo);
        $this->assertSame(200, $mensagem->http_status);
        $this->assertNull($mensagem->pedido_id);
    }

    public function test_cancelamento_aguardando_aceite_responde_200_cancelado_sem_evento(): void
    {
        $this->enviar($this->umaPizza())->assertCreated();
        $this->travelTo(self::ABERTA.' +3 minutes');

        $this->cancelar(['motivo' => 'cliente desistiu'])->assertOk()->assertExactJson([
            'pedido_id' => null,
            'id_externo' => 'APPX-1',
            'status' => 'cancelado',
            'status_atualizado_em' => '2026-12-11T20:03:00-03:00',
            'tempo_estimado_minutos' => null,
            'motivo' => 'cliente desistiu',
            'alertas' => [],
        ]);

        $externo = PedidoExterno::sole();
        $this->assertSame('cliente desistiu', $externo->motivo_externo);
        $this->assertEquals(now(), $externo->cancelamento_solicitado_em);
        $this->assertSame([], $this->eventosGravados(), 'D35: o cancelamento pedido pelo app não gera pedido.cancelado.');
        $this->assertSame('pedidos.cancelar', $this->ultimaMensagem()->tipo);

        $this->cancelar(['motivo' => 'outro motivo'])->assertOk()->assertJsonPath('status', 'cancelado');
        $this->assertSame('cliente desistiu', $externo->fresh()->motivo_externo, 'Já cancelado: nada muda.');
    }

    public function test_cancelamento_aceito_cancela_sem_motivo_informado(): void
    {
        $this->enviar($this->umaPizza())->assertCreated();
        PedidoExterno::sole()->update(['status_externo' => StatusExternoPedido::ACEITO]);

        $this->cancelar()->assertOk()->assertJsonPath('status', 'cancelado')->assertJsonPath('motivo', null);

        $this->assertNull(PedidoExterno::sole()->motivo_externo);
    }

    public function test_cancelamento_em_preparo_responde_409_e_registra_a_solicitacao_uma_vez(): void
    {
        $this->enviar($this->umaPizza())->assertCreated();
        PedidoExterno::sole()->update(['status_externo' => StatusExternoPedido::EM_PREPARO]);

        $this->cancelar(['motivo' => 'demorou'])
            ->assertConflict()
            ->assertJsonPath('erro', 'cancelamento_nao_permitido');

        $externo = PedidoExterno::sole();
        $this->assertSame(StatusExternoPedido::EM_PREPARO, $externo->status_externo);
        $this->assertSame('demorou', $externo->motivo_externo);
        $this->assertEquals(now(), $externo->cancelamento_solicitado_em);
        $this->assertSame([[
            'tipo' => 'cancelamento_solicitado',
            'mensagem' => 'O app pediu o cancelamento depois do início do preparo (motivo: demorou).',
        ]], $externo->alertas);
        $this->assertSame(409, $this->ultimaMensagem()->http_status);

        $this->cancelar()->assertConflict();
        $this->assertCount(1, PedidoExterno::sole()->alertas, 'O alerta não se repete.');
        $this->consultar()->assertJsonPath('status', 'em_preparo')->assertJsonPath('alertas.0.tipo', 'cancelamento_solicitado');
    }

    public function test_cancelamento_de_pedido_retirado_responde_409_com_o_status_no_alerta(): void
    {
        $this->enviar($this->umaPizza())->assertCreated();
        PedidoExterno::sole()->update(['status_externo' => StatusExternoPedido::RETIRADO]);

        $this->cancelar()->assertConflict()->assertJsonPath('erro', 'cancelamento_nao_permitido');

        $this->assertSame('O app pediu o cancelamento com o pedido já entregue.', PedidoExterno::sole()->alertas[0]['mensagem']);
    }

    public function test_cancelamento_de_pedido_recusado_responde_200_sem_mudar_nada(): void
    {
        $this->enviar($this->umaPizza())->assertCreated();
        PedidoExterno::sole()->update(['status_externo' => StatusExternoPedido::RECUSADO, 'motivo_externo' => 'Teste de recusa']);

        $this->cancelar(['motivo' => 'cliente desistiu'])
            ->assertOk()
            ->assertJsonPath('status', 'recusado')
            ->assertJsonPath('motivo', 'Teste de recusa');

        $this->assertNull(PedidoExterno::sole()->cancelamento_solicitado_em);
    }

    public function test_pedido_de_teste_de_outro_canal_responde_404(): void
    {
        PedidoExterno::factory()->deTeste()->create(['id_externo' => 'OUTRO-1']);

        $this->consultar('OUTRO-1')->assertNotFound();
        $this->cancelar(idExterno: 'OUTRO-1')->assertNotFound();
    }

    public function test_loja_do_canal_de_teste_fica_aberta_fora_do_horario(): void
    {
        $this->travelTo(self::FECHADA);

        $this->withToken($this->token)->getJson('/api/parceiros/v1/loja')
            ->assertOk()
            ->assertJsonPath('aberta', true)
            ->assertJsonPath('proxima_abertura', null);

        $this->enviar($this->umaPizza())->assertCreated();

        $real = CanalIntegracao::factory()->create();
        $this->withToken(app(TokenCanalService::class)->gerar($real))->getJson('/api/parceiros/v1/loja')
            ->assertOk()
            ->assertJsonPath('aberta', false);
    }

    public function test_loja_do_canal_de_teste_fecha_com_a_pausa_do_canal(): void
    {
        $this->travelTo(self::FECHADA);
        $this->canal->update(['fechado_ate' => now()->addMinutes(30)]);

        $this->withToken($this->token)->getJson('/api/parceiros/v1/loja')
            ->assertOk()
            ->assertJsonPath('aberta', false)
            ->assertJsonPath('proxima_abertura', 'hoje às 09:30')
            ->assertJsonPath('proxima_abertura_em', now()->addMinutes(30)->toIso8601String());

        $this->enviar($this->umaPizza())->assertConflict()->assertJsonPath('erro', 'loja_fechada');
        $this->assertSame(0, PedidoExterno::count());
    }

    public function test_painel_de_pedidos_nao_mostra_pausa_nem_pausa_o_canal_de_teste(): void
    {
        $this->entrarComo(['view_any:pedido', 'accept:pedido']);
        $this->enviar($this->umaPizza())->assertCreated();

        $painel = Livewire::test(PainelPedidos::class)->assertActionHidden('pausarApps');
        $this->assertTrue(collect($painel->get('colunas'))->every(fn ($coluna): bool => $coluna->isEmpty()), 'O pedido de teste não aparece no painel.');

        $real = CanalIntegracao::factory()->create(['nome' => 'AppY']);
        $this->canal->update(['fechado_ate' => now()->addHour()]);

        Livewire::test(PainelPedidos::class)
            ->assertActionVisible('pausarApps')
            ->assertActionHidden('retomarApps')
            ->assertDontSee('Apps pausados')
            ->callAction('pausarApps', ['canal' => 'todos', 'duracao' => '30'])
            ->assertHasNoFormErrors()
            ->assertNotified('Apps pausados até 20:30');

        $this->assertTrue($real->refresh()->estaPausado());
        $this->assertEquals(now()->addHour(), $this->canal->refresh()->fechado_ate, 'A pausa do canal de teste não muda.');

        Livewire::test(PainelPedidos::class)->callAction('retomarApps');

        $this->assertFalse($real->refresh()->estaPausado());
        $this->assertTrue($this->canal->refresh()->estaPausado(), '"Retomar apps" do painel não mexe no canal de teste.');
    }

    public function test_consultas_bem_sucedidas_sao_registradas_so_em_modo_teste(): void
    {
        $this->withToken($this->token)->getJson('/api/parceiros/v1/catalogo')->assertOk();
        $this->withToken($this->token)->getJson('/api/parceiros/v1/loja')->assertOk();

        $this->assertSame(['catalogo', 'loja'], IntegracaoMensagem::query()->orderBy('id')->pluck('tipo')->all());
        $this->assertSame($this->canal->id, $this->ultimaMensagem()->canal_id);

        $real = CanalIntegracao::factory()->create();
        $this->withToken(app(TokenCanalService::class)->gerar($real))->getJson('/api/parceiros/v1/catalogo')->assertOk();

        $this->assertSame(0, IntegracaoMensagem::query()->where('canal_id', $real->id)->count());
    }
}

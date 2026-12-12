<?php

namespace Tests\Feature\Integracao;

use App\Enums\PedidoOrigemEnum;
use App\Filament\Pages\AtenderPedido;
use App\Filament\Pages\OperarVenda;
use App\Livewire\ConfirmacoesPedidos;
use App\Livewire\PedidoProdutoSelector;
use App\Models\Caixa;
use App\Models\CanalIntegracao;
use App\Models\ItensPedido;
use App\Models\ItensVenda;
use App\Models\Pedido;
use App\Models\Produto;
use App\Models\SessaoCaixa;
use App\Models\User;
use App\Services\CortesiaService;
use App\Services\Integracao\Pedidos\CriadorDePedidoExterno;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use RuntimeException;
use Tests\Support\CenarioPedidoExterno;
use Tests\TestCase;

/**
 * D21 e D28: pedido de app de delivery não é reprecificado, não recebe
 * cortesia, não é editado no Atender Pedido nem nas telas legadas e fica fora
 * de zerar-iniciados, /confirmacoes e dos pedidos avulsos do PDV.
 */
class GuardasPedidoExternoTest extends TestCase
{
    use CenarioPedidoExterno, RefreshDatabase;

    private User $admin;

    private Produto $calabresa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create(['name_first' => 'Admin']);
        $this->actingAs($this->admin);

        $this->canal = CanalIntegracao::factory()->create(['nome' => 'AppX']);
        $this->calabresa = $this->produto($this->categoria('Pizza Grande'), 'Calabresa', ['produto_preco_venda' => 50.00]);
        $this->publicar($this->calabresa, 50.00);
    }

    /** Pedido do app com duas calabresas a R$ 72,40 e R$ 10,00 de desconto rateado. */
    private function pedidoDoApp(string $status = 'INICIADO'): Pedido
    {
        $resultado = app(CriadorDePedidoExterno::class)->criar(
            $this->canal,
            $this->pedido([$this->item($this->calabresa, 72.40, quantidade: 2)], subtotal: 144.80, desconto: 10.00),
        );

        $pedido = $resultado->pedido;

        if ($status !== 'INICIADO') {
            $pedido->update(['pedido_status' => $status]);
        }

        return $pedido->refresh();
    }

    private function pedidoNormal(string $status = 'INICIADO', PedidoOrigemEnum $origem = PedidoOrigemEnum::ATENDENTE): Pedido
    {
        $pedido = Pedido::create(['pedido_status' => $status, 'pedido_origem' => $origem]);

        ItensPedido::create([
            'item_pedido_pedido_id' => $pedido->id,
            'item_pedido_produto_id' => $this->calabresa->id,
            'item_pedido_quantidade' => 1,
            'item_pedido_valor_unitario' => 50.00,
            'item_pedido_valor' => 50.00,
            'item_pedido_desconto' => 0,
            'item_pedido_valor_adicionais' => 0,
            'item_pedido_status' => 'INSERIDO',
        ]);

        return $pedido;
    }

    private function itemDe(Pedido $pedido): ItensPedido
    {
        return ItensPedido::where('item_pedido_pedido_id', $pedido->id)->firstOrFail();
    }

    public function test_recalcular_valores_nao_reprecifica_item_de_pedido_do_app(): void
    {
        $item = $this->itemDe($this->pedidoDoApp());
        $antes = $item->only(['item_pedido_valor_unitario', 'item_pedido_desconto', 'item_pedido_valor', 'item_pedido_valor_adicionais']);
        $this->calabresa->update(['produto_preco_venda' => 99.00]);

        $item->refresh()->recalcularValores();

        $this->assertSame($antes, $item->only(array_keys($antes)));
        $this->assertFalse($item->isDirty());
        $this->assertEqualsWithDelta(134.80, (float) $item->item_pedido_valor, 0.001);
    }

    public function test_recalcular_valores_continua_reprecificando_item_de_pedido_normal(): void
    {
        $item = $this->itemDe($this->pedidoNormal('ABERTO'));
        $this->calabresa->update(['produto_preco_venda' => 55.00]);

        $item->refresh()->recalcularValores();

        $this->assertEqualsWithDelta(55.00, (float) $item->item_pedido_valor_unitario, 0.001);
        $this->assertEqualsWithDelta(55.00, (float) $item->item_pedido_valor, 0.001);
    }

    public function test_cortesia_e_recusada_em_pedido_do_app(): void
    {
        $pedido = $this->pedidoDoApp('ABERTO');
        $item = $this->itemDe($pedido);

        try {
            app(CortesiaService::class)->concederItem($item, $this->admin, null, null, 'Cliente reclamou');
            $this->fail('A cortesia deveria ser recusada.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Pedido do app AppX', $e->getMessage());
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('não aceita cortesia');

        try {
            app(CortesiaService::class)->concederPedido($pedido, $this->admin, null, null, 'Cliente reclamou');
        } finally {
            $this->assertFalse((bool) $item->refresh()->item_pedido_cortesia);
        }
    }

    public function test_atender_pedido_abre_pedido_do_app_somente_leitura_com_aviso_e_nao_grava(): void
    {
        $pedido = $this->pedidoDoApp();

        Livewire::test(AtenderPedido::class, ['pedido' => $pedido])
            ->assertSet('somenteLeitura', true)
            ->assertSet('avisoAppParceiro', 'Pedido do app AppX: itens e preço vêm do app; para mudar, recuse ou cancele.')
            ->assertSee('Pedido do app AppX: itens e preço vêm do app; para mudar, recuse ou cancele.')
            ->set('statusSelecionado', 'PREPARANDO')
            ->call('save');

        $this->assertSame('INICIADO', $pedido->refresh()->pedido_status);
    }

    public function test_atender_pedido_continua_editavel_para_pedido_normal_no_mesmo_status(): void
    {
        Livewire::test(AtenderPedido::class, ['pedido' => $this->pedidoNormal()])
            ->assertSet('somenteLeitura', false)
            ->assertSet('avisoAppParceiro', null);
    }

    public function test_seletor_de_produtos_nao_altera_itens_do_pedido_do_app(): void
    {
        $pedido = $this->pedidoDoApp();
        $item = $this->itemDe($pedido);

        Livewire::test(PedidoProdutoSelector::class, ['pedidoId' => $pedido->id])
            ->call('incrementarQtd', (string) $item->id)
            ->assertSet('erroPromocao', 'Pedido do app AppX: itens e preço vêm do app; para mudar, recuse ou cancele.')
            ->call('removerItem', (string) $item->id);

        $this->assertEqualsWithDelta(2.0, (float) $item->refresh()->item_pedido_quantidade, 0.001);
        $this->assertSame(1, ItensPedido::where('item_pedido_pedido_id', $pedido->id)->count());
    }

    public function test_telas_legadas_nao_alteram_itens_nem_pedido_do_app(): void
    {
        $pedido = $this->pedidoDoApp();
        $item = $this->itemDe($pedido);

        $this->postJson(route('item_pedido.update_qtd_valor'), ['id' => $item->id, 'item_pedido_quantidade' => 3])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('pedido');
        $this->postJson(route('item_pedido.store'), ['item_pedido_pedido_id' => $pedido->id, 'item_pedido_produto_id' => $this->calabresa->id, 'item_pedido_quantidade' => 1])
            ->assertUnprocessable();
        $this->get(route('pedido.editar', $pedido->id))->assertForbidden();

        $this->assertEqualsWithDelta(2.0, (float) $item->refresh()->item_pedido_quantidade, 0.001);
        $this->assertSame(1, ItensPedido::where('item_pedido_pedido_id', $pedido->id)->count());
    }

    public function test_zerar_iniciados_preserva_o_pedido_do_app_e_cancela_o_normal(): void
    {
        $doApp = $this->pedidoDoApp();
        $normal = $this->pedidoNormal();

        $this->artisan('pedidos:zerar-iniciados', ['--confirmar' => true])->assertSuccessful();

        $this->assertSame('INICIADO', $doApp->refresh()->pedido_status);
        $this->assertSame('CANCELADO', $normal->refresh()->pedido_status);
    }

    public function test_confirmacoes_legada_nao_lista_nem_mexe_no_pedido_do_app(): void
    {
        $doApp = $this->pedidoDoApp();
        $doCardapio = $this->pedidoNormal(origem: PedidoOrigemEnum::CARDAPIO);

        $this->assertSame([$doCardapio->id], ConfirmacoesPedidos::pendentes()->pluck('id')->all());

        $tela = Livewire::test(ConfirmacoesPedidos::class);
        $this->assertSame([$doCardapio->id], $tela->viewData('pedidos')->pluck('id')->all());

        $tela->call('cancelar', $doApp->id)->call('confirmar', $doApp->id);

        $this->assertSame('INICIADO', $doApp->refresh()->pedido_status);
    }

    public function test_pdv_nao_lista_nem_lanca_pedido_do_app_nos_pedidos_avulsos(): void
    {
        SessaoCaixa::create([
            'sessaocaixa_caixa_id' => Caixa::create(['caixa_nome' => 'Caixa 1'])->id,
            'sessaocaixa_status' => 'ABERTA',
            'sessaocaixa_data_hora_abertura' => now(),
            'sessaocaixa_saldo_inicial' => 0,
            'sessaocaixa_user_id' => $this->admin->id,
        ]);
        $doApp = $this->pedidoDoApp('ABERTO');
        $normal = $this->pedidoNormal('ABERTO');

        $pdv = Livewire::test(OperarVenda::class);

        $this->assertSame([$normal->id], $pdv->instance()->pedidosAvulsos->pluck('id')->all());

        $pdv->call('lancarPedidoAvulso', $doApp->id);

        $this->assertNull($this->itemDe($doApp)->item_pedido_venda_id);
        $this->assertSame(0, ItensVenda::count());
    }
}

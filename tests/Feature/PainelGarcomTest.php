<?php

namespace Tests\Feature;

use App\Enums\ProdutoTipoEnum;
use App\Enums\StatusPedidoEnum;
use App\Filament\Garcom\Pages\AtenderMesa;
use App\Filament\Garcom\Pages\Auth\LoginGarcom;
use App\Filament\Garcom\Pages\MapaMesas;
use App\Livewire\PedidoProdutoSelector;
use App\Models\Categoria;
use App\Models\ItensPedido;
use App\Models\Mesa;
use App\Models\Pedido;
use App\Models\Produto;
use App\Models\SessaoMesa;
use App\Models\User;
use App\Services\Garcom\AtendimentoMesaService;
use App\Services\SessaoMesaService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

class PainelGarcomTest extends TestCase
{
    use RefreshDatabase;

    private User $garcom;

    private Mesa $mesa;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('garcom'));

        $this->garcom = User::factory()->garcom()->comPin('1234')->create(['name_first' => 'Ana']);
        $this->mesa = Mesa::create(['mesa_nome' => 'Mesa 1', 'mesa_status' => 'LIBERADA', 'mesa_numero' => 1]);
    }

    private function sessaoAberta(): SessaoMesa
    {
        return app(SessaoMesaService::class)->abrir($this->mesa->id, $this->garcom->id);
    }

    private function item(Pedido $pedido): ItensPedido
    {
        $produto = Produto::create([
            'produto_descricao' => 'Calabresa',
            'produto_categoria_id' => Categoria::create(['categoria_nome' => 'Pizzas'])->id,
            'produto_tipo' => ProdutoTipoEnum::PRODUZIDO->value,
            'produto_preco_venda' => 50.00,
        ]);

        return ItensPedido::create([
            'item_pedido_pedido_id' => $pedido->id,
            'item_pedido_produto_id' => $produto->id,
            'item_pedido_quantidade' => 1,
            'item_pedido_valor_unitario' => 50.00,
            'item_pedido_valor' => 50.00,
            'item_pedido_desconto' => 0,
            'item_pedido_valor_adicionais' => 0,
            'item_pedido_status' => 'INSERIDO',
        ]);
    }

    public function test_garcom_acessa_o_salao_mas_nao_o_admin(): void
    {
        $this->actingAs($this->garcom);

        $this->get('/garcom')->assertOk()->assertSee('Mesa 1');
        $this->get('/admin')->assertForbidden();
    }

    public function test_admin_tem_atalho_para_o_painel_do_garcom_so_para_quem_acessa(): void
    {
        $this->actingAs(User::factory()->gerente()->create(['name_first' => 'Gil']));
        $this->get('/admin')->assertOk()->assertSee('Painel do Garçom')->assertSee(url('/garcom'));

        $this->actingAs(User::factory()->caixa()->create(['name_first' => 'Cris']));
        $this->get('/admin')->assertOk()->assertDontSee('Painel do Garçom');
    }

    public function test_entregador_nao_acessa_o_salao(): void
    {
        $this->actingAs(User::factory()->entregador()->create(['name_first' => 'Beto']));

        $this->get('/garcom')->assertForbidden();
    }

    public function test_login_por_pin(): void
    {
        Livewire::test(LoginGarcom::class)
            ->assertSet('modo', 'pin')
            ->call('escolherUsuario', $this->garcom->id)
            ->set('pin', '1234')
            ->call('entrarComPin');

        $this->assertAuthenticatedAs($this->garcom);
    }

    public function test_login_por_pin_errado_nao_autentica(): void
    {
        Livewire::test(LoginGarcom::class)
            ->call('escolherUsuario', $this->garcom->id)
            ->set('pin', '9999')
            ->call('entrarComPin')
            ->assertNotified('PIN incorreto.');

        $this->assertGuest();
    }

    public function test_abrir_mesa_pelo_mapa(): void
    {
        $this->actingAs($this->garcom);

        Livewire::test(MapaMesas::class)
            ->call('tocarMesa', $this->mesa->id)
            ->assertActionMounted('abrirMesa')
            ->setActionData(['pessoas' => 3])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $sessao = SessaoMesa::where('sessao_mesa_mesa_id', $this->mesa->id)->sole();
        $this->assertSame(3, $sessao->sessao_mesa_pessoas);
        $this->assertSame($this->garcom->id, $sessao->sessao_mesa_usuario_id);
    }

    public function test_garcom_mostra_o_qr_da_mesa_na_tela(): void
    {
        $this->actingAs($this->garcom);
        $sessao = $this->sessaoAberta();

        Livewire::test(AtenderMesa::class, ['sessao' => $sessao->id])
            ->assertSee('QR da mesa')
            ->mountAction('verQr')
            ->assertActionMounted('verQr')
            ->assertMountedActionModalSee('/mesa/'.$this->mesa->fresh()->mesa_codigo_qr)
            ->assertMountedActionModalSeeHtml('data:image/png;base64');
    }

    public function test_enviar_rodada_pela_tela_da_mesa(): void
    {
        $this->actingAs($this->garcom);
        $sessao = $this->sessaoAberta();

        $tela = Livewire::test(AtenderMesa::class, ['sessao' => $sessao->id]);
        $rascunho = Pedido::findOrFail($tela->get('rascunhoId'));
        $this->item($rascunho);

        $tela->call('enviarRodada')->assertSet('aba', 'rodadas');

        $this->assertSame(StatusPedidoEnum::ABERTO->value, $rascunho->fresh()->pedido_status);
        $this->assertNotSame($rascunho->id, $tela->get('rascunhoId'));
    }

    public function test_mesmo_login_em_dois_aparelhos_monta_duas_rodadas_na_mesa(): void
    {
        $this->actingAs($this->garcom);
        $sessao = $this->sessaoAberta();

        $aparelhoA = Livewire::test(AtenderMesa::class, ['sessao' => $sessao->id]);
        $this->flushSession();
        $aparelhoB = Livewire::test(AtenderMesa::class, ['sessao' => $sessao->id]);
        $rodadaA = Pedido::findOrFail($aparelhoA->get('rascunhoId'));
        $rodadaB = Pedido::findOrFail($aparelhoB->get('rascunhoId'));
        $this->item($rodadaA);
        $this->item($rodadaB);
        $this->item($rodadaB);

        $aparelhoA->call('enviarRodada');

        $this->assertNotSame($rodadaA->id, $rodadaB->id);
        $this->assertSame(StatusPedidoEnum::ABERTO->value, $rodadaA->fresh()->pedido_status);
        $this->assertSame(1, $rodadaA->item_pedido_pedido_id()->count());
        $this->assertSame(StatusPedidoEnum::INICIADO->value, $rodadaB->fresh()->pedido_status);
        $this->assertSame(2, $rodadaB->item_pedido_pedido_id()->count());
    }

    public function test_voltar_a_mesa_no_mesmo_aparelho_retoma_a_rodada(): void
    {
        $this->actingAs($this->garcom);
        $sessao = $this->sessaoAberta();

        $rodada = Livewire::test(AtenderMesa::class, ['sessao' => $sessao->id])->get('rascunhoId');

        Livewire::test(AtenderMesa::class, ['sessao' => $sessao->id])->assertSet('rascunhoId', $rodada);
        $this->flushSession();
        Livewire::withQueryParams(['rodada' => $rodada])
            ->test(AtenderMesa::class, ['sessao' => $sessao->id])
            ->assertSet('rascunhoId', $rodada);
    }

    public function test_rodada_de_outro_aparelho_pode_ser_continuada_aqui(): void
    {
        $this->actingAs($this->garcom);
        $sessao = $this->sessaoAberta();
        $deOutroAparelho = app(AtendimentoMesaService::class)->rascunho($sessao, $this->garcom);
        $this->item($deOutroAparelho);
        $doColega = app(AtendimentoMesaService::class)->rascunho($sessao, User::factory()->garcom()->create(['name_first' => 'Bia']));
        $this->item($doColega);

        Livewire::test(AtenderMesa::class, ['sessao' => $sessao->id])
            ->set('aba', 'rodadas')
            ->assertSee('Rodada montada e não enviada')
            ->assertSeeHtml("continuarRodada({$deOutroAparelho->id})")
            ->assertDontSeeHtml("continuarRodada({$doColega->id})")
            ->call('continuarRodada', $doColega->id)
            ->assertNotified('Essa rodada já foi enviada ou não está mais em montagem.')
            ->call('continuarRodada', $deOutroAparelho->id)
            ->assertSet('rascunhoId', $deOutroAparelho->id)
            ->assertSet('aba', 'pedir');

        Livewire::test(AtenderMesa::class, ['sessao' => $sessao->id])->assertSet('rascunhoId', $deOutroAparelho->id);
    }

    public function test_rodada_da_tela_da_mesa_nao_aceita_troca_pelo_navegador(): void
    {
        $this->actingAs($this->garcom);
        $sessao = $this->sessaoAberta();

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(AtenderMesa::class, ['sessao' => $sessao->id])->set('rascunhoId', 999);
    }

    public function test_marcar_rodada_pronta_como_servida(): void
    {
        $this->actingAs($this->garcom);
        $sessao = $this->sessaoAberta();
        $rodada = app(AtendimentoMesaService::class)->rascunho($sessao, $this->garcom);
        $this->item($rodada);
        app(AtendimentoMesaService::class)->enviarRodada($rodada);
        $rodada->fresh()->update(['pedido_status' => StatusPedidoEnum::PRONTO->value]);

        Livewire::test(AtenderMesa::class, ['sessao' => $sessao->id])
            ->set('aba', 'rodadas')
            ->assertSee('Servido na mesa')
            ->call('marcarEntregue', $rodada->id);

        $this->assertSame(StatusPedidoEnum::ENTREGUE->value, $rodada->fresh()->pedido_status);
    }

    public function test_mapa_avisa_rodada_que_ficou_pronta(): void
    {
        $this->actingAs($this->garcom);
        $sessao = $this->sessaoAberta();
        $rodada = app(AtendimentoMesaService::class)->rascunho($sessao, $this->garcom);
        $this->item($rodada);
        app(AtendimentoMesaService::class)->enviarRodada($rodada);

        $mapa = Livewire::test(MapaMesas::class);

        $rodada->fresh()->update(['pedido_status' => StatusPedidoEnum::PRONTO->value]);

        $mapa->call('verificarProntas')
            ->assertNotified('Pedido pronto!')
            ->assertDispatched('garcom-pedido-pronto');
    }

    public function test_pizza_meio_a_meio_sai_com_a_observacao_do_garcom(): void
    {
        $categoria = Categoria::create(['categoria_nome' => 'Pizzas', 'categoria_permite_sabores' => true, 'categoria_cardapio_garcom' => true]);
        $categoria->sincronizarQuantidadesSabores(2);
        [$calabresa, $mussarela] = collect(['Calabresa' => 50.0, 'Mussarela' => 60.0])
            ->map(fn (float $preco, string $nome) => Produto::create([
                'produto_descricao' => $nome,
                'produto_categoria_id' => $categoria->id,
                'produto_tipo' => ProdutoTipoEnum::PRODUZIDO->value,
                'produto_preco_venda' => $preco,
            ]))
            ->values()
            ->all();
        $rascunho = app(AtendimentoMesaService::class)->rascunho($this->sessaoAberta(), $this->garcom);

        Livewire::test(PedidoProdutoSelector::class, ['pedidoId' => $rascunho->id])
            ->call('selecionarProduto', $calabresa->id)
            ->call('setModoSabores', 2)
            ->call('toggleSabor', $calabresa->id)
            ->call('toggleSabor', $mussarela->id)
            ->set('saboresObservacao', 'Sem cebola')
            ->call('confirmarSabores')
            ->assertSet('saboresObservacao', '');

        $this->assertSame('Sem cebola', ItensPedido::sole()->item_pedido_observacao);
    }

    public function test_seletor_em_layout_desktop_entrega_os_itens_do_rascunho_ao_painel(): void
    {
        $this->actingAs($this->garcom);
        $rascunho = app(AtendimentoMesaService::class)->rascunho($this->sessaoAberta(), $this->garcom);
        $this->item($rascunho);

        Livewire::test(PedidoProdutoSelector::class, ['pedidoId' => $rascunho->id, 'layoutDesktop' => true])
            ->assertDispatched('itens-pedido-atualizados', fn (string $evento, array $params) => count($params['itens']) === 1
                && (float) $params['itens'][0]['valor'] === 50.0);

        Livewire::test(PedidoProdutoSelector::class, ['pedidoId' => $rascunho->id])
            ->assertNotDispatched('itens-pedido-atualizados');
    }

    public function test_carrinho_lateral_da_mesa_repassa_acoes_e_reinicia_apos_enviar(): void
    {
        $this->actingAs($this->garcom);
        $sessao = $this->sessaoAberta();

        $tela = Livewire::test(AtenderMesa::class, ['sessao' => $sessao->id]);
        $rascunho = Pedido::findOrFail($tela->get('rascunhoId'));
        $item = $this->item($rascunho);

        $tela->call('onItensAtualizados', [[
            'id' => $item->id, 'produto_id' => $item->item_pedido_produto_id, 'produto_nome' => 'Calabresa',
            'quantidade' => 1.0, 'valor' => 50.0, 'desconto' => 0.0,
        ]])
            ->assertSee('Rodada atual')
            ->assertSee('R$ 50,00')
            ->call('incrementarQtd', (string) $item->id)
            ->assertDispatched('pedido-incrementar-item', itemId: (string) $item->id)
            ->set('abaPainel', 'conta')
            ->call('enviarRodada')
            ->assertSet('abaPainel', 'rodada')
            ->assertSet('itensCarrinho', []);

        $this->assertSame(StatusPedidoEnum::ABERTO->value, $rascunho->fresh()->pedido_status);
    }
}

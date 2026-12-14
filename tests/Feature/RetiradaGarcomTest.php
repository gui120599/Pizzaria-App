<?php

namespace Tests\Feature;

use App\Enums\PedidoOrigemEnum;
use App\Enums\ProdutoTipoEnum;
use App\Enums\StatusPedidoEnum;
use App\Filament\Garcom\Pages\AtenderRetirada;
use App\Filament\Garcom\Pages\MapaMesas;
use App\Filament\Pages\PainelPedidos;
use App\Livewire\MesaStoneCobranca;
use App\Models\Categoria;
use App\Models\Cliente;
use App\Models\ItensPedido;
use App\Models\Maquininha;
use App\Models\OpcoesEntregas;
use App\Models\OpcoesPagamento;
use App\Models\Pedido;
use App\Models\Produto;
use App\Models\StonePedido;
use App\Models\User;
use App\Services\Garcom\AtendimentoMesaService;
use App\Services\Garcom\RetiradaService;
use Database\Seeders\PermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class RetiradaGarcomTest extends TestCase
{
    use RefreshDatabase;

    private RetiradaService $service;

    private User $garcom;

    private Produto $produto;

    private OpcoesEntregas $retirada;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('garcom'));

        $this->service = app(RetiradaService::class);
        $this->garcom = User::factory()->garcom()->create(['name_first' => 'Ana']);
        $this->produto = Produto::create([
            'produto_descricao' => 'Calabresa',
            'produto_categoria_id' => Categoria::create(['categoria_nome' => 'Pizzas'])->id,
            'produto_tipo' => ProdutoTipoEnum::PRODUZIDO->value,
            'produto_preco_venda' => 50.00,
        ]);
        OpcoesEntregas::create(['opcaoentrega_nome' => 'Delivery', 'opcaoentrega_valor_frete' => 8, 'opcaoentrega_min_valor_frete' => 0, 'opcaoentrega_requer_endereco' => true]);
        $this->retirada = OpcoesEntregas::create(['opcaoentrega_nome' => 'Retirada', 'opcaoentrega_valor_frete' => 0, 'opcaoentrega_min_valor_frete' => 0, 'opcaoentrega_requer_endereco' => false]);
    }

    private function item(Pedido $pedido, float $valor = 50.00): ItensPedido
    {
        return ItensPedido::create([
            'item_pedido_pedido_id' => $pedido->id,
            'item_pedido_produto_id' => $this->produto->id,
            'item_pedido_quantidade' => 1,
            'item_pedido_valor_unitario' => $valor,
            'item_pedido_valor' => $valor,
            'item_pedido_desconto' => 0,
            'item_pedido_valor_adicionais' => 0,
            'item_pedido_status' => 'INSERIDO',
        ]);
    }

    private function retiradaEnviada(int $itens = 1): Pedido
    {
        $rascunho = $this->service->rascunho($this->garcom);

        for ($i = 0; $i < $itens; $i++) {
            $this->item($rascunho);
        }

        $this->service->enviar($rascunho, 'João Silva', '(64) 99999-1234');

        return $rascunho->fresh();
    }

    public function test_cada_tela_monta_seu_rascunho_e_retoma_o_proprio_pelo_id(): void
    {
        $colega = User::factory()->garcom()->create(['name_first' => 'Bia']);

        $meu = $this->service->rascunho($this->garcom);

        $this->assertNotSame($meu->id, $this->service->rascunho($this->garcom)->id);
        $this->assertSame($meu->id, $this->service->rascunho($this->garcom, $meu->id)->id);
        $this->assertNotSame($meu->id, $this->service->rascunho($colega, $meu->id)->id);
        $this->assertNull($meu->pedido_sessao_mesa_id);
        $this->assertSame(PedidoOrigemEnum::GARCOM, $meu->pedido_origem);
    }

    public function test_mesmo_login_em_dois_aparelhos_envia_dois_pedidos_separados(): void
    {
        $this->actingAs($this->garcom);
        $outro = Produto::create([
            'produto_descricao' => 'Coca-Cola',
            'produto_categoria_id' => $this->produto->produto_categoria_id,
            'produto_tipo' => ProdutoTipoEnum::PRODUZIDO->value,
            'produto_preco_venda' => 12.00,
        ]);

        $aparelhoA = Livewire::test(AtenderRetirada::class)->set('nome', 'Maria')->set('celular', '(64) 98888-7777');
        $aparelhoB = Livewire::test(AtenderRetirada::class)->set('nome', 'Pedro')->set('celular', '(64) 97777-6666');
        $pedidoA = Pedido::findOrFail($aparelhoA->get('rascunhoId'));
        $pedidoB = Pedido::findOrFail($aparelhoB->get('rascunhoId'));
        $this->item($pedidoA);
        $this->item($pedidoB, 12.00)->update(['item_pedido_produto_id' => $outro->id]);

        $aparelhoA->call('enviar');
        $aparelhoB->call('enviar')->assertRedirect(AtenderRetirada::getUrl(['pedido' => $pedidoB->id]));

        $this->assertNotSame($pedidoA->id, $pedidoB->id);
        $this->assertSame('Maria', $pedidoA->fresh()->cliente->cliente_nome);
        $this->assertSame('Pedro', $pedidoB->fresh()->cliente->cliente_nome);
        $this->assertSame([$this->produto->id], $pedidoA->item_pedido_pedido_id()->pluck('item_pedido_produto_id')->all());
        $this->assertSame([$outro->id], $pedidoB->item_pedido_pedido_id()->pluck('item_pedido_produto_id')->all());
        $this->assertSame(StatusPedidoEnum::ABERTO->value, $pedidoB->fresh()->pedido_status);
    }

    public function test_tela_recarregada_volta_ao_rascunho_da_url(): void
    {
        $this->actingAs($this->garcom);
        $rascunho = $this->service->rascunho($this->garcom);

        Livewire::withQueryParams(['rascunho' => $rascunho->id])
            ->test(AtenderRetirada::class)
            ->assertSet('rascunhoId', $rascunho->id);
    }

    public function test_rascunho_de_outro_garcom_na_url_abre_um_novo(): void
    {
        $doColega = $this->service->rascunho(User::factory()->garcom()->create(['name_first' => 'Bia']));
        $this->actingAs($this->garcom);

        $tela = Livewire::withQueryParams(['rascunho' => $doColega->id])->test(AtenderRetirada::class);

        $this->assertNotSame($doColega->id, $tela->get('rascunhoId'));
        $this->assertSame($this->garcom->id, Pedido::findOrFail($tela->get('rascunhoId'))->pedido_usuario_garcom_id);
    }

    public function test_rascunho_id_da_tela_nao_aceita_troca_pelo_navegador(): void
    {
        $this->actingAs($this->garcom);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(AtenderRetirada::class)->set('rascunhoId', 999);
    }

    public function test_abrir_tela_descarta_so_rascunhos_vazios_de_turnos_anteriores(): void
    {
        $vazioAntigo = $this->service->rascunho($this->garcom);
        $comItemAntigo = $this->service->rascunho($this->garcom);
        $this->item($comItemAntigo);
        Pedido::whereKey([$vazioAntigo->id, $comItemAntigo->id])->update(['created_at' => now()->subDays(2)]);
        $vazioDoTurno = $this->service->rascunho($this->garcom);

        $this->service->rascunho($this->garcom);

        $this->assertSame(StatusPedidoEnum::CANCELADO->value, $vazioAntigo->fresh()->pedido_status);
        $this->assertSame(StatusPedidoEnum::INICIADO->value, $comItemAntigo->fresh()->pedido_status);
        $this->assertSame(StatusPedidoEnum::INICIADO->value, $vazioDoTurno->fresh()->pedido_status);
    }

    public function test_enviar_rascunho_descartado_avisa_em_vez_de_fingir_reenvio(): void
    {
        $rascunho = $this->service->rascunho($this->garcom);
        $this->item($rascunho);
        $rascunho->update(['pedido_status' => StatusPedidoEnum::CANCELADO->value]);

        $this->expectExceptionMessage('descartado');
        $this->service->enviar($rascunho, 'João Silva', '(64) 99999-1234');
    }

    public function test_aba_viagem_lista_so_os_meus_rascunhos_com_itens_para_continuar(): void
    {
        $comItem = $this->service->rascunho($this->garcom);
        $this->item($comItem, 42.00);
        $this->service->rascunho($this->garcom);
        $this->item($this->service->rascunho(User::factory()->garcom()->create(['name_first' => 'Bia'])), 99.00);
        $this->actingAs($this->garcom);

        $this->assertSame([$comItem->id], $this->service->rascunhosEmMontagem($this->garcom)->pluck('id')->all());

        Livewire::test(MapaMesas::class)
            ->set('tipo', 'RETIRADA')
            ->assertSee('Continuar montagem')
            ->assertSee('R$ 42,00')
            ->assertDontSee('R$ 99,00')
            ->assertSeeHtml(e(AtenderRetirada::getUrl(['rascunho' => $comItem->id])));
    }

    public function test_envio_exige_nome_e_celular(): void
    {
        $rascunho = $this->service->rascunho($this->garcom);
        $this->item($rascunho);

        foreach ([['', '64999991234'], ['João', '9999']] as [$nome, $celular]) {
            try {
                $this->service->enviar($rascunho, $nome, $celular);
                $this->fail('Envio sem nome/celular válido deveria ser recusado.');
            } catch (RuntimeException) {
            }
        }

        $this->assertSame(StatusPedidoEnum::INICIADO->value, $rascunho->fresh()->pedido_status);
    }

    public function test_envio_vincula_cliente_abre_o_pedido_e_reenvio_e_inofensivo(): void
    {
        $existente = Cliente::create(['cliente_nome' => 'João', 'cliente_celular' => '64999991234', 'cliente_tipo' => 'Física']);
        $rascunho = $this->service->rascunho($this->garcom);
        $this->item($rascunho, 50.00);
        $this->item($rascunho, 14.00);

        $this->assertTrue($this->service->enviar($rascunho, 'João Silva', '(64) 99999-1234'));
        $this->assertFalse($this->service->enviar($rascunho, 'João Silva', '(64) 99999-1234'));

        $pedido = $rascunho->fresh();
        $this->assertSame(StatusPedidoEnum::ABERTO->value, $pedido->pedido_status);
        $this->assertSame($existente->id, $pedido->pedido_cliente_id);
        $this->assertSame('João Silva', $existente->fresh()->cliente_nome);
        $this->assertSame($this->retirada->id, $pedido->pedido_opcaoentrega_id);
        $this->assertEquals(64.00, $pedido->pedido_valor_total);
        $this->assertFalse($pedido->exigeEntrega());
    }

    public function test_retirada_grava_pagamento_combinado_com_pix_ja_pago(): void
    {
        $this->actingAs($this->garcom);
        $pix = OpcoesPagamento::create(['opcaopag_nome' => 'PIX CNPJ', 'opcaopag_desc_nfe' => 'InstantPayment', 'opcaopag_pix_cnpj' => true, 'opcaopag_confirmavel_no_pedido' => true]);
        $dinheiro = OpcoesPagamento::create(['opcaopag_nome' => 'Dinheiro', 'opcaopag_desc_nfe' => 'cash']);
        $rascunho = $this->service->rascunho($this->garcom);
        $this->item($rascunho, 50.00);

        $this->service->enviar($rascunho, 'João Silva', '(64) 99999-1234', null, [
            ['opcaoPagamentoId' => $pix->id, 'valor' => '30,00', 'trocoPara' => null, 'pago' => true],
            ['opcaoPagamentoId' => $dinheiro->id, 'valor' => '20,00', 'trocoPara' => '50,00'],
        ]);

        [$linhaPix, $linhaDinheiro] = $rascunho->pagamentosCombinados()->orderBy('pg_pedido_ordem')->get()->all();
        $this->assertTrue($linhaPix->pg_pedido_pago);
        $this->assertSame($this->garcom->id, $linhaPix->pg_pedido_pago_usuario_id);
        $this->assertEquals(50.00, $linhaDinheiro->pg_pedido_valor_troco_para);

        Livewire::test(AtenderRetirada::class, ['pedido' => $rascunho->id])
            ->assertSee('Pagamento combinado')
            ->assertSeeHtml('">pago</span>');
    }

    public function test_retirada_sem_forma_escolhida_segue_sem_pagamento_e_soma_errada_e_recusada(): void
    {
        $dinheiro = OpcoesPagamento::create(['opcaopag_nome' => 'Dinheiro', 'opcaopag_desc_nfe' => 'cash']);
        $rascunho = $this->service->rascunho($this->garcom);
        $this->item($rascunho, 50.00);

        try {
            $this->service->enviar($rascunho, 'João Silva', '(64) 99999-1234', null, [
                ['opcaoPagamentoId' => $dinheiro->id, 'valor' => '40,00'],
            ]);
            $this->fail('Soma diferente do total deveria ser recusada.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('R$ 50,00', $e->getMessage());
        }

        // Linha do picker sem forma (valor já preenchido): paga no caixa.
        $this->assertTrue($this->service->enviar($rascunho, 'João Silva', '(64) 99999-1234', null, [
            ['opcaoPagamentoId' => null, 'valor' => '50,00'],
        ]));
        $this->assertSame(0, $rascunho->pagamentosCombinados()->count());
    }

    public function test_entregar_ao_cliente_e_finalizado_se_ja_pago(): void
    {
        $this->actingAs($this->garcom);
        $pedido = $this->retiradaEnviada();
        $pedido->update(['pedido_status' => StatusPedidoEnum::PRONTO->value]);

        Livewire::test(AtenderRetirada::class, ['pedido' => $pedido->id])
            ->assertSee('Cliente retirou o pedido')
            ->call('entregarAoCliente');
        $this->assertSame(StatusPedidoEnum::ENTREGUE->value, $pedido->fresh()->pedido_status);

        $paga = $this->retiradaEnviada();
        $paga->update(['pedido_status' => StatusPedidoEnum::PRONTO->value, 'pedido_datahora_finalizado' => now()]);
        $this->service->marcarEntregue($paga, $this->garcom);
        $this->assertSame(StatusPedidoEnum::FINALIZADO->value, $paga->fresh()->pedido_status);
    }

    public function test_cancelar_item_da_retirada_com_pin_de_gerente(): void
    {
        $gerente = User::factory()->gerente()->comPin('4321')->create(['name_first' => 'Gerente']);
        $pedido = $this->retiradaEnviada(itens: 2);

        app(AtendimentoMesaService::class)->cancelarItem(
            $pedido->item_pedido_pedido_id()->first(), $this->garcom, $gerente->id, '4321', 'Desistiu',
        );

        $this->assertEquals(50.00, $pedido->fresh()->pedido_valor_total);
    }

    public function test_retirada_nao_cai_em_comer_no_local_cadastrado_primeiro(): void
    {
        OpcoesEntregas::query()->forceDelete();
        $local = OpcoesEntregas::create(['opcaoentrega_nome' => 'Comer no Local', 'opcaoentrega_valor_frete' => 0, 'opcaoentrega_min_valor_frete' => 0, 'opcaoentrega_requer_endereco' => false]);
        $retirada = OpcoesEntregas::create(['opcaoentrega_nome' => 'Retirada na loja', 'opcaoentrega_valor_frete' => 0, 'opcaoentrega_min_valor_frete' => 0, 'opcaoentrega_requer_endereco' => false]);

        $this->assertSame($retirada->id, $this->retiradaEnviada()->pedido_opcaoentrega_id);

        // O garçom escolhe outra opção sem endereço; com endereço é recusada.
        $rascunho = $this->service->rascunho($this->garcom);
        $this->item($rascunho);
        $this->service->enviar($rascunho, 'Ana', '(64) 98888-0000', $local->id);
        $this->assertSame($local->id, $rascunho->fresh()->pedido_opcaoentrega_id);

        $delivery = OpcoesEntregas::create(['opcaoentrega_nome' => 'Delivery', 'opcaoentrega_valor_frete' => 8, 'opcaoentrega_min_valor_frete' => 0, 'opcaoentrega_requer_endereco' => true]);
        $rascunho = $this->service->rascunho($this->garcom);
        $this->item($rascunho);
        $this->expectExceptionMessage('opção de retirada');
        $this->service->enviar($rascunho, 'Ana', '(64) 98888-0000', $delivery->id);
    }

    public function test_tela_de_retirada_grava_a_opcao_escolhida(): void
    {
        $balcao = OpcoesEntregas::create(['opcaoentrega_nome' => 'Balcão', 'opcaoentrega_valor_frete' => 0, 'opcaoentrega_min_valor_frete' => 0, 'opcaoentrega_requer_endereco' => false]);
        $this->actingAs($this->garcom);

        $tela = Livewire::test(AtenderRetirada::class)
            ->assertSet('opcaoRetiradaId', $this->retirada->id)
            ->assertSee('Balcão')
            ->call('usarOpcaoRetirada', $balcao->id)
            ->set('celular', '(64) 98888-7777')
            ->set('nome', 'Maria');
        $rascunho = Pedido::findOrFail($tela->get('rascunhoId'));
        $this->item($rascunho);

        $tela->call('enviar');

        $this->assertSame($balcao->id, $rascunho->fresh()->pedido_opcaoentrega_id);
    }

    public function test_tela_nova_retirada_envia_e_vai_para_o_acompanhamento(): void
    {
        $this->actingAs($this->garcom);

        $tela = Livewire::test(AtenderRetirada::class)
            ->set('celular', '(64) 98888-7777')
            ->set('nome', 'Maria');
        $rascunho = Pedido::findOrFail($tela->get('rascunhoId'));
        $this->item($rascunho);

        $tela->call('enviar')->assertRedirect(AtenderRetirada::getUrl(['pedido' => $rascunho->id]));

        $this->assertSame(StatusPedidoEnum::ABERTO->value, $rascunho->fresh()->pedido_status);
        $this->assertSame('Maria', $rascunho->fresh()->cliente->cliente_nome);
    }

    public function test_aba_retiradas_lista_e_avisa_quando_fica_pronta(): void
    {
        $this->actingAs($this->garcom);
        $pedido = $this->retiradaEnviada();

        $mapa = Livewire::test(MapaMesas::class)
            ->set('tipo', 'RETIRADA')
            ->assertSee('João Silva')
            ->assertSee('Retirada ou entrega');

        $pedido->update(['pedido_status' => StatusPedidoEnum::PRONTO->value]);

        $mapa->call('verificarProntas')->assertNotified('Pedido pronto!');
    }

    public function test_cobranca_stone_da_retirada_envia_o_valor_do_pedido(): void
    {
        $this->actingAs($this->garcom);
        config([
            'services.stone.secret_key' => 'sk_test_abc',
            'services.stone.service_referer_name' => 'ref-123',
            'services.stone.base_url' => 'https://api.pagar.me/core/v5',
        ]);
        Http::preventStrayRequests();
        Http::fake(['api.pagar.me/*' => Http::response(['id' => 'or_ret', 'code' => 'RET1'], 200)]);
        OpcoesPagamento::create(['opcaopag_nome' => 'Cartão Stone', 'opcaopag_desc_nfe' => 'creditCard', 'opcaopag_tipo_taxa' => 'N/A', 'opcaopag_valor_percentual_taxa' => 0, 'opcaopag_stone_integrada' => true]);
        $maquininha = Maquininha::create(['nome' => 'Salão', 'operadora' => 'stone', 'maquininha_connect_ativo' => true, 'numero_serie' => '777']);
        $pedido = $this->retiradaEnviada();

        Livewire::test(MesaStoneCobranca::class, ['pedidoId' => $pedido->id])
            ->assertSet('totalAberto', 50.0)
            ->call('abrirModal')
            ->set('maquininhaId', $maquininha->id)
            ->call('enviarCobranca')
            ->assertSet('status', 'aguardando');

        $stonePedido = StonePedido::sole();
        $this->assertSame($pedido->id, $stonePedido->stp_pedido_id);
        $this->assertSame(50.0, (float) $stonePedido->stp_valor_solicitado);
    }

    public function test_retirada_enviada_entra_na_auto_impressao_da_cozinha(): void
    {
        $this->freezeTime();

        $this->seed(PermissionSeeder::class);
        $gerente = User::factory()->create(['name_first' => 'Gerente']);
        $gerente->assignRole('Gerente');
        $gerente->givePermissionTo(Permission::firstOrCreate(['name' => 'view_any:pedido', 'guard_name' => 'web']));
        $this->actingAs($gerente);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $painel = Livewire::test(PainelPedidos::class);
        Carbon::setTestNow(Carbon::now()->addSeconds(5));
        $pedido = $this->retiradaEnviada();

        $painel->call('atualizar')
            ->assertDispatched('imprimir-rodadas-mesa', urls: [$pedido->linkImpressao()]);

        Carbon::setTestNow();
    }

    public function test_garcom_da_cortesia_no_item_da_retirada_com_pin_de_gerente(): void
    {
        $this->actingAs($this->garcom);
        $pedido = $this->retiradaEnviada();
        $item = $pedido->item_pedido_pedido_id()->firstOrFail();
        $gerente = User::factory()->gerente()->comPin('1234')->create(['name_first' => 'Gil', 'name' => 'Gil']);

        Livewire::test(AtenderRetirada::class, ['pedido' => $pedido->id])
            ->callAction(TestAction::make('cortesiaItem')->arguments(['item' => $item->id]), ['motivo' => 'Aniversário', 'autorizador_id' => $gerente->id, 'pin' => '1234'])
            ->assertSee('CORTESIA');

        $this->assertTrue($item->fresh()->item_pedido_cortesia);
        $this->assertSame($gerente->id, $item->fresh()->item_pedido_cortesia_user_id);
        $this->assertEqualsWithDelta(0.0, (float) $pedido->fresh()->pedido_valor_total, 0.001);
    }

    public function test_celular_em_outro_formato_encontra_o_cliente_na_tela_e_no_envio(): void
    {
        $existente = Cliente::create(['cliente_nome' => 'João', 'cliente_celular' => '64999991234', 'cliente_tipo' => 'Física']);

        $this->actingAs($this->garcom);
        Livewire::test(AtenderRetirada::class)
            ->set('celular', '+55 64 99999-1234')
            ->assertSet('clienteId', $existente->id)
            ->assertSet('nome', 'João');

        $rascunho = $this->service->rascunho($this->garcom);
        $this->item($rascunho);

        $this->assertTrue($this->service->enviar($rascunho, 'João', '0 64 99999-1234'));
        $this->assertSame($existente->id, $rascunho->fresh()->pedido_cliente_id);
        $this->assertSame(1, Cliente::count());
    }
}

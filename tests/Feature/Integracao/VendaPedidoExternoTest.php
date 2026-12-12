<?php

namespace Tests\Feature\Integracao;

use App\Enums\MotivoCancelamentoEnum;
use App\Jobs\EmitirNfeAutomaticaJob;
use App\Models\Caixa;
use App\Models\CanalIntegracao;
use App\Models\MovimentacoesSessaoCaixa;
use App\Models\NfEmissao;
use App\Models\NfNumeracao;
use App\Models\OpcoesPagamento;
use App\Models\PagamentosVenda;
use App\Models\Pedido;
use App\Models\PedidoExterno;
use App\Models\Produto;
use App\Models\SessaoCaixa;
use App\Models\User;
use App\Models\Venda;
use App\Notifications\Integracao\VendaPedidoAppFalhouNotification;
use App\Observers\PedidoExternoStatusObserver;
use App\Services\Integracao\Pedidos\CriadorDePedidoExterno;
use App\Services\Integracao\Pedidos\StatusExternoPedido;
use App\Services\PedidoStatusService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Tests\Support\CenarioPedidoExterno;
use Tests\TestCase;

/**
 * D23 e D27: o status do contrato acompanha o pedido de app, e o "Retirado"
 * (ENTREGUE) cria e finaliza a venda com a forma do canal, sem NFC-e.
 */
class VendaPedidoExternoTest extends TestCase
{
    use CenarioPedidoExterno, RefreshDatabase;

    private Produto $calabresa;

    private OpcoesPagamento $formaDoCanal;

    private PedidoStatusService $status;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->admin()->create(['name_first' => 'Admin']));
        $this->formaDoCanal = OpcoesPagamento::create([
            'opcaopag_nome' => 'Online – AppX',
            'opcaopag_desc_nfe' => 'others',
            'opcaopag_tipo_taxa' => 'N/A',
            'opcaopag_envio_automatico_nfe' => false,
        ]);
        $this->canal = CanalIntegracao::factory()->create(['nome' => 'AppX', 'forma_pagamento_id' => $this->formaDoCanal->id]);
        $this->calabresa = $this->produto($this->categoria('Pizza Grande'), 'Calabresa', [
            'produto_preco_venda' => 50.00,
            'produto_controla_estoque' => true,
            'produto_saldo_estoque' => 10,
        ]);
        $this->publicar($this->calabresa, 50.00);
        $this->status = app(PedidoStatusService::class);
    }

    /** Duas calabresas a R$ 72,40 com R$ 10,00 de desconto: total R$ 134,80. */
    private function pedidoDoApp(string $idExterno = 'APPX-1'): Pedido
    {
        $dados = $this->pedido([$this->item($this->calabresa, 72.40, quantidade: 2)], subtotal: 144.80, desconto: 10.00, taxaEntrega: 6.00);
        $dados['id_externo'] = $idExterno;

        return app(CriadorDePedidoExterno::class)->criar($this->canal->refresh(), $dados)->pedido;
    }

    /** Pedido do app levado de INICIADO até o "Retirado" pelo PedidoStatusService. */
    private function retirar(Pedido $pedido): Pedido
    {
        $this->status->confirmar($pedido);
        $this->status->aceitar($pedido);
        $this->status->avancar($pedido->refresh());
        $this->status->marcarEntregue($pedido->refresh());

        return $pedido->refresh();
    }

    private function abrirSessao(): SessaoCaixa
    {
        return SessaoCaixa::create([
            'sessaocaixa_caixa_id' => Caixa::create(['caixa_nome' => 'Caixa '.fake()->unique()->numberBetween(1, 999)])->id,
            'sessaocaixa_status' => 'ABERTA',
            'sessaocaixa_data_hora_abertura' => now(),
            'sessaocaixa_saldo_inicial' => 0,
            'sessaocaixa_saldo_final' => 0,
            'sessaocaixa_user_id' => User::factory()->create(['name_first' => 'Caixa'])->id,
        ]);
    }

    private function statusExterno(Pedido $pedido): string
    {
        return PedidoExterno::where('pedido_id', $pedido->id)->value('status_externo');
    }

    public function test_retirado_com_uma_sessao_aberta_finaliza_a_venda_na_sessao_com_a_forma_do_canal_e_sem_nfce(): void
    {
        Bus::fake([EmitirNfeAutomaticaJob::class]);
        $sessao = $this->abrirSessao();
        $outraVenda = Venda::create(['venda_status' => 'FINALIZADA', 'venda_datahora_finalizada' => now()->subDay()]);
        $numeracao = NfNumeracao::create(['emitente_cnpj' => '11222333000181', 'ambiente' => 'homologacao', 'modelo' => 65, 'serie' => 1, 'ultimo_numero' => 0]);
        NfEmissao::create(['venda_id' => $outraVenda->id, 'numeracao_id' => $numeracao->id, 'modelo' => 65, 'serie' => 1, 'numero' => 1, 'status' => NfEmissao::STATUS_AUTORIZADA, 'decisao_envio' => NfEmissao::DECISAO_AUTOMATICA]);

        $pedido = $this->retirar($this->pedidoDoApp());

        $this->assertSame('FINALIZADO', $pedido->pedido_status);
        $venda = Venda::findOrFail($pedido->pedido_venda_id);
        $this->assertSame('FINALIZADA', $venda->venda_status);
        $this->assertSame($sessao->id, $venda->venda_sessao_caixa_id);
        $this->assertSame('134.80', number_format((float) $venda->venda_valor_total, 2, '.', ''));

        $pagamentos = PagamentosVenda::where('pg_venda_venda_id', $venda->id)->get();
        $this->assertCount(1, $pagamentos);
        $this->assertSame($this->formaDoCanal->id, $pagamentos->first()->pg_venda_opcaopagamento_id);
        $this->assertEqualsWithDelta(134.80, (float) $pagamentos->first()->pg_venda_valor_pagamento, 0.001);
        $this->assertTrue(MovimentacoesSessaoCaixa::where('mov_venda_id', $venda->id)->where('mov_sessaocaixa_id', $sessao->id)->exists());

        $this->assertFalse(NfEmissao::where('venda_id', $venda->id)->exists());
        $this->assertFalse(Venda::situacaoNfe('pendente')->whereKey($venda->id)->exists());
        $this->assertSame(0, Venda::situacaoNfe('pendente')->count());
        Bus::assertNotDispatched(EmitirNfeAutomaticaJob::class);

        $this->assertSame(StatusExternoPedido::CONCLUIDO, $this->statusExterno($pedido));
    }

    public function test_retirado_sem_sessao_aberta_cria_venda_orfa(): void
    {
        $pedido = $this->retirar($this->pedidoDoApp());

        $this->assertSame('FINALIZADO', $pedido->pedido_status);
        $venda = Venda::findOrFail($pedido->pedido_venda_id);
        $this->assertSame('FINALIZADA', $venda->venda_status);
        $this->assertNull($venda->venda_sessao_caixa_id);
    }

    public function test_canal_sem_forma_deixa_o_pedido_retirado_e_o_comando_conclui_depois_de_configurar(): void
    {
        $this->canal->update(['forma_pagamento_id' => null]);
        $this->abrirSessao();

        $pedido = $this->retirar($this->pedidoDoApp());

        $this->assertSame('ENTREGUE', $pedido->pedido_status);
        $this->assertNull($pedido->pedido_venda_id);
        $this->assertSame(0, Venda::count(), 'A tentativa sem forma não deixa venda pela metade.');
        $this->assertSame(StatusExternoPedido::RETIRADO, $this->statusExterno($pedido));

        $this->artisan('integracao:finalizar-pedidos')
            ->expectsOutputToContain('Vendas concluídas: 0. Falharam: 1.')
            ->expectsOutputToContain('não tem forma de pagamento')
            ->assertFailed();

        $this->canal->update(['forma_pagamento_id' => $this->formaDoCanal->id]);

        $this->artisan('integracao:finalizar-pedidos')
            ->expectsOutputToContain('Vendas concluídas: 1. Falharam: 0.')
            ->assertSuccessful();

        $pedido->refresh();
        $this->assertSame('FINALIZADO', $pedido->pedido_status);
        $this->assertSame(1, Venda::count());
        $this->assertSame(StatusExternoPedido::CONCLUIDO, $this->statusExterno($pedido));
    }

    public function test_venda_que_falha_no_retirado_avisa_os_gestores_uma_vez_so(): void
    {
        Notification::fake();
        $gerente = User::factory()->gerente()->create(['name_first' => 'Gerente']);
        $atendente = User::factory()->create(['name_first' => 'Atendente']);
        $this->canal->update(['forma_pagamento_id' => null]);

        $pedido = $this->retirar($this->pedidoDoApp());

        $this->assertSame('ENTREGUE', $pedido->pedido_status);
        Notification::assertSentToTimes($gerente, VendaPedidoAppFalhouNotification::class, 1);
        Notification::assertSentTo($gerente, function (VendaPedidoAppFalhouNotification $aviso) use ($pedido, $gerente): bool {
            $corpo = $aviso->toDatabase($gerente)['body'];

            return $aviso->pedido->is($pedido)
                && str_starts_with($corpo, "Pedido #{$pedido->id} do app AppX retirado sem venda: O canal AppX não tem forma de pagamento configurada")
                && str_ends_with($corpo, 'Configure e rode integracao:finalizar-pedidos ou aguarde a nova tentativa.');
        });
        Notification::assertNotSentTo($atendente, VendaPedidoAppFalhouNotification::class);

        $this->artisan('integracao:finalizar-pedidos')->assertFailed();
        $this->assertFalse(PedidoExternoStatusObserver::avisarVendaNaoCriada($pedido->refresh(), 'Nova tentativa.'));
        Notification::assertSentToTimes($gerente, VendaPedidoAppFalhouNotification::class, 1);
    }

    public function test_venda_criada_no_retirado_nao_avisa_ninguem(): void
    {
        Notification::fake();
        User::factory()->gerente()->create(['name_first' => 'Gerente']);

        $this->assertSame('FINALIZADO', $this->retirar($this->pedidoDoApp())->pedido_status);

        Notification::assertNotSentTo(User::all(), VendaPedidoAppFalhouNotification::class);
    }

    public function test_nova_tentativa_da_venda_e_agendada_a_cada_cinco_minutos(): void
    {
        $eventos = collect(app(Schedule::class)->events())->filter(fn ($evento): bool => str_contains((string) $evento->command, 'integracao:finalizar-pedidos'));

        $this->assertCount(1, $eventos);
        $this->assertSame('*/5 * * * *', $eventos->first()->expression);
        $this->assertTrue($eventos->first()->withoutOverlapping);
        $this->assertTrue($eventos->first()->onOneServer);
    }

    public function test_estoque_baixa_uma_vez_so_no_preparo(): void
    {
        $pedido = $this->pedidoDoApp();
        $this->status->confirmar($pedido);
        $this->status->aceitar($pedido);
        $this->assertEqualsWithDelta(8.0, (float) $this->calabresa->refresh()->produto_saldo_estoque, 0.001);

        $this->status->avancar($pedido->refresh());
        $this->status->marcarEntregue($pedido->refresh());

        $this->assertSame('FINALIZADO', $pedido->refresh()->pedido_status);
        $this->assertEqualsWithDelta(8.0, (float) $this->calabresa->refresh()->produto_saldo_estoque, 0.001);
    }

    public function test_status_externo_acompanha_as_transicoes(): void
    {
        $this->canal->update(['forma_pagamento_id' => null]);
        $pedido = $this->pedidoDoApp();
        $this->assertSame(StatusExternoPedido::AGUARDANDO_ACEITE, $this->statusExterno($pedido));

        $this->status->confirmar($pedido);
        $this->assertSame(StatusExternoPedido::ACEITO, $this->statusExterno($pedido));

        $this->status->aceitar($pedido->refresh());
        $this->assertSame(StatusExternoPedido::EM_PREPARO, $this->statusExterno($pedido));

        $this->status->avancar($pedido->refresh());
        $this->assertSame(StatusExternoPedido::PRONTO, $this->statusExterno($pedido));

        $this->status->marcarEntregue($pedido->refresh());
        $this->assertSame(StatusExternoPedido::RETIRADO, $this->statusExterno($pedido));

        $this->canal->update(['forma_pagamento_id' => $this->formaDoCanal->id]);
        $this->artisan('integracao:finalizar-pedidos')->assertSuccessful();
        $this->assertSame(StatusExternoPedido::CONCLUIDO, $this->statusExterno($pedido));

        $recusado = $this->pedidoDoApp('APPX-2');
        $this->status->rejeitar($recusado, null, MotivoCancelamentoEnum::CLIENTE_DESISTIU);
        $this->assertSame(StatusExternoPedido::RECUSADO, $this->statusExterno($recusado));

        $cancelado = $this->pedidoDoApp('APPX-3');
        $this->status->confirmar($cancelado);
        $this->status->cancelar($cancelado->refresh(), null, MotivoCancelamentoEnum::CLIENTE_DESISTIU);
        $this->assertSame(StatusExternoPedido::CANCELADO, $this->statusExterno($cancelado));

        $this->canal->update(['forma_pagamento_id' => null]);
        $retiradoPorEngano = $this->retirar($this->pedidoDoApp('APPX-4'));
        $this->status->cancelarEntregue($retiradoPorEngano, null, MotivoCancelamentoEnum::CLIENTE_DESISTIU);
        $this->assertSame(StatusExternoPedido::CANCELADO, $this->statusExterno($retiradoPorEngano), 'cancelarEntregue grava com updateQuietly.');
    }
}

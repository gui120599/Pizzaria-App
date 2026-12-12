<?php

namespace Tests\Feature;

use App\Enums\MotivoCancelamentoEnum;
use App\Enums\PedidoOrigemEnum;
use App\Enums\StatusPedidoEnum;
use App\Filament\Pages\PainelPedidos;
use App\Models\CanalIntegracao;
use App\Models\OpcoesPagamento;
use App\Models\Pedido;
use App\Models\PedidoExterno;
use App\Models\Produto;
use App\Models\User;
use App\Models\Venda;
use App\Services\Integracao\Pedidos\CancelamentoPedidoExterno;
use App\Services\Integracao\Pedidos\CriadorDePedidoExterno;
use App\Services\Integracao\Pedidos\StatusExternoPedido;
use App\Services\PedidoStatusService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\Support\CenarioPedidoExterno;
use Tests\TestCase;

/**
 * D22 e D29 no Painel de Pedidos: o pedido de app de delivery entra na fila
 * "Novos", é aceito com tempo estimado, recusado com motivo e "Retirado" (que
 * cria a venda), mostra canal, "Pago no app", TESTE e alertas no card, e toca
 * o beep a cada poll enquanto espera aceite além do limite do canal.
 */
class PainelPedidosAppParceiroTest extends TestCase
{
    use CenarioPedidoExterno, RefreshDatabase;

    private Produto $calabresa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        Carbon::setTestNow('2026-09-30 20:00:00');

        $formaDoCanal = OpcoesPagamento::create([
            'opcaopag_nome' => 'Online – AppX',
            'opcaopag_desc_nfe' => 'others',
            'opcaopag_tipo_taxa' => 'N/A',
            'opcaopag_envio_automatico_nfe' => false,
        ]);
        $this->canal = CanalIntegracao::factory()->create([
            'nome' => 'AppX',
            'forma_pagamento_id' => $formaDoCanal->id,
            'tempo_preparo_minutos' => 35,
            'minutos_alerta_aceite' => 5,
        ]);
        $this->calabresa = $this->produto($this->categoria('Pizza Grande'), 'Calabresa');
        $this->publicar($this->calabresa, 50.00);

        $this->actingAs($this->gerente());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function gerente(): User
    {
        $user = User::factory()->create(['name_first' => 'Gerente']);
        $user->assignRole('Gerente');
        $user->givePermissionTo(Permission::firstOrCreate(['name' => 'view_any:pedido', 'guard_name' => 'web']));

        return $user;
    }

    private function pedidoDoApp(string $idExterno = 'APPX-1'): Pedido
    {
        $dados = $this->pedido([$this->item($this->calabresa, 50.00)], subtotal: 50.00);
        $dados['id_externo'] = $idExterno;

        return app(CriadorDePedidoExterno::class)->criar($this->canal->refresh(), $dados)->pedido;
    }

    private function externo(Pedido $pedido): PedidoExterno
    {
        return PedidoExterno::where('pedido_id', $pedido->id)->firstOrFail();
    }

    public function test_pedido_do_app_aparece_em_novos_e_conta_na_fila_de_entrada(): void
    {
        $pedido = $this->pedidoDoApp();

        $componente = Livewire::test(PainelPedidos::class);

        $this->assertSame([$pedido->id], $componente->get('colunas')['INICIADO']->pluck('id')->all());
        $this->assertSame(1, $componente->get('contagemEntrada'));
        $componente->assertSee("mountAction('aceitarDoApp', { pedido: {$pedido->id} })", escape: false);
    }

    public function test_aceitar_sugere_o_tempo_do_canal_grava_o_informado_e_vai_para_aberto(): void
    {
        $pedido = $this->pedidoDoApp();

        Livewire::test(PainelPedidos::class)
            ->mountAction('aceitarDoApp', ['pedido' => $pedido->id])
            ->assertActionDataSet(['tempo_estimado' => 35])
            ->setActionData(['tempo_estimado' => 50])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified();

        $this->assertSame(StatusPedidoEnum::ABERTO->value, $pedido->refresh()->pedido_status);
        $this->assertSame(50, $this->externo($pedido)->tempo_estimado_minutos);
        $this->assertSame(StatusExternoPedido::ACEITO, $this->externo($pedido)->status_externo);
    }

    public function test_aceitar_recusa_tempo_fora_da_faixa(): void
    {
        $pedido = $this->pedidoDoApp();

        Livewire::test(PainelPedidos::class)
            ->callAction('aceitarDoApp', data: ['tempo_estimado' => 3], arguments: ['pedido' => $pedido->id])
            ->assertHasActionErrors(['tempo_estimado' => 'min']);

        $this->assertSame(StatusPedidoEnum::INICIADO->value, $pedido->refresh()->pedido_status);
        $this->assertNull($this->externo($pedido)->tempo_estimado_minutos);
    }

    public function test_aceitar_pedido_ja_recusado_nao_grava_o_tempo(): void
    {
        $pedido = $this->pedidoDoApp();
        $componente = Livewire::test(PainelPedidos::class)
            ->mountAction('aceitarDoApp', ['pedido' => $pedido->id]);

        app(PedidoStatusService::class)->rejeitar($pedido, null, MotivoCancelamentoEnum::CLIENTE_DESISTIU);

        $componente->setActionData(['tempo_estimado' => 50])->callMountedAction();

        $this->assertSame(StatusPedidoEnum::CANCELADO->value, $pedido->refresh()->pedido_status);
        $this->assertNull($this->externo($pedido)->tempo_estimado_minutos);
    }

    public function test_recusar_exige_motivo_e_cancela_como_recusado(): void
    {
        $pedido = $this->pedidoDoApp();

        Livewire::test(PainelPedidos::class)
            ->assertSee('Recusar pedido')
            ->mountAction('rejeitar', ['pedido' => $pedido->id])
            ->assertMountedActionModalSee('Recusar pedido #'.$pedido->id.' (AppX)')
            ->setActionData(['motivo' => null])
            ->callMountedAction()
            ->assertHasActionErrors(['motivo' => 'required']);

        $this->assertSame(StatusPedidoEnum::INICIADO->value, $pedido->refresh()->pedido_status);

        Livewire::test(PainelPedidos::class)
            ->callAction('rejeitar', data: ['motivo' => 'produto_indisponivel'], arguments: ['pedido' => $pedido->id])
            ->assertHasNoActionErrors();

        $pedido->refresh();
        $this->assertSame(StatusPedidoEnum::CANCELADO->value, $pedido->pedido_status);
        $this->assertSame('produto_indisponivel', $pedido->pedido_motivo_cancelamento->value);
        $this->assertSame(StatusExternoPedido::RECUSADO, $this->externo($pedido)->status_externo);
    }

    public function test_retirado_leva_a_entregue_e_a_venda_finaliza_o_pedido(): void
    {
        $pedido = $this->pedidoDoApp();
        $status = app(PedidoStatusService::class);
        $status->confirmar($pedido);
        $status->aceitar($pedido->refresh());
        $status->avancar($pedido->refresh());

        $componente = Livewire::test(PainelPedidos::class);
        $card = $componente->get('colunas')['PRONTO']->firstWhere('id', $pedido->id);

        $this->assertSame('avancar', $componente->instance()->acaoPrimaria($card));
        $this->assertSame('Retirado', $componente->instance()->rotuloPrimario($card));

        $componente->callAction('avancar', arguments: ['pedido' => $pedido->id])->assertNotified();

        $pedido->refresh();
        $this->assertSame(StatusPedidoEnum::FINALIZADO->value, $pedido->pedido_status);
        $this->assertSame('FINALIZADA', Venda::findOrFail($pedido->pedido_venda_id)->venda_status);
    }

    public function test_card_mostra_canal_pago_no_app_teste_e_alertas(): void
    {
        $this->canal->update(['modo_teste' => true]);
        $pedido = $this->pedidoDoApp();
        $this->externo($pedido)->update(['alertas' => [
            ['tipo' => 'divergencia_preco', 'mensagem' => 'Calabresa: preço enviado R$ 50,00, preço do canal R$ 55,00.', 'item' => 0],
            ['tipo' => CancelamentoPedidoExterno::ALERTA_CANCELAMENTO_SOLICITADO, 'mensagem' => 'O app pediu o cancelamento depois do início do preparo.'],
        ]]);

        Livewire::test(PainelPedidos::class)
            ->assertSeeInOrder(['#'.$pedido->id, 'AppX', 'TESTE'])
            ->assertSee('Pago no app')
            ->assertSee('Preço diferente do canal')
            ->assertSee('O app pediu cancelamento')
            ->assertSee('Aceitar')
            ->assertDontSee('Tempo estimado:');
    }

    public function test_card_mostra_o_tempo_estimado_depois_do_aceite_e_pedido_comum_nao_tem_selos_do_app(): void
    {
        $pedido = $this->pedidoDoApp();
        Livewire::test(PainelPedidos::class)
            ->callAction('aceitarDoApp', data: ['tempo_estimado' => 45], arguments: ['pedido' => $pedido->id]);

        Livewire::test(PainelPedidos::class)
            ->assertSee('Tempo estimado: 45 min')
            ->assertDontSee('TESTE');

        $pedido->forceFill(['pedido_origem' => PedidoOrigemEnum::CARDAPIO])->save();

        Livewire::test(PainelPedidos::class)
            ->assertDontSee('Pago no app')
            ->assertDontSee('Tempo estimado:');
    }

    public function test_card_do_app_mostra_entrega_pelo_app_sem_s_ope_nem_link_de_acompanhamento(): void
    {
        $this->pedidoDoApp();

        Livewire::test(PainelPedidos::class)
            ->assertSee('Entrega pelo app')
            ->assertDontSee('S/OPE')
            ->assertDontSee('Copiar link de acompanhamento');
    }

    public function test_card_de_pedido_comum_continua_com_link_de_acompanhamento(): void
    {
        $this->pedidoDoApp()->forceFill(['pedido_origem' => PedidoOrigemEnum::CARDAPIO])->save();

        Livewire::test(PainelPedidos::class)
            ->assertSee('Copiar link de acompanhamento')
            ->assertDontSee('Entrega pelo app');
    }

    public function test_comanda_impressa_do_app_mostra_entrega_pelo_app_e_o_canal_sem_endereco(): void
    {
        $this->withoutVite();
        $pedido = $this->pedidoDoApp();

        $this->get($pedido->linkImpressao())
            ->assertOk()
            ->assertSee('Entrega pelo app (AppX)')
            ->assertSee('(64) 99999-0000')
            ->assertDontSee('S/OPE')
            ->assertDontSee('Entregar em:');
    }

    public function test_beep_repete_a_cada_poll_so_depois_do_limite_de_aceite_do_canal(): void
    {
        $this->pedidoDoApp();
        $componente = Livewire::test(PainelPedidos::class);

        Carbon::setTestNow('2026-09-30 20:05:00');
        $componente->call('atualizar')->assertNotDispatched('novo-pedido');

        Carbon::setTestNow('2026-09-30 20:06:00');
        $componente->call('atualizar')->assertDispatched('novo-pedido');
        $componente->call('atualizar')->assertDispatched('novo-pedido');
    }

    public function test_beep_para_quando_o_pedido_e_aceito_e_ignora_pedido_do_cardapio(): void
    {
        $pedido = $this->pedidoDoApp();
        Pedido::create([
            'pedido_status' => StatusPedidoEnum::INICIADO->value,
            'pedido_origem' => PedidoOrigemEnum::CARDAPIO,
            'pedido_datahora_abertura' => Carbon::now(),
        ]);
        $componente = Livewire::test(PainelPedidos::class);

        Carbon::setTestNow('2026-09-30 20:30:00');
        app(PedidoStatusService::class)->confirmar($pedido);

        $componente->call('atualizar')->assertNotDispatched('novo-pedido');
    }
}

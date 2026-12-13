<?php

namespace Tests\Feature\Integracao;

use App\Enums\Comportamento;
use App\Enums\ModoRepasseApp;
use App\Enums\PedidoOrigemEnum;
use App\Enums\Periodicidade;
use App\Enums\SituacaoItemRepasse;
use App\Enums\StatusPedidoEnum;
use App\Enums\StatusRepasseApp;
use App\Exceptions\PedidoForaDoRepasseException;
use App\Models\CanalIntegracao;
use App\Models\ContaFinanceira;
use App\Models\IntegracaoRepasse;
use App\Models\IntegracaoRepasseItem;
use App\Models\OpcoesPagamento;
use App\Models\Pedido;
use App\Models\PedidoExterno;
use App\Models\PlanoDespesa;
use App\Models\User;
use App\Models\Venda;
use App\Services\Integracao\Pedidos\CriadorDePedidoExterno;
use App\Services\Integracao\Pedidos\StatusExternoPedido;
use App\Services\Integracao\Repasses\PrevisaoRepasse;
use App\Services\PedidoStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CenarioPedidoExterno;
use Tests\TestCase;

/**
 * Fase 5A, D56 e D57: condições comerciais do canal, previsão do repasse de
 * cada pedido de app concluído e as tabelas dos repasses.
 */
class PrevisaoRepasseTest extends TestCase
{
    use CenarioPedidoExterno, RefreshDatabase;

    private PrevisaoRepasse $previsao;

    protected function setUp(): void
    {
        parent::setUp();

        $this->canal = CanalIntegracao::factory()->create(['nome' => 'AppX']);
        $this->previsao = app(PrevisaoRepasse::class);
    }

    /**
     * Pedido de app retirado no ERP, sem venda (cai no subtotal − desconto),
     * recebido em `$criadoEm`.
     *
     * @param  array<string, mixed>  $atributos
     */
    private function pedidoRetirado(array $atributos = [], string $criadoEm = '2026-12-07 20:00:00', ?Venda $venda = null): PedidoExterno
    {
        $pedido = Pedido::create([
            'pedido_status' => StatusPedidoEnum::ENTREGUE->value,
            'pedido_origem' => PedidoOrigemEnum::APP_PARCEIRO,
            'pedido_venda_id' => $venda?->id,
        ]);

        return PedidoExterno::factory()->doCanal($this->canal)->doPedido($pedido)->create(array_merge([
            'status_externo' => StatusExternoPedido::RETIRADO,
            'valor_subtotal' => 100.00,
            'valor_desconto' => 0,
            'created_at' => $criadoEm,
        ], $atributos));
    }

    /** @param  array<string, mixed>  $condicoes */
    private function condicoes(array $condicoes): void
    {
        $this->canal->update($condicoes);
    }

    public function test_pedido_retirado_pelo_fluxo_real_preve_a_comissao_sobre_o_total_da_venda(): void
    {
        $this->actingAs(User::factory()->admin()->create(['name_first' => 'Admin']));
        $forma = OpcoesPagamento::create([
            'opcaopag_nome' => 'Online – AppX',
            'opcaopag_desc_nfe' => 'others',
            'opcaopag_tipo_taxa' => 'N/A',
            'opcaopag_envio_automatico_nfe' => false,
        ]);
        $this->condicoes(['forma_pagamento_id' => $forma->id, 'comissao_percentual' => 12]);
        $calabresa = $this->produto($this->categoria('Pizza Grande'), 'Calabresa');
        $this->publicar($calabresa, 72.40);
        $dados = $this->pedido([$this->item($calabresa, 72.40, quantidade: 2)], subtotal: 144.80, desconto: 10.00, taxaEntrega: 6.00);
        $pedido = app(CriadorDePedidoExterno::class)->criar($this->canal->refresh(), $dados)->pedido;
        $status = app(PedidoStatusService::class);
        $status->confirmar($pedido);
        $status->aceitar($pedido);
        $status->avancar($pedido->refresh());
        $status->marcarEntregue($pedido->refresh());
        $this->assertNotNull($pedido->refresh()->pedido_venda_id);

        $previsao = $this->previsao->prever($pedido->pedidoExterno);

        $this->assertSame(134.80, $previsao->valorVenda);
        $this->assertSame(16.18, $previsao->comissao);
        $this->assertSame(0.0, $previsao->taxaFixa);
        $this->assertSame(118.62, $previsao->liquido);
    }

    public function test_valor_da_venda_vem_da_venda_do_pedido_e_nao_dos_valores_do_app(): void
    {
        $venda = Venda::create(['venda_status' => 'FINALIZADA', 'venda_valor_total' => 90.00]);
        $pedidoExterno = $this->pedidoRetirado(['valor_subtotal' => 100.00], venda: $venda);

        $this->assertSame(90.0, $this->previsao->prever($pedidoExterno)->valorVenda);
    }

    public function test_sem_venda_o_valor_e_o_subtotal_menos_o_desconto_sem_a_taxa_de_entrega(): void
    {
        $pedidoExterno = $this->pedidoRetirado(['valor_subtotal' => 100.00, 'valor_desconto' => 15.00, 'taxa_entrega_app' => 7.00]);

        $this->assertSame(85.0, $this->previsao->prever($pedidoExterno)->valorVenda);
    }

    public function test_so_taxa_fixa_desconta_a_taxa_sem_comissao(): void
    {
        $this->condicoes(['taxa_fixa_pedido' => 1.99]);

        $previsao = $this->previsao->prever($this->pedidoRetirado());

        $this->assertSame(0.0, $previsao->comissao);
        $this->assertSame(1.99, $previsao->taxaFixa);
        $this->assertSame(98.01, $previsao->liquido);
    }

    public function test_comissao_e_taxa_fixa_juntas_com_meio_centavo_arredondado_para_cima(): void
    {
        $this->condicoes(['comissao_percentual' => 10, 'taxa_fixa_pedido' => 0.50]);

        $previsao = $this->previsao->prever($this->pedidoRetirado(['valor_subtotal' => 10.05]));

        $this->assertSame(1.01, $previsao->comissao);
        $this->assertSame(0.5, $previsao->taxaFixa);
        $this->assertSame(8.54, $previsao->liquido);
    }

    public function test_canal_sem_condicoes_preve_o_liquido_igual_a_venda_e_sem_data(): void
    {
        $previsao = $this->previsao->prever($this->pedidoRetirado());

        $this->assertSame(0.0, $previsao->comissao);
        $this->assertSame(0.0, $previsao->taxaFixa);
        $this->assertSame(100.0, $previsao->liquido);
        $this->assertNull($previsao->dataPrevista);
    }

    /**
     * 07/12/2026 é segunda; 09/12/2026 é quarta (dia 3).
     *
     * @return array<string, array{?int, ?int, string, string}>
     */
    public static function datasDeRepasse(): array
    {
        return [
            'prazo em dias, pedido à noite' => [30, null, '2026-12-09 23:30:00', '2027-01-08'],
            'prazo zero, no mesmo dia' => [0, null, '2026-12-09 12:00:00', '2026-12-09'],
            'dia da semana: pedido na segunda, paga na quarta' => [null, 3, '2026-12-07 20:00:00', '2026-12-09'],
            'dia da semana: pedido na própria quarta vai para a seguinte' => [null, 3, '2026-12-09 20:00:00', '2026-12-16'],
            'os dois: prazo leva à segunda, paga na quarta seguinte' => [7, 3, '2026-12-07 20:00:00', '2026-12-16'],
            'os dois: prazo cai na própria quarta' => [7, 3, '2026-12-09 20:00:00', '2026-12-16'],
            'os dois com prazo zero: estritamente depois' => [0, 3, '2026-12-09 20:00:00', '2026-12-16'],
        ];
    }

    #[DataProvider('datasDeRepasse')]
    public function test_data_prevista_pelo_prazo_e_pelo_dia_da_semana(?int $prazoDias, ?int $diaSemana, string $criadoEm, string $esperada): void
    {
        $this->condicoes(['repasse_prazo_dias' => $prazoDias, 'repasse_dia_semana' => $diaSemana]);

        $previsao = $this->previsao->prever($this->pedidoRetirado(criadoEm: $criadoEm));

        $this->assertSame($esperada, $previsao->dataPrevista?->toDateString());
    }

    public function test_pedido_concluido_tambem_entra_no_repasse(): void
    {
        $pedidoExterno = $this->pedidoRetirado(['status_externo' => StatusExternoPedido::CONCLUIDO]);

        $this->assertSame(100.0, $this->previsao->prever($pedidoExterno)->valorVenda);
    }

    public function test_pedido_de_teste_fica_fora_do_repasse(): void
    {
        $pedidoExterno = PedidoExterno::factory()->doCanal($this->canal)->deTeste()->create(['status_externo' => StatusExternoPedido::RETIRADO]);

        $this->expectException(PedidoForaDoRepasseException::class);
        $this->expectExceptionMessage('é de teste');

        $this->previsao->prever($pedidoExterno);
    }

    /** @return array<string, array{string}> */
    public static function statusForaDoRepasse(): array
    {
        return [
            'recusado' => [StatusExternoPedido::RECUSADO],
            'cancelado' => [StatusExternoPedido::CANCELADO],
            'ainda em preparo' => [StatusExternoPedido::EM_PREPARO],
        ];
    }

    #[DataProvider('statusForaDoRepasse')]
    public function test_pedido_recusado_cancelado_ou_em_andamento_fica_fora_do_repasse(string $status): void
    {
        $pedidoExterno = $this->pedidoRetirado(['status_externo' => $status]);

        $this->expectException(PedidoForaDoRepasseException::class);
        $this->expectExceptionMessage('só pedido retirado ou concluído entra em repasse');

        $this->previsao->prever($pedidoExterno);
    }

    public function test_previsao_de_varios_pedidos_soma_os_que_entram_e_conta_os_ignorados(): void
    {
        $this->condicoes(['comissao_percentual' => 12, 'taxa_fixa_pedido' => 1.00]);
        $primeiro = $this->pedidoRetirado(['valor_subtotal' => 50.00]);
        $segundo = $this->pedidoRetirado(['valor_subtotal' => 80.00]);
        $this->pedidoRetirado(['status_externo' => StatusExternoPedido::CANCELADO]);
        PedidoExterno::factory()->doCanal($this->canal)->deTeste()->create(['status_externo' => StatusExternoPedido::RETIRADO]);

        $totais = $this->previsao->preverVarios(PedidoExterno::all());

        $this->assertSame(2, $totais->quantidade);
        $this->assertSame(2, $totais->ignorados);
        $this->assertEqualsCanonicalizing([$primeiro->id, $segundo->id], array_keys($totais->previsoes));
        $this->assertSame(130.0, $totais->valorVenda);
        $this->assertSame(15.6, $totais->comissao);
        $this->assertSame(2.0, $totais->taxaFixa);
        $this->assertSame(112.4, $totais->liquido);
    }

    public function test_previsao_de_varios_pedidos_nao_consulta_por_pedido(): void
    {
        $this->condicoes(['comissao_percentual' => 12]);
        $venda = Venda::create(['venda_status' => 'FINALIZADA', 'venda_valor_total' => 40.00]);
        $this->pedidoRetirado(venda: $venda);
        $this->pedidoRetirado();

        $consultasCom = function (): int {
            $pedidos = PedidoExterno::all();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->previsao->preverVarios($pedidos);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $comDois = $consultasCom();
        $outroCanal = CanalIntegracao::factory()->create(['comissao_percentual' => 10]);
        $this->pedidoRetirado(['canal_id' => $outroCanal->id], venda: Venda::create(['venda_status' => 'FINALIZADA', 'venda_valor_total' => 60.00]));
        $this->pedidoRetirado(['canal_id' => $outroCanal->id]);

        $this->assertSame($comDois, $consultasCom());
    }

    public function test_condicoes_e_relacoes_do_canal_com_o_financeiro_e_os_repasses(): void
    {
        $plano = PlanoDespesa::create(['nome' => 'Comissão de apps de delivery', 'comportamento' => Comportamento::Variavel, 'periodicidade' => Periodicidade::Eventual]);
        $conta = ContaFinanceira::factory()->create();
        $this->condicoes(['plano_despesa_comissao_id' => $plano->id, 'conta_destino_repasse_id' => $conta->id, 'comissao_percentual' => '12.5', 'repasse_dia_semana' => '3']);
        $repasse = IntegracaoRepasse::factory()->doCanal($this->canal)->create();

        $canal = $this->canal->fresh();

        $this->assertTrue($canal->planoDespesaComissao->is($plano));
        $this->assertTrue($canal->contaDestinoRepasse->is($conta));
        $this->assertTrue($canal->repasses->sole()->is($repasse));
        $this->assertSame('12.50', $canal->comissao_percentual);
        $this->assertSame(3, $canal->repasse_dia_semana);
    }

    public function test_repasse_confirmado_por_planilha_com_itens_e_pedidos(): void
    {
        $repasse = IntegracaoRepasse::factory()->doCanal($this->canal)->confirmado()->porPlanilha()->create();
        $pedidoExterno = $this->pedidoRetirado(['repasse_id' => $repasse->id]);
        $item = IntegracaoRepasseItem::factory()->for($repasse, 'repasse')->doPedidoExterno($pedidoExterno)->create();
        IntegracaoRepasseItem::factory()->for($repasse, 'repasse')->naoEncontrado()->create();

        $repasse = $repasse->fresh();

        $this->assertSame(StatusRepasseApp::CONFIRMADO, $repasse->status);
        $this->assertSame(ModoRepasseApp::PLANILHA, $repasse->modo);
        $this->assertNotNull($repasse->confirmadoPor);
        $this->assertTrue($repasse->canal->is($this->canal));
        $this->assertNotNull($repasse->contaDestino);
        $this->assertCount(2, $repasse->itens);
        $this->assertTrue($repasse->pedidosExternos->sole()->is($pedidoExterno));
        $this->assertTrue($pedidoExterno->repasse->is($repasse));
        $this->assertTrue($item->fresh()->pedidoExterno->is($pedidoExterno));
        $this->assertSame(SituacaoItemRepasse::CONFERIDO, $item->fresh()->situacao);
    }

    public function test_repasse_novo_nasce_rascunho_por_totais(): void
    {
        $repasse = IntegracaoRepasse::create([
            'canal_id' => $this->canal->id,
            'periodo_inicio' => '2026-12-01',
            'periodo_fim' => '2026-12-07',
        ])->fresh();

        $this->assertSame(StatusRepasseApp::RASCUNHO, $repasse->status);
        $this->assertSame(ModoRepasseApp::TOTAIS, $repasse->modo);
        $this->assertNull($repasse->data_credito);
    }

    public function test_sem_repasse_traz_so_os_pedidos_ainda_nao_repassados(): void
    {
        $repasse = IntegracaoRepasse::factory()->doCanal($this->canal)->confirmado()->create();
        $this->pedidoRetirado(['repasse_id' => $repasse->id]);
        $pendente = $this->pedidoRetirado();

        $this->assertSame([$pendente->id], PedidoExterno::semRepasse()->pluck('id')->all());
    }

    public function test_apagar_o_repasse_solta_os_pedidos_e_apaga_os_itens(): void
    {
        $repasse = IntegracaoRepasse::factory()->doCanal($this->canal)->create();
        $pedidoExterno = $this->pedidoRetirado(['repasse_id' => $repasse->id]);
        IntegracaoRepasseItem::factory()->for($repasse, 'repasse')->doPedidoExterno($pedidoExterno)->create();

        $repasse->delete();

        $this->assertNull($pedidoExterno->fresh()->repasse_id);
        $this->assertSame(0, IntegracaoRepasseItem::count());
    }
}

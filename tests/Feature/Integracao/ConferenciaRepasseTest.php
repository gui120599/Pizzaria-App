<?php

namespace Tests\Feature\Integracao;

use App\Enums\ModoRepasseApp;
use App\Enums\SituacaoItemRepasse;
use App\Enums\TratamentoItemRepasse;
use App\Exceptions\RepasseAppException;
use App\Models\CanalIntegracao;
use App\Models\IntegracaoRepasse;
use App\Models\IntegracaoRepasseItem;
use App\Models\PedidoExterno;
use App\Services\Integracao\Pedidos\StatusExternoPedido;
use App\Services\Integracao\Repasses\LeitorPlanilhaRepasse;
use App\Services\Integracao\Repasses\MontadorRepasse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CenarioRepasseApp;
use Tests\TestCase;

/**
 * Fase 5A, D58 e D59: montagem do rascunho de repasse, conferência por
 * totais e por planilha (CSV e XLSX), divergências e tratamento.
 */
class ConferenciaRepasseTest extends TestCase
{
    use CenarioRepasseApp, RefreshDatabase;

    private MontadorRepasse $montador;

    /** @var list<string> */
    private array $arquivos = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->montarCenarioRepasse();
        $this->montador = app(MontadorRepasse::class);
    }

    protected function tearDown(): void
    {
        foreach ($this->arquivos as $arquivo) {
            @unlink($arquivo);
        }

        parent::tearDown();
    }

    private function montarSemana(): IntegracaoRepasse
    {
        return $this->montador->montar($this->canal, '2026-12-07', '2026-12-13');
    }

    /** @param  list<list<string|float|int>>  $linhas */
    private function csv(array $linhas, string $separador = ';'): string
    {
        $caminho = tempnam(sys_get_temp_dir(), 'repasse').'.csv';
        $this->arquivos[] = $caminho;
        $arquivo = fopen($caminho, 'w');

        foreach ($linhas as $linha) {
            fputcsv($arquivo, $linha, $separador, escape: '\\');
        }

        fclose($arquivo);

        return $caminho;
    }

    /** @param  list<list<string|float|int>>  $linhas */
    private function xlsx(array $linhas): string
    {
        $caminho = tempnam(sys_get_temp_dir(), 'repasse').'.xlsx';
        $this->arquivos[] = $caminho;
        $writer = new Writer;
        $writer->openToFile($caminho);

        foreach ($linhas as $linha) {
            $writer->addRow(Row::fromValues($linha));
        }

        $writer->close();

        return $caminho;
    }

    private function item(IntegracaoRepasse $repasse, string $idExterno): IntegracaoRepasseItem
    {
        return $repasse->itens()->where('id_externo', $idExterno)->sole();
    }

    public function test_montar_pre_carrega_so_os_pedidos_reais_concluidos_do_periodo_sem_repasse(): void
    {
        $retirado = $this->pedidoRetirado(100.00, 'A-1');
        $concluido = $this->pedidoRetirado(50.00, 'A-2', atributos: ['status_externo' => StatusExternoPedido::CONCLUIDO]);
        $this->pedidoRetirado(70.00, 'CANCELADO', atributos: ['status_externo' => StatusExternoPedido::CANCELADO]);
        $this->pedidoRetirado(80.00, 'FORA', criadoEm: '2026-12-14 00:30:00');
        $this->pedidoRetirado(90.00, 'REPASSADO', atributos: ['repasse_id' => IntegracaoRepasse::factory()->doCanal($this->canal)->confirmado()->create()->id]);
        PedidoExterno::factory()->doCanal($this->canal)->deTeste()->create(['status_externo' => StatusExternoPedido::RETIRADO, 'created_at' => '2026-12-08 12:00:00']);
        PedidoExterno::factory()->doCanal(CanalIntegracao::factory()->create())->create(['status_externo' => StatusExternoPedido::RETIRADO, 'created_at' => '2026-12-08 12:00:00']);

        $repasse = $this->montarSemana();

        $this->assertTrue($repasse->ehRascunho());
        $this->assertSame(ModoRepasseApp::TOTAIS, $repasse->modo);
        $this->assertSame($this->banco->id, $repasse->conta_destino_id);
        $this->assertEqualsCanonicalizing([$retirado->id, $concluido->id], $repasse->itens->pluck('pedido_externo_id')->all());
        $linha = $this->item($repasse, 'A-1');
        $this->assertSame(SituacaoItemRepasse::CONFERIDO, $linha->situacao);
        $this->assertSame('100.00', $linha->valor_venda);
        $this->assertSame('12.00', $linha->comissao_prevista);
        $this->assertSame('88.00', $linha->liquido_previsto);
        $this->assertNull($linha->valor_bruto);
    }

    public function test_novo_rascunho_do_mesmo_canal_e_periodo_e_recusado_e_o_existente_se_remonta(): void
    {
        $this->pedidoRetirado(100.00, 'A-1');
        $primeiro = $this->montarSemana();
        $this->montador->informarTotais($primeiro, 100.00, 12.00, 0, 88.00, today(), $this->banco);
        $this->pedidoRetirado(50.00, 'A-2');

        try {
            $this->montarSemana();
            $this->fail('Montou um segundo rascunho do mesmo canal e período.');
        } catch (RepasseAppException $erro) {
            $this->assertSame("Já existe o rascunho #{$primeiro->id} deste canal e período: abra-o e use \"Refazer conferência\".", $erro->getMessage());
        }

        $this->assertSame('100.00', $primeiro->fresh()->valor_bruto_informado, 'A recusa não mexeu no rascunho existente.');
        $this->assertNotNull($this->montador->montar($this->canal, '2026-12-08', '2026-12-13'), 'Outro período do mesmo canal pode.');

        $segundo = $this->montador->montar($this->canal, '2026-12-07', '2026-12-13', $primeiro);
        $this->assertTrue($segundo->is($primeiro));

        $this->assertSame(2, IntegracaoRepasse::count(), 'O rascunho de 07 a 13/12 e o de 08 a 13/12.');
        $this->assertCount(2, $segundo->itens);
        $this->assertNull($segundo->valor_bruto_informado);
        $this->assertSame('0.00', $segundo->valor_liquido);
    }

    public function test_por_totais_sem_divergencia(): void
    {
        $this->pedidoRetirado(100.00, 'A-1');
        $this->pedidoRetirado(50.00, 'A-2');

        $resultado = $this->montador->informarTotais($this->montarSemana(), 150.00, 18.00, 2.00, 130.00, '2026-12-15', $this->banco->id);

        $repasse = $resultado->repasse;
        $this->assertSame(0, $resultado->divergencias);
        $this->assertSame(['A comissão e as taxas informadas (R$ 20,00) são diferentes das previstas pelas condições do canal (comissão e taxas previstas: R$ 18,00), diferença de R$ 2,00. Confira o percentual e a taxa fixa do canal ou o extrato do app.'], $resultado->avisos);
        $this->assertSame('150.00', $repasse->valor_bruto_informado);
        $this->assertSame('150.00', $repasse->valor_bruto);
        $this->assertSame('18.00', $repasse->valor_comissao);
        $this->assertSame('2.00', $repasse->valor_taxas);
        $this->assertSame('0.00', $repasse->valor_ajustes);
        $this->assertSame('130.00', $repasse->valor_liquido);
        $this->assertSame('2026-12-15', $repasse->data_credito->toDateString());
        $this->assertCount(2, $repasse->itens);
    }

    public function test_por_totais_diferenca_de_um_centavo_vira_arredondamento_automatico(): void
    {
        $this->pedidoRetirado(100.00, 'A-1');

        $resultado = $this->montador->informarTotais($this->montarSemana(), 100.01, 12.00, 0, 88.01, today(), $this->banco);

        $this->assertSame(0, $resultado->divergencias);
        $total = $this->item($resultado->repasse, IntegracaoRepasseItem::ID_DIFERENCA_TOTAL);
        $this->assertSame(SituacaoItemRepasse::CONFERIDO, $total->situacao);
        $this->assertTrue($total->ehArredondamento());
        $this->assertSame('0.01', $resultado->repasse->valor_ajustes);
        $this->assertSame('100.00', $resultado->repasse->valor_bruto);

        $resultado = $this->montador->informarTotais($resultado->repasse, 100.00, 12.00, 0, 88.00, today(), $this->banco);

        $this->assertSame(0, $resultado->repasse->itens()->where('id_externo', IntegracaoRepasseItem::ID_DIFERENCA_TOTAL)->count());
        $this->assertSame('0.00', $resultado->repasse->valor_ajustes);
    }

    public function test_planilha_diferenca_de_um_centavo_na_linha_vira_arredondamento_e_o_bruto_conferido_e_a_venda(): void
    {
        $this->pedidoRetirado(100.00, 'A-1');
        $this->pedidoRetirado(50.00, 'A-2');
        $caminho = $this->csv([['pedido', 'bruto', 'comissao', 'liquido'], ['A-1', '100,01', '12,00', '88,01'], ['A-2', '49,99', '6,00', '43,99']]);

        $resultado = $this->montador->importarPlanilha($this->montarSemana(), $caminho);

        $this->assertSame(0, $resultado->divergencias);
        $this->assertTrue($this->item($resultado->repasse, 'A-1')->ehArredondamento());
        $this->assertSame(1, $this->item($resultado->repasse, 'A-1')->ajusteEmCentavos());
        $this->assertSame(-1, $this->item($resultado->repasse, 'A-2')->ajusteEmCentavos());
        $this->assertSame('150.00', $resultado->repasse->valor_bruto_informado);
        $this->assertSame('150.00', $resultado->repasse->valor_bruto);
        $this->assertSame('0.00', $resultado->repasse->valor_ajustes);
    }

    public function test_planilha_avisa_o_liquido_do_app_diferente_do_previsto(): void
    {
        $this->pedidoRetirado(100.00, 'PERTO');
        $this->pedidoRetirado(10.00, 'POUCO');
        $this->pedidoRetirado(100.00, 'LONGE');
        $caminho = $this->csv([
            ['pedido', 'bruto', 'comissao', 'liquido'],
            ['PERTO', '100,00', '12,00', '87,00'],
            ['POUCO', '10,00', '1,20', '8,40'],
            ['LONGE', '100,00', '12,00', '85,00'],
        ]);

        $resultado = $this->montador->importarPlanilha($this->montarSemana(), $caminho);

        $avisos = implode(' ', $resultado->avisos);
        $this->assertStringContainsString('Pedido LONGE: o líquido do app (R$ 85,00) é diferente do previsto (R$ 88,00), diferença de R$ -3,00.', $avisos);
        $this->assertStringNotContainsString('Pedido PERTO', $avisos, 'R$ 1,00 sobre R$ 88,00 fica abaixo de 2%.');
        $this->assertStringNotContainsString('Pedido POUCO', $avisos, 'R$ 0,40 passa de 2%, mas não de R$ 0,50.');
    }

    public function test_por_totais_bruto_diferente_vira_divergencia_de_total_e_o_ajuste_aceita_a_diferenca(): void
    {
        $this->pedidoRetirado(100.00, 'A-1');
        $this->pedidoRetirado(50.00, 'A-2');

        $resultado = $this->montador->informarTotais($this->montarSemana(), 160.00, 19.20, 0, 140.80, today(), $this->banco);

        $this->assertSame(1, $resultado->divergencias);
        $total = $this->item($resultado->repasse, IntegracaoRepasseItem::ID_DIFERENCA_TOTAL);
        $this->assertTrue($total->ehDiferencaDeTotal());
        $this->assertSame(SituacaoItemRepasse::DIVERGENTE, $total->situacao);
        $this->assertSame('160.00', $total->valor_bruto);
        $this->assertSame('150.00', $total->valor_venda);

        $tratado = $this->montador->tratar($total, 'ajuste');

        $this->assertSame(0, $tratado->divergencias);
        $this->assertSame(SituacaoItemRepasse::AJUSTADO, $total->fresh()->situacao);
        $this->assertSame(TratamentoItemRepasse::AJUSTE, $total->fresh()->tratamento);
        $this->assertSame('10.00', $tratado->repasse->valor_ajustes);
        $this->assertSame('150.00', $tratado->repasse->valor_bruto);
        $this->assertSame('160.00', $tratado->repasse->valor_bruto_informado);
    }

    public function test_por_totais_tirar_o_pedido_que_o_app_nao_pagou_desfaz_a_divergencia(): void
    {
        $this->pedidoRetirado(100.00, 'A-1');
        $this->pedidoRetirado(50.00, 'A-2');
        $resultado = $this->montador->informarTotais($this->montarSemana(), 100.00, 12.00, 0, 88.00, today(), $this->banco);
        $this->assertSame(1, $resultado->divergencias);

        $tratado = $this->montador->tratar($this->item($resultado->repasse, 'A-2'), 'remover');

        $this->assertSame(0, $tratado->divergencias);
        $this->assertSame(0, $tratado->repasse->itens()->where('id_externo', IntegracaoRepasseItem::ID_DIFERENCA_TOTAL)->count());
        $this->assertSame(TratamentoItemRepasse::REMOVIDO, $this->item($tratado->repasse, 'A-2')->tratamento);
        $this->assertSame('100.00', $tratado->repasse->valor_bruto);
    }

    public function test_por_totais_comissao_diferente_da_prevista_so_avisa(): void
    {
        $this->pedidoRetirado(100.00, 'A-1');

        $resultado = $this->montador->informarTotais($this->montarSemana(), 100.00, 15.00, 0, 85.00, today(), $this->banco);

        $this->assertSame(0, $resultado->divergencias);
        $this->assertCount(1, $resultado->avisos);
        $this->assertStringContainsString('A comissão e as taxas informadas (R$ 15,00) são diferentes das previstas', $resultado->avisos[0]);
        $this->assertStringContainsString('comissão e taxas previstas: R$ 12,00', $resultado->avisos[0]);
    }

    public function test_comissao_e_taxas_previstas_incluem_a_taxa_fixa_como_na_previa(): void
    {
        $this->canal->update(['taxa_fixa_pedido' => 1.00]);
        $this->pedidoRetirado(100.00, 'A-1');

        $resultado = $this->montador->informarTotais($this->montarSemana(), 100.00, 12.00, 1.00, 87.00, today(), $this->banco);

        $this->assertSame([], $resultado->avisos);

        $caminho = $this->csv([['pedido', 'bruto', 'comissao', 'liquido'], ['A-1', '100,00', '12,00', '87,00']]);
        $this->assertSame([], $this->montador->importarPlanilha($resultado->repasse, $caminho)->avisos);
    }

    public function test_planilha_ignora_a_linha_de_total(): void
    {
        $this->pedidoRetirado(100.00, 'A-1');
        $caminho = $this->csv([
            ['pedido', 'bruto', 'comissao', 'liquido'],
            ['A-1', '100,00', '12,00', '88,00'],
            ['Total', '100,00', '12,00', '88,00'],
            ['TOTAIS', '100,00', '12,00', '88,00'],
            ['Total geral', '100,00', '12,00', '88,00'],
        ]);

        $resultado = $this->montador->importarPlanilha($this->montarSemana(), $caminho);

        $this->assertSame(['A-1'], $resultado->repasse->itens->pluck('id_externo')->all());
        $this->assertSame('100.00', $resultado->repasse->valor_bruto_informado);
    }

    public function test_por_totais_recusa_valor_negativo(): void
    {
        $this->expectException(RepasseAppException::class);
        $this->expectExceptionMessage('não podem ser negativos');

        $this->montador->informarTotais($this->montarSemana(), 100.00, -1, 0, 101.00, today(), $this->banco);
    }

    public function test_planilha_csv_classifica_cada_situacao_da_d59(): void
    {
        $this->pedidoRetirado(100.00, 'OK');
        $this->pedidoRetirado(50.00, 'DIVERGE');
        $this->pedidoRetirado(30.00, 'FICOU-FORA');
        $this->pedidoRetirado(40.00, 'CANCELADO', atributos: ['status_externo' => StatusExternoPedido::CANCELADO]);
        $outro = IntegracaoRepasse::factory()->doCanal($this->canal)->confirmado()->create();
        $this->pedidoRetirado(60.00, 'JA-REPASSADO', atributos: ['repasse_id' => $outro->id]);
        $repasse = $this->montarSemana();
        $this->assertCount(3, $repasse->itens);

        $caminho = $this->csv([
            ['Pedido', 'Bruto', 'Comissão', 'Líquido'],
            ['OK', '100,00', '12,00', '88,00'],
            ['DIVERGE', '55,00', '6,60', '48,40'],
            ['NAO-EXISTE', '20,00', '2,40', '17,60'],
            ['CANCELADO', '40,00', '4,80', '35,20'],
            ['JA-REPASSADO', '60,00', '7,20', '52,80'],
            ['', '275,00', '33,00', '242,00'],
        ]);

        $resultado = $this->montador->importarPlanilha($repasse, $caminho);

        $repasse = $resultado->repasse;
        $this->assertSame(ModoRepasseApp::PLANILHA, $repasse->modo);
        $this->assertSame(SituacaoItemRepasse::CONFERIDO, $this->item($repasse, 'OK')->situacao);
        $diverge = $this->item($repasse, 'DIVERGE');
        $this->assertSame(SituacaoItemRepasse::DIVERGENTE, $diverge->situacao);
        $this->assertSame('55.00', $diverge->valor_bruto);
        $this->assertSame('50.00', $diverge->valor_venda);
        $naoExiste = $this->item($repasse, 'NAO-EXISTE');
        $this->assertSame(SituacaoItemRepasse::NAO_ENCONTRADO, $naoExiste->situacao);
        $this->assertNull($naoExiste->pedido_externo_id);
        $cancelado = $this->item($repasse, 'CANCELADO');
        $this->assertSame(SituacaoItemRepasse::CANCELADO_COBRADO, $cancelado->situacao);
        $this->assertNotNull($cancelado->pedido_externo_id);
        $this->assertNull($cancelado->valor_venda);
        $jaRepassado = $this->item($repasse, 'JA-REPASSADO');
        $this->assertSame(SituacaoItemRepasse::JA_REPASSADO, $jaRepassado->situacao);
        $this->assertSame($outro->id, $jaRepassado->repasse_anterior_id);
        $this->assertNull($jaRepassado->valor_venda);
        $this->assertFalse($jaRepassado->marcaPedido());
        $this->assertSame(0, $repasse->itens()->where('id_externo', 'FICOU-FORA')->count());
        $this->assertSame(1, $resultado->pendentes);
        $this->assertStringContainsString('1 pedido do período não veio na planilha', implode(' ', $resultado->avisos));
        $this->assertSame(4, $resultado->divergencias);
        $this->assertSame('275.00', $repasse->valor_bruto_informado);
        $this->assertSame('275.00', $repasse->valor_bruto);
        $this->assertSame('33.00', $repasse->valor_comissao);
        $this->assertSame('0.00', $repasse->valor_taxas);
        $this->assertSame('242.00', $repasse->valor_liquido);
    }

    public function test_planilha_ajuste_a_favor_e_contra_e_remocao_recalculam_os_totais(): void
    {
        $this->pedidoRetirado(100.00, 'A-FAVOR');
        $this->pedidoRetirado(50.00, 'CONTRA');
        $repasse = $this->montarSemana();
        $caminho = $this->csv([
            ['pedido', 'bruto', 'comissao', 'liquido'],
            ['A-FAVOR', '110,00', '13,20', '96,80'],
            ['CONTRA', '45,00', '5,40', '39,60'],
            ['NAO-EXISTE', '20,00', '2,40', '17,00'],
        ]);
        $repasse = $this->montador->importarPlanilha($repasse, $caminho)->repasse;
        $this->assertSame('0.60', $repasse->valor_taxas);

        $this->montador->tratar($this->item($repasse, 'A-FAVOR'), TratamentoItemRepasse::AJUSTE);
        $this->montador->tratar($this->item($repasse, 'CONTRA'), 'ajuste');
        $resultado = $this->montador->tratar($this->item($repasse, 'NAO-EXISTE'), 'remover');

        $repasse = $resultado->repasse;
        $this->assertSame(0, $resultado->divergencias);
        $this->assertSame('5.00', $repasse->valor_ajustes);
        $this->assertSame('155.00', $repasse->valor_bruto_informado);
        $this->assertSame('150.00', $repasse->valor_bruto);
        $this->assertSame('18.60', $repasse->valor_comissao);
        $this->assertSame('0.00', $repasse->valor_taxas);
        $this->assertSame('136.40', $repasse->valor_liquido);
        $this->assertSame(SituacaoItemRepasse::NAO_ENCONTRADO, $this->item($repasse, 'NAO-EXISTE')->situacao);
    }

    public function test_desfazer_tratamento_volta_a_divergencia_e_os_totais(): void
    {
        $this->pedidoRetirado(40.00, 'CANCELADO', atributos: ['status_externo' => StatusExternoPedido::CANCELADO]);
        $repasse = $this->montarSemana();
        $repasse = $this->montador->importarPlanilha($repasse, $this->csv([['pedido', 'bruto', 'comissao', 'liquido'], ['CANCELADO', '40', '4.80', '35.20']]))->repasse;
        $item = $this->item($repasse, 'CANCELADO');
        $this->montador->tratar($item, 'ajuste');
        $this->assertSame('40.00', $repasse->fresh()->valor_ajustes);

        $resultado = $this->montador->desfazerTratamento($item);

        $this->assertSame(1, $resultado->divergencias);
        $this->assertSame(SituacaoItemRepasse::CANCELADO_COBRADO, $item->fresh()->situacao);
        $this->assertNull($item->fresh()->tratamento);
        $this->assertSame('0.00', $resultado->repasse->valor_ajustes);
    }

    public function test_tratamentos_invalidos_sao_recusados(): void
    {
        $this->pedidoRetirado(100.00, 'A-1');
        $resultado = $this->montador->informarTotais($this->montarSemana(), 120.00, 14.40, 0, 105.60, today(), $this->banco);
        $total = $this->item($resultado->repasse, IntegracaoRepasseItem::ID_DIFERENCA_TOTAL);

        $mensagem = function (callable $acao): string {
            try {
                $acao();
            } catch (RepasseAppException $erro) {
                return $erro->getMessage();
            }

            return '';
        };

        $this->assertStringContainsString('não tem divergência', $mensagem(fn () => $this->montador->tratar($this->item($resultado->repasse, 'A-1'), 'ajuste')));
        $this->assertStringContainsString('A diferença de total não sai do repasse', $mensagem(fn () => $this->montador->tratar($total, 'remover')));
        $this->assertStringContainsString('Tratamento inválido', $mensagem(fn () => $this->montador->tratar($total, 'ignorar')));
        $this->montador->tratar($total, 'ajuste');
        $this->assertStringContainsString('já foi tratada', $mensagem(fn () => $this->montador->tratar($total->fresh(), 'ajuste')));
    }

    public function test_planilha_xlsx_com_linha_de_titulo_numeros_e_textos_e_mapeamento_do_canal(): void
    {
        $this->pedidoRetirado(1234.56, 'X-1');
        $this->pedidoRetirado(50.00, 'X-2');
        $repasse = $this->montarSemana();
        $this->canal->update(['configuracoes' => [CanalIntegracao::CONFIG_REPASSE_COLUNAS => [
            'id_externo' => 'ID do pedido',
            'bruto' => 'Valor bruto',
            'liquido' => 'Valor líquido',
        ]]]);
        $caminho = $this->xlsx([
            ['Relatório de repasses AppX'],
            [],
            ['ID do pedido', 'Valor bruto', 'Comissão (R$)', 'Valor líquido'],
            ['X-1', 1234.56, 148.15, 1086.41],
            [],
            ['X-2', 'R$ 50,00', '6,00', '44,00'],
        ]);

        $resultado = $this->montador->importarPlanilha($repasse, $caminho);

        $this->assertSame(0, $resultado->divergencias);
        $this->assertSame(SituacaoItemRepasse::CONFERIDO, $this->item($resultado->repasse, 'X-1')->situacao);
        $this->assertSame(SituacaoItemRepasse::CONFERIDO, $this->item($resultado->repasse, 'X-2')->situacao);
        $this->assertSame('1284.56', $resultado->repasse->valor_bruto);
        $this->assertSame('154.15', $resultado->repasse->valor_comissao);
        $this->assertSame('1130.41', $resultado->repasse->valor_liquido);
    }

    public function test_planilha_csv_com_virgula_numeros_americanos_e_linhas_do_mesmo_pedido_somadas(): void
    {
        $this->pedidoRetirado(1234.56, 'A-1');
        $repasse = $this->montarSemana();
        $caminho = $this->csv([
            ['pedido', 'bruto', 'comissao', 'liquido'],
            ['A-1', '1,200.00', '144.00', '1,056.00'],
            ['A-1', '34.56', '4.15', '30.41'],
        ], separador: ',');

        $resultado = $this->montador->importarPlanilha($repasse, $caminho);

        $this->assertCount(1, $resultado->repasse->itens);
        $this->assertSame(SituacaoItemRepasse::CONFERIDO, $this->item($resultado->repasse, 'A-1')->situacao);
        $this->assertSame('1234.56', $resultado->repasse->valor_bruto);
        $this->assertSame('1086.41', $resultado->repasse->valor_liquido);
    }

    public function test_planilha_csv_em_windows_1252_com_formato_brasileiro(): void
    {
        $this->pedidoRetirado(1234.56, 'A-1');
        $repasse = $this->montarSemana();
        $caminho = $this->csv([['Pedido', 'Bruto', 'Comissão', 'Líquido'], ['A-1', '1.234,56', '148,15', '1.086,41']]);
        file_put_contents($caminho, mb_convert_encoding((string) file_get_contents($caminho), 'Windows-1252', 'UTF-8'));

        $resultado = $this->montador->importarPlanilha($repasse, $caminho);

        $this->assertSame('1234.56', $resultado->repasse->valor_bruto);
        $this->assertSame('148.15', $resultado->repasse->valor_comissao);
    }

    public function test_planilha_sem_coluna_obrigatoria_da_erro_claro(): void
    {
        $repasse = $this->montarSemana();
        $caminho = $this->csv([['Pedido', 'Bruto', 'Líquido'], ['A-1', '10,00', '8,80']]);

        $this->expectException(RepasseAppException::class);
        $this->expectExceptionMessage('A planilha não tem a coluna obrigatória: "comissao" (comissão). Colunas encontradas: Pedido, Bruto, Líquido.');

        $this->montador->importarPlanilha($repasse, $caminho);
    }

    public function test_planilha_com_valor_invalido_aponta_a_linha(): void
    {
        $repasse = $this->montarSemana();
        $caminho = $this->csv([['pedido', 'bruto', 'comissao', 'liquido'], ['A-1', '10,00', '1,20', '8,80'], ['A-2', 'dez reais', '1,20', '8,80']]);

        $this->expectException(RepasseAppException::class);
        $this->expectExceptionMessage('Linha 3, coluna bruto: "dez reais" não é um número.');

        $this->montador->importarPlanilha($repasse, $caminho);
    }

    public function test_planilha_em_formato_nao_aceito(): void
    {
        $caminho = tempnam(sys_get_temp_dir(), 'repasse').'.pdf';
        $this->arquivos[] = $caminho;
        file_put_contents($caminho, '%PDF-1.4');

        $this->expectExceptionMessage('envie um arquivo CSV ou XLSX');

        $this->montador->importarPlanilha($this->montarSemana(), $caminho);
    }

    /** @return array<string, array{mixed, ?int}> */
    public static function numeros(): array
    {
        return [
            'brasileiro com milhar' => ['1.234,56', 123456],
            'brasileiro sem milhar' => ['34,5', 3450],
            'americano com milhar' => ['1,234.56', 123456],
            'americano sem milhar' => ['34.56', 3456],
            'milhar brasileiro sem centavos' => ['1.234.567', 123456700],
            'com R$ e espaço' => ['R$ 1.234,56', 123456],
            'negativo' => ['-12,30', -1230],
            'negativo entre parênteses' => ['(12,30)', -1230],
            'número do XLSX' => [12.3, 1230],
            'inteiro' => [12, 1200],
            'vazio' => ['', null],
            'brasileiro com uma casa' => ['1.234,5', 123450],
            'só os centavos' => ['0,5', 50],
            'milhões brasileiro' => ['1.234.567,89', 123456789],
            'americano com milhar e uma casa' => ['1,234.5', 123450],
        ];
    }

    /** @return array<string, array{string, string}> */
    public static function numerosInvalidos(): array
    {
        return [
            'ponto com 3 dígitos é ambíguo' => ['1.234', 'é ambíguo'],
            'vírgula com 3 dígitos é ambíguo' => ['1,234', 'é ambíguo'],
            'zero vírgula com 3 dígitos é ambíguo' => ['0,123', 'é ambíguo'],
            'brasileiro com 3 casas' => ['1.234,567', 'tem mais de 2 casas decimais'],
            'americano com 3 casas' => ['1,234.567', 'tem mais de 2 casas decimais'],
            'quatro casas' => ['12,3456', 'tem mais de 2 casas decimais'],
        ];
    }

    #[DataProvider('numerosInvalidos')]
    public function test_numeros_ambiguos_ou_com_mais_de_duas_casas_sao_recusados(string $valor, string $trecho): void
    {
        $this->expectException(RepasseAppException::class);
        $this->expectExceptionMessage("Linha 7, coluna bruto: \"{$valor}\" {$trecho}");

        LeitorPlanilhaRepasse::centavos($valor, 'Linha 7, coluna bruto:');
    }

    public function test_planilha_com_milhar_sem_centavos_aponta_a_linha_em_vez_de_ler_errado(): void
    {
        $this->pedidoRetirado(1234.00, 'A-1');
        $caminho = $this->csv([['pedido', 'bruto', 'comissao', 'liquido'], ['A-1', '1.234', '148,08', '1.085,92']]);

        $this->expectException(RepasseAppException::class);
        $this->expectExceptionMessage('Linha 2, coluna bruto: "1.234" é ambíguo');

        $this->montador->importarPlanilha($this->montarSemana(), $caminho);
    }

    #[DataProvider('numeros')]
    public function test_numeros_no_formato_brasileiro_e_americano(mixed $valor, ?int $centavos): void
    {
        $this->assertSame($centavos, LeitorPlanilhaRepasse::centavos($valor));
    }

    public function test_sequencia_utf8_cortada_no_fim_da_amostra_e_descartada(): void
    {
        $this->assertSame('abc', LeitorPlanilhaRepasse::semCaractereCortado("abc\xC3"));
        $this->assertSame('abc', LeitorPlanilhaRepasse::semCaractereCortado("abc\xE2\x82"));
        $this->assertSame("abc\xC3\xA3", LeitorPlanilhaRepasse::semCaractereCortado("abc\xC3\xA3"));
        $this->assertSame("abc\xE2\x82\xAC", LeitorPlanilhaRepasse::semCaractereCortado("abc\xE2\x82\xAC"));
        $this->assertSame('abc', LeitorPlanilhaRepasse::semCaractereCortado('abc'));
    }

    public function test_csv_utf8_com_acento_cortado_pela_amostra_continua_lido_como_utf8(): void
    {
        $this->pedidoRetirado(100.00, 'A-1');
        $prefixo = "Pedido;Bruto;Comissão;Líquido;Obs\nA-1;100,00;12,00;88,00;";
        $prefixo .= (65536 - strlen($prefixo)) % 2 === 0 ? 'x' : '';
        $conteudo = $prefixo.str_repeat('ç', intdiv(65536 - strlen($prefixo), 2) + 10)."\n";
        $this->assertSame("\xC3", substr($conteudo, 65535, 1), 'A amostra de 64 KB termina no meio do "ç".');
        $caminho = tempnam(sys_get_temp_dir(), 'repasse').'.csv';
        $this->arquivos[] = $caminho;
        file_put_contents($caminho, $conteudo);

        $resultado = $this->montador->importarPlanilha($this->montarSemana(), $caminho);

        $this->assertSame('12.00', $resultado->repasse->valor_comissao);
        $this->assertSame('88.00', $resultado->repasse->valor_liquido);
    }

    public function test_planilha_com_mais_de_5000_linhas_de_pedido_da_erro_claro(): void
    {
        $linhas = [['pedido', 'bruto', 'comissao', 'liquido']];

        for ($i = 1; $i <= LeitorPlanilhaRepasse::MAXIMO_LINHAS + 1; $i++) {
            $linhas[] = ["P-{$i}", '10,00', '1,20', '8,80'];
        }

        $this->expectException(RepasseAppException::class);
        $this->expectExceptionMessage('A planilha tem mais de 5.000 linhas de pedido: divida o extrato em repasses menores (por período).');

        $this->montador->importarPlanilha($this->montarSemana(), $this->csv($linhas));
    }

    public function test_repasse_confirmado_nao_se_edita(): void
    {
        $this->pedidoRetirado(100.00, 'A-1');
        $repasse = IntegracaoRepasse::factory()->doCanal($this->canal)->confirmado()->create();
        $item = IntegracaoRepasseItem::factory()->for($repasse, 'repasse')->naoEncontrado()->create();

        foreach ([
            fn () => $this->montador->montar($this->canal, '2026-12-07', '2026-12-13', $repasse),
            fn () => $this->montador->informarTotais($repasse, 100, 12, 0, 88, today(), $this->banco),
            fn () => $this->montador->informarCredito($repasse, today(), $this->banco),
            fn () => $this->montador->importarPlanilha($repasse, $this->csv([['pedido', 'bruto', 'comissao', 'liquido'], ['A-1', '100', '12', '88']])),
            fn () => $this->montador->tratar($item, 'remover'),
        ] as $acao) {
            try {
                $acao();
                $this->fail('O montador mexeu num repasse confirmado.');
            } catch (RepasseAppException $erro) {
                $this->assertStringContainsString('está confirmado e não pode ser alterado', $erro->getMessage());
            }
        }

        $this->assertNull($item->fresh()->tratamento);
        $this->assertSame('500.00', $repasse->fresh()->valor_bruto);
    }
}

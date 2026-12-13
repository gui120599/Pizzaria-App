<?php

namespace Tests\Feature\Integracao;

use App\Enums\ModoRepasseApp;
use App\Enums\SituacaoItemRepasse;
use App\Enums\StatusLancamento;
use App\Enums\StatusRepasseApp;
use App\Enums\TratamentoItemRepasse;
use App\Filament\Resources\CanaisIntegracao\Pages\EditCanalIntegracao;
use App\Filament\Resources\RepassesApps\IntegracaoRepasseResource;
use App\Filament\Resources\RepassesApps\Pages\CreateIntegracaoRepasse;
use App\Filament\Resources\RepassesApps\Pages\ListIntegracaoRepasses;
use App\Filament\Resources\RepassesApps\Pages\ViewIntegracaoRepasse;
use App\Filament\Resources\RepassesApps\RelationManagers\ItensRelationManager;
use App\Filament\Resources\RepassesApps\Schemas\IntegracaoRepasseInfolist;
use App\Filament\Resources\RepassesApps\Support\ExtratoDoRepasse;
use App\Models\CanalIntegracao;
use App\Models\IntegracaoRepasse;
use App\Models\IntegracaoRepasseItem;
use App\Models\Lancamento;
use App\Models\MovimentacaoFinanceira;
use App\Models\PedidoExterno;
use App\Models\PlanoDespesa;
use App\Models\PlanoReceita;
use App\Models\User;
use App\Services\Integracao\Repasses\ConfirmacaoRepasse;
use App\Services\Integracao\Repasses\MontadorRepasse;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\Support\CenarioRepasseApp;
use Tests\TestCase;

/**
 * Fase 5A, Tarefa 3: seção "Repasse" do canal, telas dos repasses (lista,
 * novo repasse por totais e por planilha, tratamento das linhas, confirmar,
 * estornar, excluir) e autorização (D56, D58 a D62).
 *
 * Cenário: hoje é 14/12/2026; pedidos A-1 (R$ 100) e A-2 (R$ 50) em 08/12,
 * na sessão do cenário; o repasse é da semana de 07 a 13/12.
 */
class RepassesAppsFilamentTest extends TestCase
{
    use CenarioRepasseApp, RefreshDatabase;

    private PedidoExterno $primeiro;

    private PedidoExterno $segundo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-14 10:00:00');
        Storage::fake('local');
        $this->montarCenarioRepasse();
        $this->primeiro = $this->pedidoRetirado(100.00, 'A-1');
        $this->segundo = $this->pedidoRetirado(50.00, 'A-2');
    }

    private function repassePorTotais(float $bruto = 150.00, float $comissao = 18.00, float $taxas = 2.00, float $liquido = 130.00): IntegracaoRepasse
    {
        $montador = app(MontadorRepasse::class);
        $repasse = $montador->montar($this->canal, '2026-12-07', '2026-12-13');

        return $montador->informarTotais($repasse, $bruto, $comissao, $taxas, $liquido, today(), $this->banco)->repasse;
    }

    private function pagina(IntegracaoRepasse $repasse): Testable
    {
        return Livewire::test(ViewIntegracaoRepasse::class, ['record' => $repasse->getRouteKey()]);
    }

    private function linhas(IntegracaoRepasse $repasse): Testable
    {
        return Livewire::test(ItensRelationManager::class, [
            'ownerRecord' => $repasse,
            'pageClass' => ViewIntegracaoRepasse::class,
        ]);
    }

    /**
     * Upload da planilha do app. No teste, o Livewire guarda o upload falso
     * sem o conteúdo (só o tamanho no nome): depois de preencher o form, o
     * conteúdo é gravado no arquivo temporário, como o navegador faria.
     *
     * @param  list<list<string>>  $linhas
     */
    private function comPlanilha(Testable $pagina, array $linhas): Testable
    {
        $conteudo = collect($linhas)->map(fn (array $linha): string => implode(';', $linha))->implode("\n");
        $disco = Storage::disk(FileUploadConfiguration::disk());

        foreach ($disco->allFiles(FileUploadConfiguration::path()) as $arquivo) {
            $disco->put($arquivo, $conteudo);
        }

        return $pagina;
    }

    /** Gerente sem as permissions dadas (o papel recebe todas pela migration). */
    private function gerenteSem(string ...$permissoes): User
    {
        Role::findByName('Gerente', 'web')->revokePermissionTo($permissoes);
        $gerente = User::factory()->gerente()->create(['name_first' => 'Outro']);
        $this->actingAs($gerente);

        return $gerente;
    }

    public function test_secao_repasse_do_canal_salva_e_reabre_sem_perder_valores(): void
    {
        $receitaAjuste = PlanoReceita::create(['nome' => 'Ajustes de apps']);
        $despesaAjuste = PlanoDespesa::create(['nome' => 'Perdas com apps', 'comportamento' => $this->planoComissao->comportamento, 'periodicidade' => $this->planoComissao->periodicidade]);
        $this->canal->update(['configuracoes' => [CanalIntegracao::CONFIG_SIMULACAO_AUTOMATICA => false]]);

        Livewire::test(EditCanalIntegracao::class, ['record' => $this->canal->getRouteKey()])
            ->fillForm([
                'comissao_percentual' => 15.5,
                'taxa_fixa_pedido' => '1,99',
                'repasse_prazo_dias' => 2,
                'repasse_dia_semana' => 3,
                'plano_despesa_comissao_id' => $this->planoComissao->id,
                'conta_destino_repasse_id' => $this->banco->id,
                'configuracoes.repasse_plano_receita_ajuste_id' => $receitaAjuste->id,
                'configuracoes.repasse_plano_despesa_ajuste_id' => $despesaAjuste->id,
                'configuracoes.repasse_colunas.id_externo' => 'Código do pedido',
                'configuracoes.repasse_colunas.bruto' => 'Valor bruto',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $canal = $this->canal->fresh();
        $this->assertSame('15.50', $canal->comissao_percentual);
        $this->assertSame('1.99', $canal->taxa_fixa_pedido);
        $this->assertSame(2, $canal->repasse_prazo_dias);
        $this->assertSame(3, $canal->repasse_dia_semana);
        $this->assertSame($this->banco->id, $canal->conta_destino_repasse_id);
        $this->assertSame($receitaAjuste->id, $canal->planoReceitaAjusteRepasseId());
        $this->assertSame($despesaAjuste->id, $canal->planoDespesaAjusteRepasseId());
        $this->assertSame(['id_externo' => 'Código do pedido', 'bruto' => 'Valor bruto', 'comissao' => 'comissao', 'liquido' => 'liquido'], $canal->repasseColunas());
        $this->assertFalse($canal->simulacaoAutomaticaLigada(), 'A seção Repasse apagou outra chave de configuracoes.');

        Livewire::test(EditCanalIntegracao::class, ['record' => $this->canal->getRouteKey()])
            ->assertSchemaStateSet([
                'taxa_fixa_pedido' => '1,99',
                'repasse_prazo_dias' => 2,
                'repasse_dia_semana' => 3,
                'configuracoes.repasse_colunas.id_externo' => 'Código do pedido',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('1.99', $this->canal->fresh()->taxa_fixa_pedido);
        $this->assertSame('Valor bruto', $this->canal->fresh()->repasseColunas()['bruto']);
    }

    public function test_taxa_fixa_vazia_continua_vazia_ao_salvar_sem_tocar_no_campo(): void
    {
        $this->assertNull($this->canal->taxa_fixa_pedido);

        Livewire::test(EditCanalIntegracao::class, ['record' => $this->canal->getRouteKey()])
            ->assertSchemaStateSet(['taxa_fixa_pedido' => null])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull($this->canal->fresh()->taxa_fixa_pedido);
    }

    public function test_lista_mostra_os_repasses_e_filtra_por_canal_status_e_periodo(): void
    {
        $outroCanal = CanalIntegracao::factory()->create(['nome' => 'AppY']);
        CanalIntegracao::factory()->emTeste()->create(['nome' => 'AppEmTeste']);
        $rascunho = IntegracaoRepasse::factory()->doCanal($this->canal)->create(['periodo_inicio' => '2026-12-07', 'periodo_fim' => '2026-12-13']);
        $confirmado = IntegracaoRepasse::factory()->doCanal($this->canal)->confirmado()->create(['periodo_inicio' => '2026-11-30', 'periodo_fim' => '2026-12-06']);
        $deOutroCanal = IntegracaoRepasse::factory()->doCanal($outroCanal)->create(['periodo_inicio' => '2026-11-01', 'periodo_fim' => '2026-11-07']);

        $this->get(IntegracaoRepasseResource::getUrl('index'))->assertOk()->assertSee('Repasses dos apps');

        Livewire::test(ListIntegracaoRepasses::class)
            ->assertCanSeeTableRecords([$rascunho, $confirmado, $deOutroCanal])
            ->assertTableColumnStateSet('comissao_e_taxas', 60.0, $rascunho)
            ->assertTableFilterExists('canal_id', fn (SelectFilter $filtro): bool => $filtro->getOptions() === [$this->canal->id => 'AppX', $outroCanal->id => 'AppY'])
            ->filterTable('canal_id', $outroCanal->id)
            ->assertCanSeeTableRecords([$deOutroCanal])
            ->assertCanNotSeeTableRecords([$rascunho, $confirmado])
            ->resetTableFilters()
            ->filterTable('status', StatusRepasseApp::CONFIRMADO->value)
            ->assertCanSeeTableRecords([$confirmado])
            ->assertCanNotSeeTableRecords([$rascunho, $deOutroCanal])
            ->resetTableFilters()
            ->filterTable('periodo', ['de' => '2026-12-05', 'ate' => '2026-12-10'])
            ->assertCanSeeTableRecords([$rascunho, $confirmado])
            ->assertCanNotSeeTableRecords([$deOutroCanal]);
    }

    public function test_novo_repasse_por_totais_monta_o_rascunho_e_leva_a_pagina_do_repasse(): void
    {
        $pagina = Livewire::test(CreateIntegracaoRepasse::class)
            ->fillForm([
                'canal_id' => $this->canal->id,
                'periodo_inicio' => '2026-12-07',
                'periodo_fim' => '2026-12-13',
                'modo' => ModoRepasseApp::TOTAIS->value,
                'bruto' => '150,00',
                'comissao' => '18,00',
                'taxas' => '2,00',
                'liquido' => '130,00',
                'data_credito' => '2026-12-14',
                'conta_destino_id' => $this->banco->id,
            ])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertNotified('Repasse montado');

        $repasse = IntegracaoRepasse::sole();
        $pagina->assertRedirect(IntegracaoRepasseResource::getUrl('view', ['record' => $repasse]));

        $this->assertSame(StatusRepasseApp::RASCUNHO, $repasse->status);
        $this->assertSame(ModoRepasseApp::TOTAIS, $repasse->modo);
        $this->assertSame('150.00', $repasse->valor_bruto_informado);
        $this->assertSame('18.00', $repasse->valor_comissao);
        $this->assertSame('2.00', $repasse->valor_taxas);
        $this->assertSame('130.00', $repasse->valor_liquido);
        $this->assertSame('2026-12-14', $repasse->data_credito->toDateString());
        $this->assertSame($this->banco->id, $repasse->conta_destino_id);
        $this->assertEqualsCanonicalizing(['A-1', 'A-2'], $repasse->itens->pluck('id_externo')->all());

        $this->get(IntegracaoRepasseResource::getUrl('view', ['record' => $repasse]))
            ->assertOk()
            ->assertSee('Pendências para confirmar')
            ->assertSee('ainda não foi contabilizada');
    }

    public function test_novo_repasse_sem_pedidos_no_periodo_nao_avanca(): void
    {
        Livewire::test(CreateIntegracaoRepasse::class)
            ->fillForm([
                'canal_id' => $this->canal->id,
                'periodo_inicio' => '2026-11-02',
                'periodo_fim' => '2026-11-08',
                'modo' => ModoRepasseApp::TOTAIS->value,
                'bruto' => '150,00',
                'comissao' => '18,00',
                'taxas' => '0,00',
                'liquido' => '132,00',
                'data_credito' => '2026-12-14',
                'conta_destino_id' => $this->banco->id,
            ])
            ->assertSchemaComponentStateSet('previa', 'Nenhum pedido concluído sem repasse no período.')
            ->call('create')
            ->assertHasFormErrors(['periodo_fim'])
            ->assertSee('Nenhum pedido concluído sem repasse no período: não há o que repassar.');

        $this->assertSame(0, IntegracaoRepasse::count());
    }

    public function test_novo_repasse_com_rascunho_do_mesmo_periodo_mostra_o_link_e_nao_cria_outro(): void
    {
        $existente = app(MontadorRepasse::class)->montar($this->canal, '2026-12-07', '2026-12-13');

        Livewire::test(CreateIntegracaoRepasse::class)
            ->fillForm([
                'canal_id' => $this->canal->id,
                'periodo_inicio' => '2026-12-07',
                'periodo_fim' => '2026-12-13',
                'modo' => ModoRepasseApp::TOTAIS->value,
                'bruto' => '150,00',
                'comissao' => '18,00',
                'taxas' => '0,00',
                'liquido' => '132,00',
                'data_credito' => '2026-12-14',
                'conta_destino_id' => $this->banco->id,
            ])
            ->assertSee("Já existe o rascunho #{$existente->id} deste canal e período")
            ->assertSee(IntegracaoRepasseResource::getUrl('view', ['record' => $existente]))
            ->call('create')
            ->assertHasFormErrors(['periodo_fim']);

        $this->assertSame(1, IntegracaoRepasse::count());
        $this->assertNull($existente->fresh()->valor_bruto_informado);
    }

    public function test_conferencia_lista_os_pedidos_que_ficam_para_o_proximo_repasse(): void
    {
        $this->pedidoRetirado(30.00, 'A-3');
        $repasse = $this->repassePorTotais();
        app(MontadorRepasse::class)->tratar($repasse->itens->firstWhere('id_externo', 'A-3'), 'remover');

        $this->get(IntegracaoRepasseResource::getUrl('view', ['record' => $repasse]))
            ->assertOk()
            ->assertSee('1: A-3.');
        $this->assertSame('12: P-1, P-2, P-3, P-4, P-5, P-6, P-7, P-8, P-9, P-10 e mais 2.', IntegracaoRepasseInfolist::resumoDosPendentes(array_map(fn (int $i): string => "P-{$i}", range(1, 12))));
    }

    public function test_linha_ja_repassada_so_aceita_ajuste_com_justificativa_e_aparece_no_modal(): void
    {
        $this->contabilizar(150.00);
        $primeiro = $this->repassePorTotais();
        app(ConfirmacaoRepasse::class)->confirmar($primeiro, $this->usuario);
        $this->pedidoRetirado(30.00, 'A-3', criadoEm: '2026-12-09 20:00:00');
        $this->contabilizar(30.00);
        $montador = app(MontadorRepasse::class);
        $segundo = $montador->montar($this->canal, '2026-12-07', '2026-12-13');
        $caminho = tempnam(sys_get_temp_dir(), 'repasse').'.csv';
        file_put_contents($caminho, "pedido;bruto;comissao;liquido\nA-3;30,00;3,60;26,40\nA-1;100,00;12,00;88,00\n");
        $segundo = $montador->importarPlanilha($segundo, $caminho)->repasse;
        unlink($caminho);
        $montador->informarCredito($segundo, today(), $this->banco);
        $linha = $segundo->itens->firstWhere('id_externo', 'A-1');

        $this->linhas($segundo)
            ->assertSee("Já repassado (repasse #{$primeiro->id})")
            ->callAction(TestAction::make('aceitarAjuste')->table($linha), ['justificativa' => ''])
            ->assertHasActionErrors(['justificativa' => 'required']);

        $this->assertNull($linha->fresh()->tratamento);

        $this->linhas($segundo)
            ->callAction(TestAction::make('aceitarAjuste')->table($linha), ['justificativa' => 'o app pagou de novo'])
            ->assertHasNoActionErrors()
            ->assertNotified('Diferença aceita como ajuste');

        $this->assertSame('o app pagou de novo', $linha->fresh()->justificativa);

        $this->pagina($segundo)
            ->mountAction('confirmar')
            ->assertMountedActionModalSee("A linha A-1 já entrou no repasse #{$primeiro->id} e foi aceita de novo como ajuste (R$ 100,00).")
            ->assertMountedActionModalSee('passam de 5% da venda dos pedidos');
    }

    public function test_canal_da_url_pre_escolhe_o_canal_e_sugere_periodo_e_conta(): void
    {
        $this->get(IntegracaoRepasseResource::getUrl('create', ['canal' => $this->canal->id]))->assertOk();

        Livewire::withQueryParams(['canal' => $this->canal->id])
            ->test(CreateIntegracaoRepasse::class)
            ->assertSchemaStateSet([
                'canal_id' => $this->canal->id,
                'periodo_inicio' => '2026-12-08',
                'periodo_fim' => '2026-12-13',
                'conta_destino_id' => $this->banco->id,
            ]);
    }

    public function test_novo_repasse_por_planilha_importa_guarda_o_arquivo_e_mostra_a_divergencia(): void
    {
        $pagina = Livewire::test(CreateIntegracaoRepasse::class)
            ->fillForm([
                'canal_id' => $this->canal->id,
                'periodo_inicio' => '2026-12-07',
                'periodo_fim' => '2026-12-13',
                'modo' => ModoRepasseApp::PLANILHA->value,
                'planilha' => UploadedFile::fake()->create('extrato.csv', 1, 'text/csv'),
                'data_credito' => '2026-12-14',
                'conta_destino_id' => $this->banco->id,
            ]);

        $this->comPlanilha($pagina, [
            ['pedido', 'bruto', 'comissao', 'liquido'],
            ['A-1', '100,00', '12,00', '88,00'],
            ['A-2', '55,00', '6,60', '48,40'],
        ])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertNotified('Repasse montado');

        $repasse = IntegracaoRepasse::sole();
        $this->assertSame(ModoRepasseApp::PLANILHA, $repasse->modo);
        $this->assertSame('155.00', $repasse->valor_bruto_informado);
        $this->assertSame('136.40', $repasse->valor_liquido);
        $this->assertNotNull($repasse->arquivo);
        Storage::disk('local')->assertExists($repasse->arquivo);
        $this->assertStringStartsWith('integracao/repasses/', $repasse->arquivo);
        $this->assertSame(SituacaoItemRepasse::CONFERIDO, $repasse->itens->firstWhere('id_externo', 'A-1')->situacao);
        $this->assertSame(SituacaoItemRepasse::DIVERGENTE, $repasse->itens->firstWhere('id_externo', 'A-2')->situacao);

        $this->pagina($repasse)
            ->assertSee('Divergências sem tratamento')
            ->assertSee('Há 1 divergência sem tratamento (A-2)')
            ->callAction('baixarPlanilha')
            ->assertFileDownloaded("repasse-{$repasse->id}.csv");

        $arquivo = $repasse->arquivo;
        $this->linhas($repasse)->callAction(TestAction::make('tirarDoRepasse')->table($repasse->itens->firstWhere('id_externo', 'A-2')));
        $this->assertSame('100.00', $repasse->fresh()->valor_bruto_informado);

        $this->pagina($repasse)
            ->callAction('refazerConferencia', [
                'modo' => ModoRepasseApp::PLANILHA->value,
                'data_credito' => '2026-12-14',
                'conta_destino_id' => $this->banco->id,
            ])
            ->assertHasNoActionErrors()
            ->assertNotified('Conferência refeita');

        $repasse->refresh();
        $this->assertSame($arquivo, $repasse->arquivo, 'Sem planilha nova, confere de novo a mesma.');
        $this->assertSame('155.00', $repasse->valor_bruto_informado);
        $this->assertNull($repasse->itens->firstWhere('id_externo', 'A-2')->tratamento);
    }

    public function test_refazer_com_planilha_nova_apaga_a_anterior_mesmo_com_o_repasse_desatualizado(): void
    {
        $dados = fn (string $conteudo): array => [
            'modo' => ModoRepasseApp::PLANILHA->value,
            'planilha' => UploadedFile::fake()->createWithContent('extrato.csv', $conteudo),
            'data_credito' => '2026-12-14',
            'conta_destino_id' => $this->banco->id,
        ];
        $desatualizado = app(MontadorRepasse::class)->montar($this->canal, '2026-12-07', '2026-12-13');
        $this->assertNull($desatualizado->arquivo);

        $primeira = ExtratoDoRepasse::montarEAplicar($this->canal, '2026-12-07', '2026-12-13', $dados("pedido;bruto;comissao;liquido\nA-1;100,00;12,00;88,00\n"), $desatualizado)->repasse->arquivo;
        Storage::disk('local')->assertExists($primeira);

        $segunda = ExtratoDoRepasse::montarEAplicar($this->canal, '2026-12-07', '2026-12-13', $dados("pedido;bruto;comissao;liquido\nA-1;100,00;12,00;88,00\nA-2;50,00;6,00;44,00\n"), $desatualizado)->repasse->arquivo;

        $this->assertNotSame($primeira, $segunda);
        Storage::disk('local')->assertMissing($primeira);
        Storage::disk('local')->assertExists($segunda);
        $this->assertSame([$segunda], Storage::disk('local')->allFiles('integracao/repasses'));
    }

    public function test_planilha_sem_coluna_obrigatoria_nao_cria_nada_e_avisa(): void
    {
        $pagina = Livewire::test(CreateIntegracaoRepasse::class)
            ->fillForm([
                'canal_id' => $this->canal->id,
                'periodo_inicio' => '2026-12-07',
                'periodo_fim' => '2026-12-13',
                'modo' => ModoRepasseApp::PLANILHA->value,
                'planilha' => UploadedFile::fake()->create('extrato.csv', 1, 'text/csv'),
                'data_credito' => '2026-12-14',
                'conta_destino_id' => $this->banco->id,
            ]);

        $this->comPlanilha($pagina, [['pedido', 'bruto', 'liquido'], ['A-1', '100,00', '88,00']])
            ->call('create')
            ->assertNotified('Não foi possível montar o repasse')
            ->assertNoRedirect();

        $this->assertSame(0, IntegracaoRepasse::count());
        $this->assertSame([], Storage::disk('local')->allFiles('integracao/repasses'));
    }

    public function test_divergencia_se_trata_pela_acao_da_linha(): void
    {
        $repasse = $this->repassePorTotais(bruto: 160.00, liquido: 140.00);
        $diferenca = $repasse->itens->first->ehDiferencaDeTotal();
        $pedido = $repasse->itens->firstWhere('id_externo', 'A-1');

        $this->linhas($repasse)
            ->assertActionVisible(TestAction::make('aceitarAjuste')->table($diferenca))
            ->assertActionHidden(TestAction::make('tirarDoRepasse')->table($diferenca))
            ->assertActionHidden(TestAction::make('aceitarAjuste')->table($pedido))
            ->assertActionVisible(TestAction::make('tirarDoRepasse')->table($pedido))
            ->assertActionHidden(TestAction::make('desfazerTratamento')->table($diferenca))
            ->callAction(TestAction::make('aceitarAjuste')->table($diferenca))
            ->assertNotified('Diferença aceita como ajuste')
            ->assertDispatched('repasse-atualizado');

        $diferenca->refresh();
        $this->assertSame(SituacaoItemRepasse::AJUSTADO, $diferenca->situacao);
        $this->assertSame(TratamentoItemRepasse::AJUSTE, $diferenca->tratamento);
        $this->assertSame('10.00', $repasse->fresh()->valor_ajustes);

        $this->linhas($repasse->fresh())
            ->assertActionVisible(TestAction::make('desfazerTratamento')->table($diferenca))
            ->callAction(TestAction::make('desfazerTratamento')->table($diferenca))
            ->assertNotified('Tratamento desfeito');

        $this->assertSame(SituacaoItemRepasse::DIVERGENTE, $diferenca->fresh()->situacao);
        $this->assertNull($diferenca->fresh()->tratamento);
    }

    public function test_confirmar_lanca_comissao_transfere_o_liquido_e_marca_os_pedidos(): void
    {
        $this->contabilizar(150.00);
        $repasse = $this->repassePorTotais();

        $this->pagina($repasse)
            ->assertActionVisible('confirmar')
            ->assertActionHidden('estornar')
            ->mountAction('confirmar')
            ->assertMountedActionModalSee('Comissão e taxas: R$ 20,00')
            ->assertMountedActionModalSee('Transferência do líquido: R$ 130,00 de A receber – AppX para Banco em 14/12/2026.')
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Repasse confirmado');

        $repasse->refresh();
        $this->assertSame(StatusRepasseApp::CONFIRMADO, $repasse->status);
        $this->assertSame($this->usuario->id, $repasse->confirmado_por);
        $comissao = $repasse->lancamentos->sole();
        $this->assertSame('20.00', $comissao->valor);
        $this->assertSame(StatusLancamento::Pago, $comissao->status);
        $this->assertSame($this->planoComissao->id, $comissao->plano_despesa_id);
        $this->assertSame(['130.00'], MovimentacaoFinanceira::where('transferencia_uuid', $repasse->transferencia_uuid)->pluck('valor')->unique()->values()->all());
        $this->assertSame(0.0, $this->saldo($this->contaAReceber));
        $this->assertSame(130.0, $this->saldo($this->banco));
        $this->assertSame($repasse->id, $this->primeiro->fresh()->repasse_id);
        $this->assertSame($repasse->id, $this->segundo->fresh()->repasse_id);

        $this->get(IntegracaoRepasseResource::getUrl('view', ['record' => $repasse]))
            ->assertOk()
            ->assertSee('R$ 130,00 de A receber – AppX para Banco em 14/12/2026.')
            ->assertSee('Confere.')
            ->assertSee('Comissão e taxas AppX');

        $this->linhas($repasse)
            ->assertActionHidden(TestAction::make('tirarDoRepasse')->table($repasse->itens->first()));
    }

    public function test_confirmar_com_pendencia_notifica_e_nao_lanca_nada(): void
    {
        $repasse = $this->repassePorTotais();

        $this->pagina($repasse)
            ->mountAction('confirmar')
            ->assertMountedActionModalSee('ainda não foi contabilizada')
            ->callMountedAction()
            ->assertNotified('O repasse não foi confirmado');

        $this->assertSame(StatusRepasseApp::RASCUNHO, $repasse->fresh()->status);
        $this->assertSame(0, Lancamento::whereNotNull('integracao_repasse_id')->count());
        $this->assertSame(0, MovimentacaoFinanceira::whereNotNull('transferencia_uuid')->count());
        $this->assertSame(0, PedidoExterno::whereNotNull('repasse_id')->count());
    }

    public function test_estornar_exige_motivo_e_desfaz_o_repasse(): void
    {
        $this->contabilizar(150.00);
        $repasse = $this->repassePorTotais();
        app(ConfirmacaoRepasse::class)->confirmar($repasse, $this->usuario);

        $this->pagina($repasse)
            ->assertActionHidden('confirmar')
            ->assertActionHidden('refazerConferencia')
            ->assertActionVisible('estornar')
            ->callAction('estornar', ['motivo' => ''])
            ->assertHasActionErrors(['motivo' => 'required']);

        $this->assertSame(StatusRepasseApp::CONFIRMADO, $repasse->fresh()->status);

        $this->pagina($repasse)
            ->callAction('estornar', ['motivo' => 'Extrato com o valor errado'])
            ->assertHasNoActionErrors()
            ->assertNotified('Repasse estornado');

        $repasse->refresh();
        $this->assertSame(StatusRepasseApp::ESTORNADO, $repasse->status);
        $this->assertSame('Extrato com o valor errado', $repasse->motivo_estorno);
        $this->assertSame($this->usuario->id, $repasse->estornado_por);
        $this->assertSame(StatusLancamento::Cancelado, $repasse->lancamentos->sole()->status);
        $this->assertSame(150.0, $this->saldo($this->contaAReceber));
        $this->assertSame(0.0, $this->saldo($this->banco));
        $this->assertNull($this->primeiro->fresh()->repasse_id);

        $this->get(IntegracaoRepasseResource::getUrl('view', ['record' => $repasse]))
            ->assertOk()
            ->assertSee('Extrato com o valor errado')
            ->assertSee('(estornada).');
    }

    public function test_refazer_conferencia_troca_os_totais(): void
    {
        $repasse = $this->repassePorTotais(bruto: 160.00, liquido: 140.00);
        $this->assertNotNull($repasse->itens->first->ehDiferencaDeTotal());

        $this->pagina($repasse)
            ->callAction('refazerConferencia', [
                'modo' => ModoRepasseApp::TOTAIS->value,
                'bruto' => '150,00',
                'comissao' => '18,00',
                'taxas' => '2,00',
                'liquido' => '130,00',
                'data_credito' => '2026-12-15',
                'conta_destino_id' => $this->banco->id,
            ])
            ->assertHasNoActionErrors()
            ->assertNotified('Conferência refeita');

        $repasse->refresh();
        $this->assertSame('150.00', $repasse->valor_bruto_informado);
        $this->assertSame('2026-12-15', $repasse->data_credito->toDateString());
        $this->assertNull($repasse->itens->first->ehDiferencaDeTotal());
    }

    public function test_rascunho_pode_ser_apagado_e_confirmado_nao(): void
    {
        $rascunho = $this->repassePorTotais();

        $this->pagina($rascunho)
            ->callAction(DeleteAction::class)
            ->assertRedirect(IntegracaoRepasseResource::getUrl('index'));

        $this->assertModelMissing($rascunho);
        $this->assertSame(0, IntegracaoRepasseItem::count());

        $confirmado = IntegracaoRepasse::factory()->doCanal($this->canal)->confirmado()->create();

        $this->pagina($confirmado)->assertActionHidden(DeleteAction::class);
        Livewire::test(ListIntegracaoRepasses::class)
            ->assertActionHidden(TestAction::make('delete')->table($confirmado));

        $gerente = User::factory()->gerente()->create(['name_first' => 'Gerente 2']);
        $this->assertFalse($gerente->can('delete', $confirmado));
        $this->assertTrue($gerente->can('delete', IntegracaoRepasse::factory()->doCanal($this->canal)->create()));
    }

    public function test_quem_nao_tem_confirmar_nem_estornar_nao_ve_nem_executa(): void
    {
        $this->contabilizar(150.00);
        $rascunho = $this->repassePorTotais();
        $confirmado = IntegracaoRepasse::factory()->doCanal($this->canal)->confirmado()->create();
        $gerente = $this->gerenteSem('confirmar:integracao_repasse', 'estornar:integracao_repasse');

        $this->get(IntegracaoRepasseResource::getUrl('view', ['record' => $rascunho]))->assertOk();

        $this->pagina($rascunho)
            ->assertActionHidden('confirmar')
            ->assertActionVisible('refazerConferencia');
        $this->pagina($confirmado)->assertActionHidden('estornar');

        $this->assertFalse($gerente->can('confirmar', $rascunho));
        $this->assertFalse($gerente->can('estornar', $confirmado));
        $this->assertTrue($gerente->can('update', $rascunho));
    }

    public function test_usuario_sem_permissao_nao_acessa_as_telas(): void
    {
        $this->actingAs(User::factory()->atendente()->create(['name_first' => 'Atendente']));

        $this->get(IntegracaoRepasseResource::getUrl('index'))->assertForbidden();
        $this->get(IntegracaoRepasseResource::getUrl('create'))->assertForbidden();
    }
}

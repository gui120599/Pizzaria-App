<?php

namespace Tests\Feature;

use App\Enums\ProdutoTipoEnum;
use App\Exceptions\NfeIoException;
use App\Filament\Resources\Vendas\Pages\ListVendas;
use App\Filament\Resources\Vendas\Tables\Actions\ConferirNfceNaSefazAction;
use App\Models\Categoria;
use App\Models\Empresa;
use App\Models\ItensVenda;
use App\Models\NfEmissao;
use App\Models\Produto;
use App\Models\User;
use App\Models\Venda;
use App\Services\Nfe\ConferenciaFiscalVendaService;
use App\Services\Nfe\ConferenciaSefazNfceService;
use App\Services\Nfe\NfNumeracaoService;
use App\Services\Nfe\ReenvioNfeService;
use App\Services\NfeIoService;
use App\Services\Sefaz\Contracts\SefazClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Support\FakeSefazClient;
use Tests\TestCase;

/**
 * Motivo da rejeição vindo da NFe.io (lastEvents) e reemissão com novo número
 * quando a SEFAZ recusa por duplicidade de número.
 */
class NfeRejeicaoDuplicidadeTest extends TestCase
{
    use RefreshDatabase;

    private const URL_EMISSAO = 'api.nfse.io/v2/companies/company-teste/consumerinvoices';

    /** @var array<string, array<string, mixed>> respostas da NFe.io por URL (sem o https://), trocáveis no meio do teste */
    private array $respostas = [];

    private const CHAVE_DUPLICADA = '52261211222333000181650010000000071000000077';

    private const MOTIVO_DUPLICIDADE = 'Rejeicao: Duplicidade de NF-e, com diferenca na Chave de Acesso [chNFe:'.self::CHAVE_DUPLICADA.']';

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->admin()->create(['name_first' => 'Ana', 'name' => 'Ana']));

        Empresa::create([
            'empresa_razao_social' => 'Pizzaria Teste LTDA',
            'empresa_cnpj' => '11222333000181',
            'empresa_api_nfeio_company_id' => 'company-teste',
            'empresa_api_nfeio_apikey' => 'chave-teste',
        ]);

        Http::preventStrayRequests();
        Http::fake(function ($request) {
            $url = preg_replace('#^https://#', '', $request->url());

            // Listagem (GET com query string): uma resposta por teste em $respostas['lista'].
            if (str_contains($url, 'consumerinvoices?')) {
                return Http::response($this->respostas['lista'] ?? ['consumerInvoices' => [], 'hasMore' => false]);
            }

            return Http::response($this->respostas[$url] ?? ['message' => 'sem fake'], isset($this->respostas[$url]) ? 200 : 500);
        });

        $this->app->instance(SefazClient::class, $this->sefaz = new FakeSefazClient);
    }

    private FakeSefazClient $sefaz;

    private function venda(): Venda
    {
        $categoria = Categoria::firstOrCreate(['categoria_nome' => 'Geral']);
        $produto = Produto::firstOrCreate(['produto_descricao' => 'Calabresa'], ['produto_categoria_id' => $categoria->id, 'produto_tipo' => ProdutoTipoEnum::PRODUZIDO->value, 'produto_preco_venda' => 40, 'produto_codigo_NCM' => '19059090', 'produto_CFOP' => '5102', 'produto_CSOSN' => '102', 'produto_unidade_comercial' => 'UN']);

        $venda = Venda::create([
            'venda_status' => 'FINALIZADA',
            'venda_valor_total' => 40,
            'venda_valor_pago' => 40,
            'venda_datahora_iniciada' => now(),
            'venda_datahora_finalizada' => now(),
        ]);
        ItensVenda::create(['item_numero' => 1, 'item_venda_venda_id' => $venda->id, 'item_venda_produto_id' => $produto->id, 'item_venda_quantidade' => 1, 'item_venda_quantidade_tributavel' => 1, 'item_venda_valor_unitario' => 40, 'item_venda_valor' => 40, 'item_venda_status' => 'INSERIDO']);

        return $venda;
    }

    /** Venda já enviada (inv-1) e recusada pela SEFAZ por duplicidade, como fica depois do "Atualizar status". */
    private function vendaRecusadaPorDuplicidade(): Venda
    {
        $this->respostas = [
            self::URL_EMISSAO => ['id' => 'inv-1', 'status' => 'Processing'],
            self::URL_EMISSAO.'/inv-1' => $this->retornoComErro(self::MOTIVO_DUPLICIDADE),
        ];

        // Número 7: o da chave CHAVE_DUPLICADA.
        app(NfNumeracaoService::class)->definirUltimoNumero(6);
        $venda = $this->venda();
        app(NfeIoService::class)->emitir($venda);
        app(NfeIoService::class)->sincronizarStatusLocal($venda->fresh());

        return $venda->fresh();
    }

    /** @return array<string, mixed> */
    private function retornoComErro(string $mensagem): array
    {
        return [
            'id' => 'inv-1',
            'status' => 'Error',
            'lastEvents' => [
                'events' => [
                    ['type' => 'AuthorizationWithFailed', 'sequence' => 4, 'data' => ['status' => 'BadRequest', 'message' => $mensagem]],
                    ['type' => 'InvoiceXmlSigned', 'sequence' => 3, 'data' => []],
                ],
                'hasMore' => false,
            ],
        ];
    }

    public function test_atualizar_status_grava_o_motivo_da_rejeicao(): void
    {
        $venda = $this->vendaRecusadaPorDuplicidade();

        $this->assertSame('Error', $venda->venda_status_nfe);
        $this->assertSame(self::MOTIVO_DUPLICIDADE, $venda->nfEmissaoAtual->motivo_rejeicao);
        $this->assertTrue($venda->nfEmissaoAtual->rejeitadaPorDuplicidade());
        $this->assertSame(self::CHAVE_DUPLICADA, $venda->nfEmissaoAtual->chaveDaDuplicidade());
    }

    public function test_nota_autorizada_nao_guarda_falha_antiga_do_historico(): void
    {
        $this->assertNull(NfEmissao::motivoDoRetorno([
            'status' => 'Issued',
            'lastEvents' => ['events' => [['type' => 'SendSignedBatchFailed', 'data' => ['message' => 'Connection refused']]]],
        ]));
    }

    public function test_webhook_de_erro_grava_o_motivo(): void
    {
        $this->respostas = [self::URL_EMISSAO => ['id' => 'inv-1', 'status' => 'Processing']];
        $venda = $this->venda();
        app(NfeIoService::class)->emitir($venda);

        $this->postJson('/api/webhook/nfe-status', ['action' => 'issued_error'] + $this->retornoComErro('Rejeicao: NCM inexistente'));

        $this->assertSame('Error', $venda->fresh()->venda_status_nfe);
        $this->assertSame('Rejeicao: NCM inexistente', $venda->fresh()->nfEmissaoAtual->motivo_rejeicao);
    }

    public function test_reenvio_comum_fica_bloqueado_na_duplicidade(): void
    {
        $venda = $this->vendaRecusadaPorDuplicidade();

        $this->assertStringContainsString('Reemitir com novo número', app(ReenvioNfeService::class)->motivoBloqueio($venda));
    }

    public function test_reemitir_marca_o_numero_como_ocupado_e_envia_com_o_proximo(): void
    {
        $venda = $this->vendaRecusadaPorDuplicidade();
        $emissaoRecusada = $venda->nfEmissaoAtual;

        $this->respostas = [
            self::URL_EMISSAO => ['id' => 'inv-2', 'status' => 'Processing'],
            self::URL_EMISSAO.'/inv-2' => ['id' => 'inv-2', 'status' => 'Processing'],
        ];

        app(ReenvioNfeService::class)->reemitirComNovoNumero($venda);

        $venda->refresh();
        $this->assertSame(NfEmissao::STATUS_NUMERO_DUPLICADO, $emissaoRecusada->fresh()->status);
        $this->assertSame($emissaoRecusada->numero + 1, $venda->nfEmissaoAtual->numero);
        $this->assertSame('inv-2', $venda->venda_id_nfe);
        $this->assertSame('Processing', $venda->venda_status_nfe);
        // Número ocupado na SEFAZ não é lacuna a inutilizar.
        $this->assertFalse(NfEmissao::pendentesInutilizacao()->whereKey($emissaoRecusada->id)->exists());
    }

    public function test_reemitir_pela_tabela_pode_avancar_a_numeracao(): void
    {
        $venda = $this->vendaRecusadaPorDuplicidade();

        $this->respostas = [
            self::URL_EMISSAO => ['id' => 'inv-2', 'status' => 'Processing'],
            self::URL_EMISSAO.'/inv-2' => ['id' => 'inv-2', 'status' => 'Processing'],
        ];

        Livewire::test(ListVendas::class)
            ->assertTableActionVisible('reemitirComNovoNumero', $venda)
            ->assertTableActionHidden('enviarNfe', $venda)
            ->callTableAction('reemitirComNovoNumero', $venda, data: ['novo_ultimo_numero' => 500])
            ->assertNotified();

        $this->assertSame(501, $venda->fresh()->nfEmissaoAtual->numero);
    }

    public function test_reemitir_recusa_venda_sem_rejeicao_de_duplicidade(): void
    {
        $this->respostas = [
            self::URL_EMISSAO => ['id' => 'inv-1', 'status' => 'Processing'],
            self::URL_EMISSAO.'/inv-1' => $this->retornoComErro('Rejeicao: NCM inexistente'),
        ];
        $venda = $this->venda();
        app(NfeIoService::class)->emitir($venda);
        app(NfeIoService::class)->sincronizarStatusLocal($venda->fresh());

        $this->expectException(NfeIoException::class);

        app(ReenvioNfeService::class)->reemitirComNovoNumero($venda->fresh());
    }

    public function test_conferencia_grava_o_motivo_e_libera_a_reemissao(): void
    {
        $this->respostas = [self::URL_EMISSAO => ['id' => 'inv-1', 'status' => 'Processing']];
        $venda = $this->venda();
        app(NfeIoService::class)->emitir($venda);
        $venda->update(['venda_status_nfe' => 'Error']);
        $this->respostas[self::URL_EMISSAO.'/inv-1'] = $this->retornoComErro(self::MOTIVO_DUPLICIDADE);

        $this->assertSame(self::MOTIVO_DUPLICIDADE, app(ConferenciaFiscalVendaService::class)->retornoSefaz($venda->fresh()));

        Livewire::test(ListVendas::class)->assertTableActionVisible('reemitirComNovoNumero', $venda);
    }

    /** A 1ª tentativa (inv-0) com o número da venda: a chave da rejeição de duplicidade é a dela. */
    private function comPrimeiraTentativa(int $numero, string $status = 'Error'): void
    {
        $this->respostas['lista'] = ['hasMore' => false, 'consumerInvoices' => [
            ['id' => 'inv-1', 'serie' => 1, 'number' => $numero, 'status' => 'Error', 'authorization' => ['accessKey' => '52261211222333000181650010000000071999999990'], 'totals' => ['icms' => ['invoiceAmount' => 40]]],
            ['id' => 'inv-0', 'serie' => 1, 'number' => $numero, 'status' => $status, 'authorization' => ['accessKey' => self::CHAVE_DUPLICADA], 'totals' => ['icms' => ['invoiceAmount' => 40]]],
        ]];
    }

    public function test_conferir_na_sefaz_registra_a_nota_autorizada_da_propria_venda(): void
    {
        $venda = $this->vendaRecusadaPorDuplicidade();
        $this->comPrimeiraTentativa($venda->nfEmissaoAtual->numero);
        $this->sefaz->comSituacao(self::CHAVE_DUPLICADA, '100', 'Autorizado o uso da NF-e', '152261289479896');

        Livewire::test(ListVendas::class)
            ->assertTableActionVisible(ConferirNfceNaSefazAction::NAME, $venda)
            ->callTableAction(ConferirNfceNaSefazAction::NAME, $venda)
            ->assertNotified('NFC-e nº '.$venda->nfEmissaoAtual->numero.' registrada como autorizada');

        $venda->refresh();
        $emissao = $venda->nfEmissaoAtual;
        $this->assertSame('inv-0', $venda->venda_id_nfe);
        $this->assertSame('Issued', $venda->venda_status_nfe);
        $this->assertSame(NfEmissao::STATUS_AUTORIZADA, $emissao->status);
        $this->assertSame(self::CHAVE_DUPLICADA, $emissao->chave_acesso);
        $this->assertSame('152261289479896', $emissao->protocolo_autorizacao);
        $this->assertNull($emissao->motivo_rejeicao);
    }

    public function test_reemitir_e_recusado_quando_a_nota_ja_esta_autorizada_na_sefaz(): void
    {
        $venda = $this->vendaRecusadaPorDuplicidade();
        $this->comPrimeiraTentativa($venda->nfEmissaoAtual->numero);
        $this->sefaz->comSituacao(self::CHAVE_DUPLICADA, '100', 'Autorizado o uso da NF-e', '152261289479896');

        try {
            app(ReenvioNfeService::class)->reemitirComNovoNumero($venda);
            $this->fail('Deveria recusar a reemissão.');
        } catch (NfeIoException $e) {
            $this->assertStringContainsString('já está autorizada na SEFAZ', $e->getMessage());
        }

        $this->assertSame(NfEmissao::STATUS_COM_ERRO[0], $venda->fresh()->nfEmissaoAtual->status);
    }

    public function test_conferir_sem_nota_autorizada_nao_registra_nada(): void
    {
        $venda = $this->vendaRecusadaPorDuplicidade();
        $this->comPrimeiraTentativa($venda->nfEmissaoAtual->numero);

        Livewire::test(ListVendas::class)
            ->mountTableAction(ConferirNfceNaSefazAction::NAME, $venda)
            ->assertMountedActionModalSee('o número continua livre');

        $this->assertSame('Error', $venda->fresh()->nfEmissaoAtual->status);
        $this->assertContains(self::CHAVE_DUPLICADA, $this->sefaz->situacoesConsultadas);
    }

    public function test_chave_de_outro_numero_nao_e_registrada(): void
    {
        $venda = $this->vendaRecusadaPorDuplicidade();

        $this->expectException(NfeIoException::class);

        app(ConferenciaSefazNfceService::class)->registrarAutorizada($venda->nfEmissaoAtual, ['chave' => '52261211222333000181650010000009991000000077', 'protocolo' => '1', 'nfeio_id' => null]);
    }
}

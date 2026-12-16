<?php

namespace Tests\Feature;

use App\Filament\Pages\ConsultaNfeIo;
use App\Filament\Resources\NotasFiscais\Pages\ManageNotasFiscais;
use App\Models\Empresa;
use App\Models\NfEmissao;
use App\Models\NfNumeracao;
use App\Models\User;
use App\Models\Venda;
use App\Services\Sefaz\Contracts\SefazClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Support\FakeSefazClient;
use Tests\TestCase;

/**
 * Resource "Notas fiscais (NFC-e)" (nf_emissoes) e a consulta direta na NFe.io.
 */
class NotasFiscaisNfceTest extends TestCase
{
    use RefreshDatabase;

    private const CHAVE = '52261211222333000181650010000000101000000107';

    protected function setUp(): void
    {
        parent::setUp();

        Empresa::create([
            'empresa_razao_social' => 'Pizzaria Teste LTDA',
            'empresa_cnpj' => '11222333000181',
            'empresa_api_nfeio_company_id' => 'company-teste',
            'empresa_api_nfeio_apikey' => 'chave-teste',
            'empresa_api_nfeio_ambiente' => 'production',
        ]);

        Http::preventStrayRequests();
    }

    private function emissao(int $numero, string $status, ?string $nfeioId = null): NfEmissao
    {
        $numeracao = NfNumeracao::firstOrCreate(
            ['emitente_cnpj' => '11222333000181', 'ambiente' => 'production', 'modelo' => 65, 'serie' => 1],
            ['ultimo_numero' => 20],
        );
        $venda = Venda::create(['venda_status' => 'FINALIZADA', 'venda_valor_total' => 40, 'venda_datahora_finalizada' => now()]);

        return NfEmissao::create([
            'venda_id' => $venda->id,
            'numeracao_id' => $numeracao->id,
            'modelo' => 65,
            'serie' => 1,
            'numero' => $numero,
            'status' => $status,
            'nfeio_id' => $nfeioId,
            'decisao_envio' => NfEmissao::DECISAO_AUTOMATICA,
        ]);
    }

    public function test_lista_as_notas_e_filtra_os_numeros_sem_nota_autorizada(): void
    {
        $this->actingAs(User::factory()->admin()->create(['name_first' => 'Ana']));
        $autorizada = $this->emissao(10, 'Issued');
        $rejeitada = $this->emissao(11, 'Error');
        $cancelada = $this->emissao(12, 'Cancelled');

        Livewire::test(ManageNotasFiscais::class)
            ->assertCanSeeTableRecords([$autorizada, $rejeitada, $cancelada])
            ->assertSee('1 número(s) sem nota autorizada')
            ->filterTable('numero_aberto', true)
            ->assertCanSeeTableRecords([$rejeitada])
            ->assertCanNotSeeTableRecords([$autorizada, $cancelada]);
    }

    public function test_sem_permissao_de_nfe_nao_acessa(): void
    {
        $this->actingAs(User::factory()->create(['name_first' => 'Bia']));

        $this->get(ManageNotasFiscais::getUrl())->assertForbidden();
        $this->get(ConsultaNfeIo::getUrl())->assertForbidden();
    }

    public function test_consulta_lista_da_nfeio_comparando_com_o_registro_local(): void
    {
        $this->actingAs(User::factory()->admin()->create(['name_first' => 'Ana']));
        $this->emissao(10, 'Error', 'inv-10');
        $this->app->instance(SefazClient::class, (new FakeSefazClient)->comSituacao(self::CHAVE, '100', 'Autorizado o uso da NF-e', '152261289479896'));

        Http::fake(['api.nfse.io/*' => Http::response(['hasMore' => false, 'consumerInvoices' => [
            ['id' => 'inv-10', 'serie' => 1, 'number' => 10, 'status' => 'Issued', 'createdOn' => '2026-12-15T23:00:00+00:00', 'authorization' => ['accessKey' => self::CHAVE], 'totals' => ['icms' => ['invoiceAmount' => 40]]],
            ['id' => 'inv-99', 'serie' => 1, 'number' => 99, 'status' => 'Error', 'createdOn' => '2026-12-15T22:00:00+00:00'],
        ]])]);

        Livewire::test(ConsultaNfeIo::class)
            ->assertSee(self::CHAVE)
            ->assertSee('Aqui: Erro')
            ->assertSee('Sem registro aqui')
            ->call('consultarSefaz', self::CHAVE)
            ->assertSee('Autorizado o uso da NF-e')
            ->assertSee('152261289479896');

        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'environment=production') && str_contains($request->url(), 'limit=49'));
    }

    public function test_filtro_por_numero_usa_a_busca_da_api(): void
    {
        $this->actingAs(User::factory()->admin()->create(['name_first' => 'Ana']));
        Http::fake(['api.nfse.io/*' => Http::response(['hasMore' => false, 'consumerInvoices' => []])]);

        Livewire::test(ConsultaNfeIo::class)
            ->set('numero', '32906')
            ->assertSee('Nenhuma NFC-e encontrada');

        Http::assertSent(fn ($request): bool => str_contains(urldecode($request->url()), 'q=number:32906'));
    }
}

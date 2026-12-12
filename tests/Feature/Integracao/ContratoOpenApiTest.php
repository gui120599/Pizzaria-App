<?php

namespace Tests\Feature\Integracao;

use App\Enums\EventoIntegracaoEnum;
use App\Enums\RegraPrecoSaboresEnum;
use App\Http\Controllers\Api\Parceiros\DocumentacaoOpenApiController;
use App\Models\CanalIntegracao;
use App\Models\HorarioFuncionamento;
use App\Models\Pergunta;
use App\Models\Produto;
use App\Services\Integracao\TokenCanalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as Rota;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\CenarioPedidoExterno;
use Tests\TestCase;

/**
 * Teste de contrato (D53 da Fase 4): o docs/api/parceiros-v1.yaml cobre todas
 * as rotas parceiros.v1.* e todos os eventos, e os schemas de resposta batem
 * com as respostas reais (chaves obrigatórias presentes e nenhuma chave fora
 * do documentado). Assim a documentação não fica velha sem ninguém perceber.
 */
class ContratoOpenApiTest extends TestCase
{
    use CenarioPedidoExterno, RefreshDatabase;

    /** @var array<string, mixed> */
    private array $contrato;

    protected function setUp(): void
    {
        parent::setUp();

        $this->contrato = Yaml::parseFile(base_path(DocumentacaoOpenApiController::ARQUIVO));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_o_arquivo_e_openapi_3_1(): void
    {
        $this->assertMatchesRegularExpression('/^3\.1\.\d+$/', (string) $this->contrato['openapi']);
        $this->assertSame('/api/parceiros/v1', $this->contrato['servers'][0]['url']);
    }

    public function test_toda_rota_da_api_de_parceiros_esta_documentada(): void
    {
        $documentadas = [];

        foreach ($this->contrato['paths'] as $caminho => $operacoes) {
            foreach (array_keys($operacoes) as $metodo) {
                $documentadas[] = strtoupper($metodo).' '.$caminho;
            }
        }

        $rotas = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (Rota $rota): bool => str_starts_with((string) $rota->getName(), 'parceiros.v1.'));

        $this->assertNotEmpty($rotas);

        foreach ($rotas as $rota) {
            foreach (array_diff($rota->methods(), ['HEAD']) as $metodo) {
                $this->assertContains("{$metodo} {$this->caminhoDocumentado($rota)}", $documentadas, "Rota {$rota->getName()} sem documentação.");
            }
        }
    }

    public function test_todo_evento_de_webhook_esta_documentado(): void
    {
        foreach (EventoIntegracaoEnum::cases() as $evento) {
            $this->assertArrayHasKey($evento->value, $this->contrato['webhooks'], "Evento {$evento->value} sem documentação.");
        }
    }

    public function test_respostas_reais_seguem_os_schemas_documentados(): void
    {
        $token = $this->montarCenario();

        $this->assertSegueOSchema('/loja', 'get', '200', $this->withToken($token)->getJson('/api/parceiros/v1/loja'));
        $this->assertSegueOSchema('/catalogo', 'get', '200', $this->withToken($token)->getJson('/api/parceiros/v1/catalogo'));

        $criado = $this->withToken($token)->postJson('/api/parceiros/v1/pedidos', $this->pedidoMeioAMeio());
        $this->assertNotEmpty($criado->json('alertas'), 'O cenário precisa de um alerta para conferir o schema Alerta.');
        $this->assertSegueOSchema('/pedidos', 'post', '201', $criado);

        $this->assertSegueOSchema('/pedidos/{id_externo}', 'get', '200', $this->withToken($token)->getJson('/api/parceiros/v1/pedidos/APPX-1'));
    }

    public function test_documentacao_e_publica_sem_token(): void
    {
        $this->get(route('parceiros.openapi'))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/yaml; charset=utf-8')
            ->assertContent(file_get_contents(base_path(DocumentacaoOpenApiController::ARQUIVO)));

        $this->get(route('parceiros.api.docs'))
            ->assertOk()
            ->assertSee('<meta name="robots" content="noindex">', false)
            ->assertSee('https://cdn.redoc.ly/redoc/latest/bundles/redoc.standalone.js', false)
            ->assertSee('spec-url="'.route('parceiros.openapi').'"', false);

        $this->assertDatabaseCount('integracao_mensagens', 0);
    }

    /** Canal aberto com pizza meio a meio (borda e adicional) e bebida; devolve o token. */
    private function montarCenario(): string
    {
        Carbon::setTestNow('2026-12-11 20:00:00');
        HorarioFuncionamento::create([
            'horario_dia_semana' => 5,
            'horario_abertura' => '18:00:00',
            'horario_fechamento' => '23:30:00',
            'horario_ativo' => true,
        ]);

        $this->canal = CanalIntegracao::factory()->create();
        $pizzas = $this->categoriaDeSabores('Pizza Grande', [1, 2], RegraPrecoSaboresEnum::MEDIA);
        Pergunta::factory()->daCategoria($pizzas)->comOpcoes(['Sem borda' => 0, 'Catupiry' => 12.00])
            ->create(['pergunta_texto' => 'Escolha a borda', 'pergunta_minimo' => 1, 'pergunta_maximo' => 1]);
        $calabresa = $this->produto($pizzas, 'Calabresa');
        $portuguesa = $this->produto($pizzas, 'Portuguesa');
        $this->publicar($calabresa, 64.90);
        $this->publicar($portuguesa, 69.90);
        $this->adicional([$calabresa, $portuguesa], 'Bacon', 8.00);
        $this->publicar($this->produto($this->categoria('Bebidas'), 'Coca-Cola 2L'), 14.00);

        return app(TokenCanalService::class)->gerar($this->canal);
    }

    /**
     * Calabresa + Portuguesa com borda Catupiry e Bacon, a R$ 70,00 em vez de
     * R$ 67,40 (gera o alerta de divergência), com desconto e taxa de entrega.
     *
     * @return array<string, mixed>
     */
    private function pedidoMeioAMeio(): array
    {
        $calabresa = Produto::where('produto_descricao', 'Calabresa')->sole();
        $portuguesa = Produto::where('produto_descricao', 'Portuguesa')->sole();
        $catupiry = $this->opcao(Pergunta::sole(), 'Catupiry');
        $bacon = $calabresa->adicionais()->sole();

        return $this->pedido([
            $this->item($calabresa, 70.00, [
                ['sabor:'.$portuguesa->id, 69.90],
                ['pergunta_opcao:'.$catupiry->id, 12.00],
                ['adicional:'.$bacon->id, 8.00],
            ]),
        ], subtotal: 90.00, desconto: 10.00, taxaEntrega: 7.00);
    }

    private function assertSegueOSchema(string $caminho, string $metodo, string $status, TestResponse $resposta): void
    {
        $resposta->assertStatus((int) $status);
        $schema = $this->contrato['paths'][$caminho][$metodo]['responses'][$status]['content']['application/json']['schema'];

        $this->assertValorSegue($schema, $resposta->json(), strtoupper($metodo)." {$caminho} {$status}");
    }

    /**
     * Objeto: as chaves `required` existem e não há chave fora de `properties`;
     * segue nas propriedades presentes. Array: confere o primeiro item.
     *
     * @param  array<string, mixed>  $schema
     */
    private function assertValorSegue(array $schema, mixed $valor, string $onde): void
    {
        $schema = $this->resolverRef($schema);

        if (! is_array($valor)) {
            return;
        }

        if (isset($schema['properties'])) {
            foreach ($schema['required'] ?? [] as $chave) {
                $this->assertArrayHasKey($chave, $valor, "{$onde}: falta a chave obrigatória `{$chave}`.");
            }

            $this->assertSame([], array_values(array_diff(array_keys($valor), array_keys($schema['properties']))), "{$onde}: chaves fora da documentação.");

            foreach ($schema['properties'] as $chave => $propriedade) {
                if (array_key_exists($chave, $valor)) {
                    $this->assertValorSegue($propriedade, $valor[$chave], "{$onde}.{$chave}");
                }
            }

            return;
        }

        if (isset($schema['items']) && $valor !== []) {
            $this->assertValorSegue($schema['items'], $valor[0], "{$onde}.0");
        }
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function resolverRef(array $schema): array
    {
        while (isset($schema['$ref'])) {
            $schema = data_get($this->contrato, str_replace('/', '.', Str::after($schema['$ref'], '#/')));
        }

        return $schema;
    }

    /** URI da rota sem o prefixo do `servers`, com os parâmetros em snake_case ({idExterno} → {id_externo}). */
    private function caminhoDocumentado(Rota $rota): string
    {
        $caminho = Str::after('/'.$rota->uri(), $this->contrato['servers'][0]['url']);

        return (string) preg_replace_callback('/\{(\w+)\}/', fn (array $parametro): string => '{'.Str::snake($parametro[1]).'}', $caminho);
    }
}

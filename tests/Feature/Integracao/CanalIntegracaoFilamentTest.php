<?php

namespace Tests\Feature\Integracao;

use App\Enums\ConectorCanalEnum;
use App\Filament\Resources\CanaisIntegracao\Pages\CreateCanalIntegracao;
use App\Filament\Resources\CanaisIntegracao\Pages\EditCanalIntegracao;
use App\Filament\Resources\CanaisIntegracao\Pages\ListCanaisIntegracao;
use App\Models\CanalIntegracao;
use App\Models\OpcoesPagamento;
use App\Models\PedidoExterno;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Select;
use Filament\Tables\Filters\TrashedFilter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CanalIntegracaoFilamentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->admin()->create(['name_first' => 'Admin']));
    }

    public function test_admin_cria_canal_e_o_slug_sai_do_nome(): void
    {
        Livewire::test(CreateCanalIntegracao::class)
            ->fillForm([
                'nome' => 'App Parceiro',
                'tempo_preparo_minutos' => 35,
                'percentual_acrescimo_opcoes' => 10,
                'ativo' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertRedirect();

        $canal = CanalIntegracao::sole();
        $this->assertSame('app-parceiro', $canal->slug);
        $this->assertSame(ConectorCanalEnum::API_PROPRIA, $canal->conector);
        $this->assertTrue($canal->ativo);
        $this->assertTrue($canal->modo_teste);
        $this->assertSame(35, $canal->tempo_preparo_minutos);
        $this->assertSame('10.00', $canal->percentual_acrescimo_opcoes);
        $this->assertNull($canal->token_hash);
    }

    public function test_conector_ainda_nao_implementado_nao_e_aceito(): void
    {
        Livewire::test(CreateCanalIntegracao::class)
            ->fillForm([
                'nome' => 'App Parceiro',
                'conector' => ConectorCanalEnum::OPEN_DELIVERY->value,
            ])
            ->call('create')
            ->assertHasFormErrors(['conector']);

        $this->assertDatabaseCount('canais_integracao', 0);
    }

    public function test_admin_edita_canal_e_o_segredo_em_branco_e_mantido(): void
    {
        $canal = CanalIntegracao::factory()->create([
            'nome' => 'App Antigo',
            'webhook_segredo' => 'segredo-original',
        ]);

        Livewire::test(EditCanalIntegracao::class, ['record' => $canal->getRouteKey()])
            ->assertSchemaStateSet(['nome' => 'App Antigo', 'conector' => ConectorCanalEnum::API_PROPRIA->value])
            ->fillForm([
                'nome' => 'App Novo',
                'minutos_alerta_aceite' => 8,
                'webhook_url' => 'https://parceiro.example.com/webhook',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $canal->refresh();
        $this->assertSame('App Novo', $canal->nome);
        $this->assertSame(8, $canal->minutos_alerta_aceite);
        $this->assertSame('https://parceiro.example.com/webhook', $canal->webhook_url);
        $this->assertSame('segredo-original', $canal->webhook_segredo);
    }

    /** @param  array<string, mixed>  $atributos */
    private function forma(string $nome, array $atributos = []): OpcoesPagamento
    {
        return OpcoesPagamento::create(array_merge([
            'opcaopag_nome' => $nome,
            'opcaopag_desc_nfe' => 'others',
            'opcaopag_tipo_taxa' => 'N/A',
            'opcaopag_envio_automatico_nfe' => false,
            'opcaopag_fora_do_caixa' => false,
        ], $atributos));
    }

    public function test_forma_do_canal_so_oferece_fora_do_caixa_sem_nfce_automatica_e_mantem_a_atual_visivel(): void
    {
        $doApp = $this->forma('Online – AppX', ['opcaopag_fora_do_caixa' => true]);
        $foraComNfce = $this->forma('Fora com NFC-e', ['opcaopag_fora_do_caixa' => true, 'opcaopag_envio_automatico_nfe' => true]);
        $pix = $this->forma('Pix', ['opcaopag_envio_automatico_nfe' => true]);
        $dinheiro = $this->forma('Dinheiro');
        $canal = CanalIntegracao::factory()->create(['forma_pagamento_id' => $dinheiro->id]);

        Livewire::test(EditCanalIntegracao::class, ['record' => $canal->getRouteKey()])
            ->assertFormFieldExists('forma_pagamento_id', function (Select $campo) use ($doApp, $dinheiro, $foraComNfce, $pix): bool {
                $opcoes = array_keys($campo->getOptions());
                sort($opcoes);
                $esperadas = [$doApp->id, $dinheiro->id];
                sort($esperadas);

                return $opcoes === $esperadas && ! in_array($foraComNfce->id, $opcoes, true) && ! in_array($pix->id, $opcoes, true);
            });
    }

    public function test_forma_do_canal_que_nao_e_fora_do_caixa_ou_tem_nfce_automatica_e_recusada_no_servidor(): void
    {
        $doApp = $this->forma('Online – AppX', ['opcaopag_fora_do_caixa' => true]);
        $foraComNfce = $this->forma('Fora com NFC-e', ['opcaopag_fora_do_caixa' => true, 'opcaopag_envio_automatico_nfe' => true]);
        $pix = $this->forma('Pix', ['opcaopag_envio_automatico_nfe' => true]);
        $canal = CanalIntegracao::factory()->create();

        foreach ([$foraComNfce, $pix] as $invalida) {
            Livewire::test(EditCanalIntegracao::class, ['record' => $canal->getRouteKey()])
                ->fillForm(['forma_pagamento_id' => $invalida->id])
                ->call('save')
                ->assertHasFormErrors(['forma_pagamento_id']);

            $this->assertNull($canal->refresh()->forma_pagamento_id);
        }

        Livewire::test(EditCanalIntegracao::class, ['record' => $canal->getRouteKey()])
            ->fillForm(['forma_pagamento_id' => $doApp->id])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame($doApp->id, $canal->refresh()->forma_pagamento_id);
    }

    public function test_slug_repetido_e_recusado(): void
    {
        CanalIntegracao::factory()->create(['slug' => 'app-parceiro']);
        $canal = CanalIntegracao::factory()->create(['slug' => 'outro-app']);

        Livewire::test(CreateCanalIntegracao::class)
            ->fillForm(['nome' => 'Qualquer', 'slug' => 'app-parceiro'])
            ->call('create')
            ->assertHasFormErrors(['slug' => 'unique']);

        Livewire::test(EditCanalIntegracao::class, ['record' => $canal->getRouteKey()])
            ->fillForm(['slug' => 'app-parceiro'])
            ->call('save')
            ->assertHasFormErrors(['slug' => 'unique']);

        Livewire::test(EditCanalIntegracao::class, ['record' => $canal->getRouteKey()])
            ->fillForm(['nome' => 'Mantém o próprio slug'])
            ->call('save')
            ->assertHasNoFormErrors();
    }

    public function test_gerente_sem_permission_recebe_403_na_listagem(): void
    {
        $this->seed(PermissionSeeder::class);
        $this->actingAs(User::factory()->gerente()->create(['name_first' => 'Gerente']));

        $this->get(ListCanaisIntegracao::getUrl())->assertForbidden();
    }

    public function test_gerar_token_grava_hash_notifica_e_o_token_notificado_autentica(): void
    {
        $canal = CanalIntegracao::factory()->create(['nome' => 'App Parceiro']);

        $pagina = Livewire::test(ListCanaisIntegracao::class)
            ->callAction(TestAction::make('gerarToken')->table($canal))
            ->assertHasNoActionErrors();

        // Lido antes do assertNotified, que consome as notificações da sessão.
        $token = $this->tokenNotificado();
        $pagina->assertNotified('Token do canal App Parceiro');
        $canal->refresh();

        $this->assertSame(hash('sha256', $token), $canal->token_hash);
        $this->assertNotNull($canal->token_gerado_em);

        $this->withToken($token)->getJson('/api/parceiros/v1/loja')->assertOk();
    }

    public function test_gerar_de_novo_na_edicao_invalida_o_token_anterior(): void
    {
        $canal = CanalIntegracao::factory()->create();

        Livewire::test(EditCanalIntegracao::class, ['record' => $canal->getRouteKey()])
            ->callAction('gerarToken');
        $primeiro = $this->tokenNotificado();
        session()->forget(['filament.notifications', 'filament.claimed_notifications']);

        Livewire::test(EditCanalIntegracao::class, ['record' => $canal->getRouteKey()])
            ->callAction('gerarToken');
        $segundo = $this->tokenNotificado();

        $this->assertNotSame($primeiro, $segundo);
        $this->withToken($primeiro)->getJson('/api/parceiros/v1/loja')->assertUnauthorized();
        $this->withToken($segundo)->getJson('/api/parceiros/v1/loja')->assertOk();
    }

    /** Texto puro do token, lido do corpo da notificação enviada pela ação. */
    private function tokenNotificado(): string
    {
        $notificacoes = session('filament.claimed_notifications') ?? session('filament.notifications') ?? [];
        $corpo = (string) (collect($notificacoes)->last()['body'] ?? '');

        $this->assertMatchesRegularExpression('/<code[^>]*>([A-Za-z0-9]{64})<\/code>/', $corpo);
        preg_match('/<code[^>]*>([A-Za-z0-9]{64})<\/code>/', $corpo, $encontrado);

        return $encontrado[1];
    }

    public function test_apagar_definitivamente_canal_com_pedido_real_avisa_e_nao_apaga(): void
    {
        $canal = CanalIntegracao::factory()->create(['nome' => 'AppReal']);
        PedidoExterno::factory()->doCanal($canal)->create();
        $canal->delete();

        Livewire::test(EditCanalIntegracao::class, ['record' => $canal->getRouteKey()])
            ->callAction(ForceDeleteAction::class)
            ->assertNotified('Este canal tem pedidos reais e não pode ser apagado definitivamente.');

        $this->assertNotNull(CanalIntegracao::withTrashed()->find($canal->id));

        Livewire::test(ListCanaisIntegracao::class)
            ->filterTable(TrashedFilter::class, false)
            ->selectTableRecords([$canal->getKey()])
            ->callAction(TestAction::make(ForceDeleteBulkAction::class)->table()->bulk())
            ->assertNotified('Nenhum canal foi apagado definitivamente');

        $this->assertNotNull(CanalIntegracao::withTrashed()->find($canal->id));
    }

    public function test_apagar_definitivamente_canal_so_com_pedidos_de_teste_apaga_os_pedidos(): void
    {
        $canal = CanalIntegracao::factory()->emTeste()->create();
        $pedidoDeTeste = PedidoExterno::factory()->deTeste()->doCanal($canal)->create();
        $canal->delete();

        Livewire::test(EditCanalIntegracao::class, ['record' => $canal->getRouteKey()])
            ->callAction(ForceDeleteAction::class)
            ->assertHasNoErrors();

        $this->assertNull(CanalIntegracao::withTrashed()->find($canal->id));
        $this->assertModelMissing($pedidoDeTeste);
    }
}

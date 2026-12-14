<?php

namespace Tests\Feature;

use App\Filament\Resources\SessoesCaixa\Pages\CreateSessaoCaixa;
use App\Filament\Resources\SessoesCaixa\Pages\EditSessaoCaixa;
use App\Filament\Resources\SessoesCaixa\Pages\ListSessoesCaixa;
use App\Filament\Resources\SessoesCaixa\SessaoCaixaResource;
use App\Models\Caixa;
use App\Models\MovimentacoesSessaoCaixa;
use App\Models\SessaoCaixa;
use App\Models\User;
use App\Models\Venda;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class VincularVendasSemSessaoActionTest extends TestCase
{
    use RefreshDatabase;

    private const ACAO = 'vincularVendasSemSessao';

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->admin()->create(['name_first' => 'Admin']));
    }

    private function sessao(string $status = 'ABERTA'): SessaoCaixa
    {
        $caixa = Caixa::create(['caixa_nome' => 'Caixa 1']);

        return SessaoCaixa::create([
            'sessaocaixa_caixa_id' => $caixa->id,
            'sessaocaixa_status' => $status,
            'sessaocaixa_data_hora_abertura' => now(),
            'sessaocaixa_saldo_inicial' => 0,
            'sessaocaixa_saldo_final' => 0,
            'sessaocaixa_user_id' => auth()->id(),
        ]);
    }

    private function vendaOrfa(float $valor): Venda
    {
        return Venda::create([
            'venda_status' => 'FINALIZADA',
            'venda_sessao_caixa_id' => null,
            'venda_valor_total' => $valor,
            'venda_valor_pago' => $valor,
            'venda_datahora_finalizada' => now(),
        ]);
    }

    public function test_acao_so_aparece_em_sessao_aberta_com_vendas_orfas(): void
    {
        $aberta = $this->sessao();
        $fechada = $this->sessao('FECHADA');

        Livewire::test(ListSessoesCaixa::class)
            ->assertActionHidden(TestAction::make(self::ACAO)->table($aberta));

        $this->vendaOrfa(50.0);

        Livewire::test(ListSessoesCaixa::class)
            ->assertActionVisible(TestAction::make(self::ACAO)->table($aberta))
            ->assertActionHidden(TestAction::make(self::ACAO)->table($fechada));
    }

    public function test_vincula_apenas_as_vendas_selecionadas(): void
    {
        $sessao = $this->sessao();
        $selecionada = $this->vendaOrfa(84.90);
        $deixada = $this->vendaOrfa(30.0);

        Livewire::test(ListSessoesCaixa::class)
            ->mountAction(TestAction::make(self::ACAO)->table($sessao))
            ->assertActionDataSet(['vendas' => [(string) $selecionada->id, (string) $deixada->id]])
            // fillForm()/callMountedAction(data) mesclam a lista por índice — substitui inteira, como o desmarcar no navegador.
            ->set('mountedActions.0.data.vendas', [(string) $selecionada->id])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertNotified();

        $this->assertSame($sessao->id, $selecionada->fresh()->venda_sessao_caixa_id);
        $this->assertNull($deixada->fresh()->venda_sessao_caixa_id);
        $this->assertSame(1, MovimentacoesSessaoCaixa::where('mov_sessaocaixa_id', $sessao->id)->where('mov_venda_id', $selecionada->id)->count());
        $this->assertEqualsWithDelta(84.90, (float) $sessao->fresh()->sessaocaixa_saldo_final, 0.01);
    }

    public function test_acao_tambem_disponivel_na_edicao(): void
    {
        $sessao = $this->sessao();
        $venda = $this->vendaOrfa(40.0);

        Livewire::test(EditSessaoCaixa::class, ['record' => $sessao->id])
            ->callAction(self::ACAO, ['vendas' => [(string) $venda->id]])
            ->assertNotified();

        $this->assertSame($sessao->id, $venda->fresh()->venda_sessao_caixa_id);
    }

    public function test_abertura_com_vendas_orfas_redireciona_abrindo_o_modal(): void
    {
        $caixa = Caixa::create(['caixa_nome' => 'Caixa 1']);
        $this->vendaOrfa(50.0);

        $component = Livewire::test(CreateSessaoCaixa::class)
            ->set('data.sessaocaixa_caixa_id', $caixa->id)
            ->set('data.sessaocaixa_user_id', auth()->id())
            ->call('create')
            ->assertHasNoErrors();

        $sessao = SessaoCaixa::latest('id')->first();

        $component->assertRedirect(SessaoCaixaResource::getUrl('edit', [
            'record' => $sessao,
            'action' => self::ACAO,
        ]));
    }

    public function test_abertura_sem_vendas_orfas_mantem_redirecionamento_padrao(): void
    {
        $caixa = Caixa::create(['caixa_nome' => 'Caixa 1']);

        $component = Livewire::test(CreateSessaoCaixa::class)
            ->set('data.sessaocaixa_caixa_id', $caixa->id)
            ->set('data.sessaocaixa_user_id', auth()->id())
            ->call('create')
            ->assertHasNoErrors();

        $sessao = SessaoCaixa::latest('id')->first();

        $component->assertRedirect(SessaoCaixaResource::getUrl('edit', ['record' => $sessao]));
    }
}

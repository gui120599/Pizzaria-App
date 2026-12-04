<?php

namespace Tests\Feature;

use App\Enums\FormaPagamento;
use App\Enums\StatusLancamento;
use App\Enums\TipoLancamento;
use App\Filament\Pages\ExtratoCliente;
use App\Models\Cliente;
use App\Models\Lancamento;
use App\Models\User;
use App\Models\Venda;
use App\Services\ExtratoClienteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

class ExtratoClienteTest extends TestCase
{
    use RefreshDatabase;

    private Cliente $ana;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->admin()->create(['name_first' => 'Admin']));
        $this->ana = Cliente::create(['cliente_nome' => 'Ana', 'cliente_tipo' => 'PF', 'cliente_limite_credito' => 500]);
    }

    private function vendaFiado(float $valor, string $quando): Lancamento
    {
        $this->travelTo(Carbon::parse($quando));

        $venda = Venda::create([
            'venda_status' => 'FINALIZADA',
            'venda_cliente_id' => $this->ana->id,
            'venda_valor_total' => $valor,
            'venda_valor_pago' => 0,
            'venda_valor_troco' => 0,
            'venda_datahora_finalizada' => now(),
        ]);

        return Lancamento::create([
            'tipo' => TipoLancamento::Receber,
            'venda_id' => $venda->id,
            'cliente_id' => $this->ana->id,
            'descricao' => "Venda #{$venda->id} - saldo fiado",
            'valor' => $valor,
            'vencimento' => now()->addDays(7)->toDateString(),
            'status' => StatusLancamento::Pendente,
        ]);
    }

    public function test_extrato_traz_compras_e_pagamentos_com_saldo_acumulado_e_saldo_anterior(): void
    {
        $agosto = $this->vendaFiado(100, '2026-08-10 20:00');
        $agosto->registrarPagamento(100, Carbon::parse('2026-08-20'), FormaPagamento::Pix);

        $setembro = $this->vendaFiado(80, '2026-09-05 21:00');
        $setembro->registrarPagamento(30, Carbon::parse('2026-09-05'), FormaPagamento::Dinheiro);
        $cancelado = $this->vendaFiado(999, '2026-09-06 19:00');
        $cancelado->update(['status' => StatusLancamento::Cancelado]);
        $this->vendaFiado(50, '2026-09-10 22:00');

        $extrato = new ExtratoClienteService($this->ana, Carbon::parse('2026-09-01'), Carbon::parse('2026-09-30'));

        $this->assertSame(
            [
                ['debito', 80.0, 0.0, 80.0],
                ['credito', 0.0, 30.0, 50.0],
                ['debito', 50.0, 0.0, 100.0],
            ],
            $extrato->movimentos()->map(fn (array $m): array => [$m['tipo'], $m['debito'], $m['credito'], $m['saldo']])->all(),
        );
        $this->assertSame(
            ['saldo_anterior' => 0.0, 'debitos' => 130.0, 'creditos' => 30.0, 'saldo_final' => 100.0],
            $extrato->totais(),
        );
        $this->assertEqualsWithDelta($this->ana->saldoDevedor(), $extrato->totais()['saldo_final'], 0.001);

        // Agosto fica fora do período mas entra no saldo anterior de quem começa no meio dele.
        $doMeioDeAgosto = new ExtratoClienteService($this->ana, Carbon::parse('2026-08-15'), Carbon::parse('2026-09-30'));
        $this->assertSame(100.0, $doMeioDeAgosto->saldoAnterior());
        $this->assertSame(100.0, $doMeioDeAgosto->totais()['saldo_final']);
    }

    public function test_pagina_abre_no_cliente_da_url_e_impressao_mostra_os_pagamentos(): void
    {
        $lancamento = $this->vendaFiado(70, now()->subDays(2)->toDateTimeString());
        $lancamento->registrarPagamento(20, now(), FormaPagamento::Pix);

        Livewire::withQueryParams(['cliente' => $this->ana->id])
            ->test(ExtratoCliente::class)
            ->assertSee('Compra — Venda #'.$lancamento->venda_id)
            ->assertSee('Pagamento — Venda #'.$lancamento->venda_id)
            ->assertSee('R$ 50,00');

        $this->get(route('relatorios.extrato_cliente.imprimir', ['cliente' => $this->ana->id]))
            ->assertOk()
            ->assertSee('Extrato do Cliente')
            ->assertSee('Ana')
            ->assertSee('Pix')
            ->assertSee('R$ 50,00');
    }

    public function test_extrato_exige_acesso_a_clientes_ou_ao_pdv(): void
    {
        $this->actingAs(User::factory()->create(['name_first' => 'Sem acesso']));

        $this->get(route('relatorios.extrato_cliente.imprimir', ['cliente' => $this->ana->id]))->assertForbidden();
        $this->assertFalse(ExtratoCliente::canAccess());
    }
}

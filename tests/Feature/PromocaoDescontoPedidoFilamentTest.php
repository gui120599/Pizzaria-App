<?php

namespace Tests\Feature;

use App\Enums\CanalPromocaoDescontoEnum;
use App\Enums\ModoCupomEnum;
use App\Enums\TipoDescontoEnum;
use App\Filament\Resources\PromocoesDescontoPedido\Pages\CreatePromocaoDescontoPedido;
use App\Filament\Resources\PromocoesDescontoPedido\Pages\EditPromocaoDescontoPedido;
use App\Filament\Resources\PromocoesDescontoPedido\Pages\ListPromocoesDescontoPedido;
use App\Models\OpcoesPagamento;
use App\Models\PromocaoDescontoPedido;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Cadastro do Desconto no Pedido no Filament. */
class PromocaoDescontoPedidoFilamentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->admin()->create(['name_first' => 'Admin']));
    }

    public function test_listagem_monta_com_a_promocao(): void
    {
        $promocao = PromocaoDescontoPedido::factory()->create();

        Livewire::test(ListPromocoesDescontoPedido::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$promocao]);
    }

    public function test_cria_a_promocao_com_canais_pagamento_e_combinacao(): void
    {
        $pix = OpcoesPagamento::create(['opcaopag_nome' => 'Pix', 'opcaopag_desc_nfe' => 'InstantPayment']);

        Livewire::test(CreatePromocaoDescontoPedido::class)
            ->fillForm([
                'pdp_nome' => '5% em qualquer pedido',
                'pdp_tipo_desconto' => TipoDescontoEnum::PERCENTUAL->value,
                'pdp_valor_desconto' => 5,
                'pdp_inicio' => now()->format('Y-m-d H:i'),
                'pdp_fim' => now()->addDay()->format('Y-m-d H:i'),
                'pdp_canais' => [CanalPromocaoDescontoEnum::CARDAPIO->value, CanalPromocaoDescontoEnum::PDV->value],
                'opcoesPagamento' => [$pix->id],
                'pdp_modo_cupom' => ModoCupomEnum::ACUMULA->value,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $promocao = PromocaoDescontoPedido::sole();
        $this->assertSame(['CARDAPIO', 'PDV'], $promocao->pdp_canais);
        $this->assertSame(ModoCupomEnum::ACUMULA, $promocao->pdp_modo_cupom);
        $this->assertSame([$pix->id], $promocao->opcoesPagamento->modelKeys());
        $this->assertNull($promocao->pdp_teto_desconto);
        $this->assertNull($promocao->pdp_valor_minimo_pedido);
    }

    public function test_sem_canal_marcado_recusa_o_cadastro(): void
    {
        Livewire::test(CreatePromocaoDescontoPedido::class)
            ->fillForm([
                'pdp_nome' => 'Sem canal',
                'pdp_valor_desconto' => 5,
                'pdp_inicio' => now()->format('Y-m-d H:i'),
                'pdp_fim' => now()->addDay()->format('Y-m-d H:i'),
                'pdp_canais' => [],
            ])
            ->call('create')
            ->assertHasFormErrors(['pdp_canais' => 'required']);
    }

    public function test_salvar_a_edicao_sem_mexer_no_teto_nao_grava_zero(): void
    {
        $promocao = PromocaoDescontoPedido::factory()->create();

        Livewire::test(EditPromocaoDescontoPedido::class, ['record' => $promocao->id])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull($promocao->fresh()->pdp_teto_desconto);
        $this->assertNull($promocao->fresh()->pdp_valor_minimo_pedido);
    }
}

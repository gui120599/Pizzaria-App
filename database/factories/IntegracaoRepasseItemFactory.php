<?php

namespace Database\Factories;

use App\Enums\SituacaoItemRepasse;
use App\Models\IntegracaoRepasse;
use App\Models\IntegracaoRepasseItem;
use App\Models\PedidoExterno;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Linha conferida sem divergência: venda de R$ 50,00 com 12% de comissão.
 *
 * @extends Factory<IntegracaoRepasseItem>
 */
class IntegracaoRepasseItemFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'repasse_id' => IntegracaoRepasse::factory(),
            'pedido_externo_id' => null,
            'id_externo' => 'APP-'.fake()->unique()->numerify('######'),
            'valor_bruto' => 50.00,
            'valor_comissao' => 6.00,
            'valor_liquido' => 44.00,
            'valor_venda' => 50.00,
            'situacao' => SituacaoItemRepasse::CONFERIDO,
            'tratamento' => null,
        ];
    }

    /** Linha do pedido do ERP, com o mesmo id_externo dele. */
    public function doPedidoExterno(PedidoExterno $pedidoExterno): static
    {
        return $this->state([
            'pedido_externo_id' => $pedidoExterno->id,
            'id_externo' => $pedidoExterno->id_externo,
        ]);
    }

    /** Pedido do extrato que não existe no ERP. */
    public function naoEncontrado(): static
    {
        return $this->state([
            'pedido_externo_id' => null,
            'valor_venda' => null,
            'situacao' => SituacaoItemRepasse::NAO_ENCONTRADO,
        ]);
    }
}

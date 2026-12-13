<?php

namespace Database\Factories;

use App\Enums\PedidoOrigemEnum;
use App\Enums\StatusPedidoEnum;
use App\Models\CanalIntegracao;
use App\Models\Pedido;
use App\Models\PedidoExterno;
use App\Services\Integracao\Pedidos\StatusExternoPedido;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Pedido de app recém-chegado (INICIADO, aguardando aceite). O Pedido não tem
 * factory útil no projeto: nasce aqui com Pedido::create().
 *
 * @extends Factory<PedidoExterno>
 */
class PedidoExternoFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'pedido_id' => fn (): int => Pedido::create([
                'pedido_status' => StatusPedidoEnum::INICIADO->value,
                'pedido_origem' => PedidoOrigemEnum::APP_PARCEIRO,
            ])->id,
            'canal_id' => CanalIntegracao::factory(),
            'id_externo' => 'APP-'.fake()->unique()->numerify('######'),
            'status_externo' => StatusExternoPedido::AGUARDANDO_ACEITE,
            'status_atualizado_em' => now(),
            'cliente_nome' => fake()->firstName(),
            'cliente_telefone' => null,
            'valor_subtotal' => 50.00,
            'valor_desconto' => 0,
            'taxa_entrega_app' => 0,
            'valor_pago_online' => 50.00,
            'metodo_pagamento' => 'pix',
            'tempo_estimado_minutos' => null,
            'motivo_externo' => null,
            'cancelamento_solicitado_em' => null,
            'alertas' => [],
            'payload_original' => [],
            'criado_no_app_em' => now(),
        ];
    }

    public function doCanal(CanalIntegracao $canal): static
    {
        return $this->state(['canal_id' => $canal->id]);
    }

    /** Pedido de canal em modo teste (D45): sem pedido no ERP. */
    public function deTeste(): static
    {
        return $this->state(['pedido_id' => null, 'teste' => true, 'itens_resumo' => []]);
    }

    public function doPedido(Pedido $pedido): static
    {
        return $this->state(['pedido_id' => $pedido->id]);
    }
}

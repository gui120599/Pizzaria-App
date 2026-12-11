<?php

namespace Database\Factories;

use App\Enums\ConectorCanalEnum;
use App\Models\CanalIntegracao;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CanalIntegracao>
 */
class CanalIntegracaoFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'nome' => 'App '.fake()->unique()->numerify('####'),
            'conector' => ConectorCanalEnum::API_PROPRIA,
            'ativo' => true,
            'modo_teste' => false,
            'webhook_url' => null,
            'webhook_segredo' => null,
            'forma_pagamento_id' => null,
            'tempo_preparo_minutos' => 40,
            'minutos_alerta_aceite' => 5,
            'percentual_acrescimo_opcoes' => 0,
            'configuracoes' => null,
        ];
    }

    public function inativo(): static
    {
        return $this->state(['ativo' => false]);
    }

    public function emTeste(): static
    {
        return $this->state(['modo_teste' => true]);
    }
}

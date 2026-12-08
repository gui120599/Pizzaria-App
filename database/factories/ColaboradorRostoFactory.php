<?php

namespace Database\Factories;

use App\Models\Colaborador;
use App\Models\ColaboradorRosto;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ColaboradorRosto>
 */
class ColaboradorRostoFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'colaborador_id' => Colaborador::factory(),
            'descritor' => array_map(fn (): float => fake()->randomFloat(4, -0.2, 0.2), range(1, 128)),
            'consentimento_em' => now(),
        ];
    }

    /** @param  list<float>  $descritor */
    public function descritor(array $descritor): static
    {
        return $this->state(['descritor' => $descritor]);
    }
}

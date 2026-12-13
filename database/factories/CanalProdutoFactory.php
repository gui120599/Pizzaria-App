<?php

namespace Database\Factories;

use App\Enums\ProdutoTipoEnum;
use App\Models\CanalIntegracao;
use App\Models\CanalProduto;
use App\Models\Categoria;
use App\Models\Produto;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CanalProduto>
 */
class CanalProdutoFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'canal_id' => CanalIntegracao::factory(),
            'produto_id' => fn () => Produto::create([
                'produto_descricao' => 'Pizza '.fake()->unique()->numerify('####'),
                'produto_categoria_id' => Categoria::create(['categoria_nome' => 'Pizza Grande '.fake()->unique()->numerify('####')])->id,
                'produto_tipo' => ProdutoTipoEnum::PRODUZIDO->value,
                'produto_preco_venda' => 50.00,
            ])->id,
            'preco' => 55.00,
            'ativo' => true,
            'codigo_externo' => null,
        ];
    }

    public function doCanal(CanalIntegracao $canal): static
    {
        return $this->state(['canal_id' => $canal->id]);
    }

    public function doProduto(Produto $produto): static
    {
        return $this->state(['produto_id' => $produto->id]);
    }

    public function inativo(): static
    {
        return $this->state(['ativo' => false]);
    }
}

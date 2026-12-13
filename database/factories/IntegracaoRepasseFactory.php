<?php

namespace Database\Factories;

use App\Enums\ModoRepasseApp;
use App\Enums\StatusRepasseApp;
use App\Models\CanalIntegracao;
use App\Models\ContaFinanceira;
use App\Models\IntegracaoRepasse;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Repasse em rascunho, por totais, da semana passada: bruto R$ 500,00,
 * comissão de 12% (R$ 60,00) e líquido R$ 440,00.
 *
 * @extends Factory<IntegracaoRepasse>
 */
class IntegracaoRepasseFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'canal_id' => CanalIntegracao::factory(),
            'periodo_inicio' => now()->subWeek()->startOfWeek()->toDateString(),
            'periodo_fim' => now()->subWeek()->endOfWeek()->toDateString(),
            'data_credito' => now()->toDateString(),
            'conta_destino_id' => ContaFinanceira::factory(),
            'valor_bruto' => 500.00,
            'valor_comissao' => 60.00,
            'valor_taxas' => 0,
            'valor_ajustes' => 0,
            'valor_liquido' => 440.00,
            'modo' => ModoRepasseApp::TOTAIS,
            'status' => StatusRepasseApp::RASCUNHO,
            'arquivo' => null,
            'observacoes' => null,
        ];
    }

    public function doCanal(CanalIntegracao $canal): static
    {
        return $this->state(['canal_id' => $canal->id]);
    }

    public function confirmado(): static
    {
        return $this->state([
            'status' => StatusRepasseApp::CONFIRMADO,
            'confirmado_por' => User::factory()->state(fn (): array => ['name_first' => fake()->firstName()]),
            'confirmado_em' => now(),
        ]);
    }

    public function estornado(): static
    {
        return $this->confirmado()->state([
            'status' => StatusRepasseApp::ESTORNADO,
            'estornado_por' => User::factory()->state(fn (): array => ['name_first' => fake()->firstName()]),
            'estornado_em' => now(),
            'motivo_estorno' => 'Valores digitados errados',
        ]);
    }

    public function porPlanilha(): static
    {
        return $this->state([
            'modo' => ModoRepasseApp::PLANILHA,
            'arquivo' => 'repasses-apps/extrato.csv',
        ]);
    }
}

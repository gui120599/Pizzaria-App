<?php

namespace Database\Factories;

use App\Enums\CanalPromocaoDescontoEnum;
use App\Enums\ModoCupomEnum;
use App\Enums\ModoOutrasPromocoesEnum;
use App\Enums\TipoDescontoEnum;
use App\Models\PromocaoDescontoPedido;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PromocaoDescontoPedido>
 */
class PromocaoDescontoPedidoFactory extends Factory
{
    /**
     * "5% em qualquer pedido", vigente agora, em todos os canais, sem
     * restrições, acumulando com outras promoções e substituída por cupom.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'pdp_nome' => '5% em qualquer pedido',
            'pdp_ativa' => true,
            'pdp_recorrente' => false,
            'pdp_inicio' => now()->subHour(),
            'pdp_fim' => now()->addHour(),
            'pdp_tipo_desconto' => TipoDescontoEnum::PERCENTUAL,
            'pdp_valor_desconto' => 5,
            'pdp_canais' => array_map(fn (CanalPromocaoDescontoEnum $canal): string => $canal->value, CanalPromocaoDescontoEnum::cases()),
            'pdp_modo_outras_promocoes' => ModoOutrasPromocoesEnum::ACUMULA,
            'pdp_modo_cupom' => ModoCupomEnum::SUBSTITUI,
            'pdp_anunciar_cardapio' => true,
        ];
    }

    public function percentual(float $percentual): static
    {
        return $this->state(['pdp_tipo_desconto' => TipoDescontoEnum::PERCENTUAL, 'pdp_valor_desconto' => $percentual]);
    }

    public function valorFixo(float $valor): static
    {
        return $this->state(['pdp_tipo_desconto' => TipoDescontoEnum::VALOR_FIXO, 'pdp_valor_desconto' => $valor]);
    }

    /** @param  list<int>  $diasSemana  vazio = todo dia */
    public function recorrente(array $diasSemana = [], ?string $horaInicio = null, ?string $horaFim = null): static
    {
        return $this->state([
            'pdp_recorrente' => true,
            'pdp_inicio' => null,
            'pdp_fim' => null,
            'pdp_dias_semana' => $diasSemana,
            'pdp_hora_inicio' => $horaInicio,
            'pdp_hora_fim' => $horaFim,
        ]);
    }

    public function nosCanais(CanalPromocaoDescontoEnum ...$canais): static
    {
        return $this->state(['pdp_canais' => array_map(fn (CanalPromocaoDescontoEnum $canal): string => $canal->value, $canais)]);
    }
}

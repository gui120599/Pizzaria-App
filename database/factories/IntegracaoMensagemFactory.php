<?php

namespace Database\Factories;

use App\Enums\DirecaoMensagemEnum;
use App\Enums\EventoIntegracaoEnum;
use App\Enums\StatusMensagemEnum;
use App\Models\CanalIntegracao;
use App\Models\IntegracaoMensagem;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Por padrão, uma requisição de entrada recebida (`GET /loja`). Os estados
 * `saida()`, `pendente()` e `falhou()` montam o webhook de saída (Fase 3).
 *
 * @extends Factory<IntegracaoMensagem>
 */
class IntegracaoMensagemFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'canal_id' => CanalIntegracao::factory(),
            'pedido_id' => null,
            'direcao' => DirecaoMensagemEnum::ENTRADA,
            'tipo' => 'loja',
            'metodo' => 'GET',
            'rota' => 'api/parceiros/v1/loja',
            'payload' => null,
            'resposta' => null,
            'status' => StatusMensagemEnum::RECEBIDO,
            'tentativas' => 0,
            'http_status' => 200,
            'ultimo_erro' => null,
            'ip' => '127.0.0.1',
            'proxima_tentativa_em' => null,
            'enviado_em' => null,
        ];
    }

    /** Webhook de saída já enviado, com o corpo da D33 (`teste.ping` por padrão). */
    public function saida(EventoIntegracaoEnum $evento = EventoIntegracaoEnum::TESTE_PING): static
    {
        return $this->state(fn (): array => $this->atributosDeSaida($evento) + [
            'status' => StatusMensagemEnum::ENVIADO,
            'tentativas' => 1,
            'http_status' => 200,
            'enviado_em' => now(),
        ]);
    }

    /**
     * Saída aguardando envio, ainda sem tentativa. Depois de `saida($evento)`
     * mantém o evento; sozinho, vira um `teste.ping`.
     */
    public function pendente(): static
    {
        return $this->state(fn (array $atributos): array => $this->saidaSeAindaEntrada($atributos) + [
            'status' => StatusMensagemEnum::PENDENTE,
            'tentativas' => 0,
            'http_status' => null,
            'proxima_tentativa_em' => null,
            'enviado_em' => null,
        ]);
    }

    /** Saída que esgotou as tentativas (D32). Combina com `saida($evento)` como o `pendente()`. */
    public function falhou(): static
    {
        return $this->state(fn (array $atributos): array => $this->saidaSeAindaEntrada($atributos) + [
            'status' => StatusMensagemEnum::FALHOU,
            'tentativas' => 5,
            'http_status' => 500,
            'ultimo_erro' => 'HTTP 500',
            'proxima_tentativa_em' => null,
            'enviado_em' => null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $atributos
     * @return array<string, mixed>
     */
    private function saidaSeAindaEntrada(array $atributos): array
    {
        return $atributos['direcao'] === DirecaoMensagemEnum::SAIDA
            ? []
            : $this->atributosDeSaida(EventoIntegracaoEnum::TESTE_PING);
    }

    /** @return array<string, mixed> */
    private function atributosDeSaida(EventoIntegracaoEnum $evento): array
    {
        return [
            'direcao' => DirecaoMensagemEnum::SAIDA,
            'tipo' => $evento->value,
            'metodo' => null,
            'rota' => null,
            'payload' => [
                'evento' => $evento->value,
                'id_evento' => (string) Str::uuid(),
                'ocorrido_em' => now()->toIso8601String(),
                'dados' => [],
            ],
            'ip' => null,
        ];
    }
}

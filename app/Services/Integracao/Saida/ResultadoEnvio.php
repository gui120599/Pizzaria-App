<?php

namespace App\Services\Integracao\Saida;

/**
 * O que aconteceu numa chamada ao EnviadorDeWebhook. `situacao`:
 * - `enviado`: o app respondeu 2xx;
 * - `reagendado`: a tentativa falhou e a mensagem continua pendente para a próxima;
 * - `falhou`: a tentativa falhou e a mensagem virou `falhou` (esgotou as tentativas ou era tentativa única);
 * - `pulado`: nada foi enviado agora (já reservada, ainda não vencida, canal inativo, outra do pedido na frente, corpo trocado durante o envio).
 *
 * `httpStatus`, `milissegundos` e `erro` alimentam o evento de teste (D42) e a tela de mensagens.
 */
final readonly class ResultadoEnvio
{
    public const ENVIADO = 'enviado';

    public const REAGENDADO = 'reagendado';

    public const FALHOU = 'falhou';

    public const PULADO = 'pulado';

    public function __construct(
        public string $situacao,
        public ?int $httpStatus = null,
        public ?int $milissegundos = null,
        public ?string $erro = null,
    ) {}

    /** Nada foi enviado agora; `motivo` explica por quê. */
    public static function pulado(string $motivo): self
    {
        return new self(self::PULADO, erro: $motivo);
    }

    public function foiEnviado(): bool
    {
        return $this->situacao === self::ENVIADO;
    }

    public function foiPulado(): bool
    {
        return $this->situacao === self::PULADO;
    }
}

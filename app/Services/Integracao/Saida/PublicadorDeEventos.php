<?php

namespace App\Services\Integracao\Saida;

use App\Enums\DirecaoMensagemEnum;
use App\Enums\EventoIntegracaoEnum;
use App\Enums\StatusMensagemEnum;
use App\Jobs\EnviarMensagemIntegracaoJob;
use App\Models\CanalIntegracao;
use App\Models\IntegracaoMensagem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Grava no outbox (integracao_mensagens, direção saida) o aviso de um fato ao
 * app de delivery (D31). Chamado dentro da transação do fato: a linha só
 * existe se o fato for confirmado, e a primeira tentativa de envio só é
 * agendada depois do commit.
 */
class PublicadorDeEventos
{
    /**
     * Corpo da D33 (`evento`, `id_evento`, `ocorrido_em`, `dados`). O
     * `id_evento` nasce aqui e o reenvio manda o mesmo corpo.
     *
     * Sem `webhook_url` ou com o canal inativo não grava nada e devolve null
     * (D37). Para `catalogo.atualizado`, uma pendente do mesmo canal recebe o
     * corpo novo em vez de nascer outra (D36: só vale a versão mais nova); as
     * tentativas e a próxima tentativa dela são mantidas, para não furar a
     * reserva nem o intervalo das retentativas.
     *
     * @param  array<string, mixed>  $dados
     */
    public function publicar(CanalIntegracao $canal, EventoIntegracaoEnum $evento, array $dados, ?int $pedidoId = null): ?IntegracaoMensagem
    {
        if (blank($canal->webhook_url) || ! $canal->ativo) {
            return null;
        }

        $payload = [
            'evento' => $evento->value,
            'id_evento' => (string) Str::uuid(),
            'ocorrido_em' => now()->toIso8601String(),
            'dados' => $dados,
        ];

        $mensagem = DB::transaction(function () use ($canal, $evento, $payload, $pedidoId): IntegracaoMensagem {
            $pendente = $evento === EventoIntegracaoEnum::CATALOGO_ATUALIZADO
                ? $this->catalogoPendente($canal)
                : null;

            if ($pendente !== null) {
                $pendente->update(['payload' => $payload]);

                return $pendente;
            }

            return IntegracaoMensagem::create([
                'canal_id' => $canal->id,
                'pedido_id' => $pedidoId,
                'direcao' => DirecaoMensagemEnum::SAIDA,
                'tipo' => $evento->value,
                'payload' => $payload,
                'status' => StatusMensagemEnum::PENDENTE,
                'tentativas' => 0,
                'proxima_tentativa_em' => null,
            ]);
        });

        $mensagemId = $mensagem->id;
        DB::afterCommit(fn () => EnviarMensagemIntegracaoJob::dispatchAfterResponse($mensagemId));

        return $mensagem;
    }

    private function catalogoPendente(CanalIntegracao $canal): ?IntegracaoMensagem
    {
        return IntegracaoMensagem::query()
            ->where('canal_id', $canal->id)
            ->where('direcao', DirecaoMensagemEnum::SAIDA)
            ->where('tipo', EventoIntegracaoEnum::CATALOGO_ATUALIZADO->value)
            ->where('status', StatusMensagemEnum::PENDENTE)
            ->lockForUpdate()
            ->latest('id')
            ->first();
    }
}

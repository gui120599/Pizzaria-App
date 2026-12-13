<?php

namespace App\Services\Integracao\Pedidos;

use App\Enums\MotivoCancelamentoEnum;
use App\Enums\StatusPedidoEnum;
use App\Exceptions\TransicaoPedidoInvalidaException;
use App\Models\Pedido;
use App\Models\PedidoExterno;
use App\Services\PedidoStatusService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Cancelamento pedido pelo app (POST /pedidos/{id_externo}/cancelamento, D26),
 * pelo PedidoStatusService sem ator (a API não tem usuário):
 *
 * - INICIADO: rejeita com "Cliente desistiu";
 * - ABERTO: cancela com "Cliente desistiu";
 * - já CANCELADO: nada a fazer (idempotente);
 * - de PREPARANDO em diante (ou se o ERP recusar a transição): não cancela;
 *   registra o pedido de cancelamento (`cancelamento_solicitado_em` e alerta
 *   `cancelamento_solicitado`) para a equipe decidir no painel.
 *
 * Nos dois cancelamentos a observação é "Solicitado pelo app: <motivo>" e o
 * motivo enviado fica em `motivo_externo`. Todo pedido de cancelamento do app
 * (atendido ou não) marca `cancelamento_solicitado_em` antes da transição:
 * é o que faz o StatusExternoPedido publicar "cancelado" (e não "recusado")
 * quando o app cancela um pedido ainda aguardando aceite.
 *
 * O cancelamento feito aqui não gera o evento `pedido.cancelado` (D35): a
 * resposta 200 do POST já é a confirmação. Por isso a transição roda marcada
 * (estaCancelando), e o PedidoExternoStatusObserver não publica. Quando o app
 * pede e o ERP não cancela (409), a decisão posterior da equipe gera o evento
 * normalmente.
 *
 * Pedido de teste (D45, solicitarTeste): a mesma regra sobre o próprio
 * `status_externo`, sem pedido no ERP e sem evento.
 */
class CancelamentoPedidoExterno
{
    public const ALERTA_CANCELAMENTO_SOLICITADO = 'cancelamento_solicitado';

    /** @var array<int, true> ids dos pedidos sendo cancelados agora a pedido do app */
    private static array $cancelando = [];

    public function __construct(private PedidoStatusService $status) {}

    /**
     * @return bool se o pedido está cancelado (agora ou antes); false quando o
     *              cancelamento não é mais permitido
     */
    public function solicitar(PedidoExterno $pedidoExterno, ?string $motivo): bool
    {
        $motivo = filled($motivo) ? Str::limit(trim((string) $motivo), 255, '') : null;

        if ($pedidoExterno->ehTeste()) {
            return $this->solicitarTeste($pedidoExterno, $motivo);
        }

        return DB::transaction(function () use ($pedidoExterno, $motivo): bool {
            $pedido = Pedido::whereKey($pedidoExterno->pedido_id)->lockForUpdate()->firstOrFail();
            $status = $pedido->status();

            if ($status === StatusPedidoEnum::CANCELADO) {
                $pedidoExterno->sincronizarStatus($pedido);

                return true;
            }

            if ($motivo !== null) {
                $pedidoExterno->motivo_externo = $motivo;
            }

            $pedidoExterno->cancelamento_solicitado_em ??= now();
            $pedidoExterno->save();

            self::$cancelando[$pedido->id] = true;

            try {
                $cancelado = $this->cancelar($pedido, $status, $motivo);
            } finally {
                unset(self::$cancelando[$pedido->id]);
            }

            if (! $cancelado) {
                $this->registrarSolicitacao($pedidoExterno, $motivo, $status);
            }

            $pedidoExterno->save();
            $pedidoExterno->sincronizarStatus($pedido->refresh());

            return $cancelado;
        });
    }

    /**
     * D26 sobre o `status_externo` do pedido de teste: `aguardando_aceite` e
     * `aceito` cancelam (`cancelado`, motivo do app em `motivo_externo`);
     * `recusado` e `cancelado` não mudam nada; de `em_preparo` em diante não
     * cancela e registra o pedido de cancelamento como no pedido real. Sem
     * evento (D35: a resposta 200 já é a confirmação).
     */
    private function solicitarTeste(PedidoExterno $pedidoExterno, ?string $motivo): bool
    {
        return DB::transaction(function () use ($pedidoExterno, $motivo): bool {
            $registro = PedidoExterno::whereKey($pedidoExterno->id)->lockForUpdate()->firstOrFail();
            $status = (string) $registro->status_externo;

            if (in_array($status, [StatusExternoPedido::CANCELADO, StatusExternoPedido::RECUSADO], true)) {
                return true;
            }

            if ($motivo !== null) {
                $registro->motivo_externo = $motivo;
            }

            $registro->cancelamento_solicitado_em ??= now();
            $cancelado = in_array($status, [StatusExternoPedido::AGUARDANDO_ACEITE, StatusExternoPedido::ACEITO], true);

            if ($cancelado) {
                $registro->status_externo = StatusExternoPedido::CANCELADO;
                $registro->status_atualizado_em = now();
            } else {
                $this->registrarSolicitacao($registro, $motivo, self::statusEquivalente($status));
            }

            $registro->save();

            return $cancelado;
        });
    }

    /** Status do ERP que corresponde ao status do contrato, para o texto do alerta do pedido de teste. */
    private static function statusEquivalente(string $statusExterno): ?StatusPedidoEnum
    {
        return match ($statusExterno) {
            StatusExternoPedido::EM_PREPARO => StatusPedidoEnum::PREPARANDO,
            StatusExternoPedido::PRONTO => StatusPedidoEnum::PRONTO,
            StatusExternoPedido::RETIRADO => StatusPedidoEnum::ENTREGUE,
            StatusExternoPedido::CONCLUIDO => StatusPedidoEnum::FINALIZADO,
            default => null,
        };
    }

    /**
     * Se o pedido está sendo cancelado agora por este serviço, a pedido do
     * app (D35: o PedidoExternoStatusObserver não publica `pedido.cancelado`).
     */
    public static function estaCancelando(int $pedidoId): bool
    {
        return isset(self::$cancelando[$pedidoId]);
    }

    private function cancelar(Pedido $pedido, ?StatusPedidoEnum $status, ?string $motivo): bool
    {
        if (! in_array($status, [StatusPedidoEnum::INICIADO, StatusPedidoEnum::ABERTO], true)) {
            return false;
        }

        $observacao = 'Solicitado pelo app'.($motivo !== null ? ": {$motivo}" : '');

        try {
            if ($status === StatusPedidoEnum::INICIADO) {
                $this->status->rejeitar($pedido, null, MotivoCancelamentoEnum::CLIENTE_DESISTIU, $observacao);
            } else {
                $this->status->cancelar($pedido, null, MotivoCancelamentoEnum::CLIENTE_DESISTIU, $observacao);
            }
        } catch (TransicaoPedidoInvalidaException) {
            return false;
        }

        return true;
    }

    /** Alerta para a equipe decidir, uma vez só (o do primeiro pedido de cancelamento). */
    private function registrarSolicitacao(PedidoExterno $pedidoExterno, ?string $motivo, ?StatusPedidoEnum $status): void
    {
        $alertas = $pedidoExterno->alertas ?? [];

        if (collect($alertas)->contains('tipo', self::ALERTA_CANCELAMENTO_SOLICITADO)) {
            return;
        }

        $alertas[] = [
            'tipo' => self::ALERTA_CANCELAMENTO_SOLICITADO,
            'mensagem' => 'O app pediu o cancelamento '.self::momento($status).($motivo !== null ? " (motivo: {$motivo})" : '').'.',
        ];
        $pedidoExterno->alertas = $alertas;
    }

    /**
     * Em que ponto o pedido estava quando o app pediu o cancelamento:
     * "depois do início do preparo" só em PREPARANDO; nos demais, o rótulo do
     * status ("com o pedido já pronto", "já entregue"...).
     */
    private static function momento(?StatusPedidoEnum $status): string
    {
        return match ($status) {
            StatusPedidoEnum::PREPARANDO => 'depois do início do preparo',
            null => 'com o pedido em situação desconhecida',
            default => 'com o pedido já '.mb_strtolower($status->label()),
        };
    }
}

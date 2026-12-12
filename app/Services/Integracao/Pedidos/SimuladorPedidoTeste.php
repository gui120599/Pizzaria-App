<?php

namespace App\Services\Integracao\Pedidos;

use App\Enums\DirecaoMensagemEnum;
use App\Enums\EventoIntegracaoEnum;
use App\Enums\StatusMensagemEnum;
use App\Exceptions\SimulacaoPedidoTesteException;
use App\Models\IntegracaoMensagem;
use App\Models\PedidoExterno;
use App\Services\Integracao\Saida\PublicadorDeEventos;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Simulador de status dos pedidos de teste (Fase 4, D46 e D47): faz com o
 * pedido de teste o que a equipe faz com o pedido real no Painel de Pedidos,
 * seguindo o ciclo do contrato (desenho §5.4):
 *
 *     aguardando_aceite → aceito → em_preparo → pronto → retirado → concluido
 *     aguardando_aceite → recusado
 *     aceito | em_preparo | pronto | retirado → cancelado (pelo ERP)
 *
 * O cancelamento vale também depois do "Retirado", como o `cancelarEntregue`
 * do pedido real (D34). O `concluido` é interno (no pedido real, a venda foi
 * fechada): só o avanço automático chega nele, sem evento.
 *
 * Cada transição trava o pedido (lockForUpdate), grava o status do contrato,
 * o `status_atualizado_em`, o tempo estimado (aceite) e o motivo (recusa e
 * cancelamento), e publica o evento `pedido.*` (EventoIntegracaoEnum::
 * deStatusExterno) com `dados` de SituacaoPedidoExterno::de(), na mesma
 * transação. O corpo é igual ao de um pedido real no mesmo status, com
 * `pedido_id` nulo. A mensagem de saída fica sem pedido (não há pedido no
 * ERP); a ordem por pedido da D36 vale do mesmo jeito, pelo canal e pelo
 * `dados.id_externo` do corpo (EnviadorDeWebhook). O avanço automático
 * também espera: não anda o pedido enquanto houver aviso dele pendente.
 *
 * Transição que não vale para o status atual lança
 * SimulacaoPedidoTesteException (mensagem em pt-BR, para a tela mostrar).
 */
class SimuladorPedidoTeste
{
    public const ACEITAR = 'aceitar';

    public const INICIAR_PREPARO = 'iniciar_preparo';

    public const PRONTO = 'pronto';

    public const RETIRADO = 'retirado';

    public const CONCLUIR = 'concluir';

    public const RECUSAR = 'recusar';

    public const CANCELAR = 'cancelar';

    /** Tempo estimado do aceite automático (D47). */
    public const MINUTOS_PADRAO = 30;

    public const MINUTOS_MINIMO = 5;

    public const MINUTOS_MAXIMO = 240;

    /** Marcador na observação do pedido (ou de um item) que faz o avanço automático recusar (D47). */
    public const MARCADOR_RECUSA = '#recusar';

    public const MOTIVO_RECUSA_AUTOMATICA = 'Teste de recusa';

    /** Status em que o pedido de teste não anda mais. */
    public const TERMINAIS = [
        StatusExternoPedido::CONCLUIDO,
        StatusExternoPedido::RECUSADO,
        StatusExternoPedido::CANCELADO,
    ];

    /**
     * Ação => [status de origem aceitos, status de destino, o que se tentou
     * (para a mensagem de erro, depois de "não pode")].
     *
     * @var array<string, array{0: list<string>, 1: string, 2: string}>
     */
    private const TRANSICOES = [
        self::ACEITAR => [[StatusExternoPedido::AGUARDANDO_ACEITE], StatusExternoPedido::ACEITO, 'ser aceito'],
        self::INICIAR_PREPARO => [[StatusExternoPedido::ACEITO], StatusExternoPedido::EM_PREPARO, 'entrar em preparo'],
        self::PRONTO => [[StatusExternoPedido::EM_PREPARO], StatusExternoPedido::PRONTO, 'ficar pronto'],
        self::RETIRADO => [[StatusExternoPedido::PRONTO], StatusExternoPedido::RETIRADO, 'ser retirado'],
        self::CONCLUIR => [[StatusExternoPedido::RETIRADO], StatusExternoPedido::CONCLUIDO, 'ser concluído'],
        self::RECUSAR => [[StatusExternoPedido::AGUARDANDO_ACEITE], StatusExternoPedido::RECUSADO, 'ser recusado'],
        self::CANCELAR => [
            [StatusExternoPedido::ACEITO, StatusExternoPedido::EM_PREPARO, StatusExternoPedido::PRONTO, StatusExternoPedido::RETIRADO],
            StatusExternoPedido::CANCELADO,
            'ser cancelado',
        ],
    ];

    public function __construct(private PublicadorDeEventos $publicador) {}

    /** Se a ação vale para o status atual do contrato (as ações da tela só aparecem quando vale). */
    public static function podeAplicar(string $acao, ?string $status): bool
    {
        return isset(self::TRANSICOES[$acao]) && in_array($status, self::TRANSICOES[$acao][0], true);
    }

    /** @throws SimulacaoPedidoTesteException */
    public function aceitar(PedidoExterno $pedidoExterno, int $minutos = self::MINUTOS_PADRAO): PedidoExterno
    {
        if ($minutos < self::MINUTOS_MINIMO || $minutos > self::MINUTOS_MAXIMO) {
            throw SimulacaoPedidoTesteException::tempoInvalido($minutos);
        }

        return $this->executar($pedidoExterno, self::ACEITAR, ['tempo_estimado_minutos' => $minutos]);
    }

    /** @throws SimulacaoPedidoTesteException */
    public function iniciarPreparo(PedidoExterno $pedidoExterno): PedidoExterno
    {
        return $this->executar($pedidoExterno, self::INICIAR_PREPARO);
    }

    /** @throws SimulacaoPedidoTesteException */
    public function pronto(PedidoExterno $pedidoExterno): PedidoExterno
    {
        return $this->executar($pedidoExterno, self::PRONTO);
    }

    /** @throws SimulacaoPedidoTesteException */
    public function retirado(PedidoExterno $pedidoExterno): PedidoExterno
    {
        return $this->executar($pedidoExterno, self::RETIRADO);
    }

    /**
     * Recusa do pedido aguardando aceite. O motivo vai como texto para o
     * `motivo` do contrato (no pedido real, "Rótulo (observação)").
     *
     * @throws SimulacaoPedidoTesteException
     */
    public function recusar(PedidoExterno $pedidoExterno, string $motivo): PedidoExterno
    {
        return $this->executar($pedidoExterno, self::RECUSAR, ['motivo_externo' => self::textoDoMotivo($motivo)]);
    }

    /**
     * Cancelamento feito pelo ERP, depois do aceite (inclusive retirado). Gera
     * `pedido.cancelado`, como no pedido real; o cancelamento pedido pelo app
     * é o CancelamentoPedidoExterno, sem evento (D35).
     *
     * @throws SimulacaoPedidoTesteException
     */
    public function cancelar(PedidoExterno $pedidoExterno, string $motivo): PedidoExterno
    {
        return $this->executar($pedidoExterno, self::CANCELAR, ['motivo_externo' => self::textoDoMotivo($motivo)]);
    }

    /**
     * Um passo do avanço automático (D47): aguardando → aceito (30 min) →
     * em_preparo → pronto → retirado → concluido. Aguardando aceite com
     * `#recusar` na observação do pedido ou de algum item é recusado com
     * "Teste de recusa". O status é lido com o pedido travado, então dois
     * avanços ao mesmo tempo não pulam passo.
     *
     * Com aviso `pedido.*` do pedido ainda pendente (o webhook do parceiro
     * falhou e está em retentativa), o pedido fica parado até o aviso sair ou
     * falhar de vez: assim os avisos não se acumulam atrás do que falhou.
     *
     * @return bool se o pedido andou (false quando já está num status terminal ou espera um aviso pendente)
     *
     * @throws SimulacaoPedidoTesteException quando o pedido não é de teste
     */
    public function avancarUmPasso(PedidoExterno $pedidoExterno): bool
    {
        $this->garantirTeste($pedidoExterno);

        return DB::transaction(function () use ($pedidoExterno): bool {
            $registro = $this->travar($pedidoExterno);

            if (self::temAvisoPendente($registro)) {
                return false;
            }

            [$acao, $atributos] = match ($registro->status_externo) {
                StatusExternoPedido::AGUARDANDO_ACEITE => self::pedeRecusa($registro)
                    ? [self::RECUSAR, ['motivo_externo' => self::MOTIVO_RECUSA_AUTOMATICA]]
                    : [self::ACEITAR, ['tempo_estimado_minutos' => self::MINUTOS_PADRAO]],
                StatusExternoPedido::ACEITO => [self::INICIAR_PREPARO, []],
                StatusExternoPedido::EM_PREPARO => [self::PRONTO, []],
                StatusExternoPedido::PRONTO => [self::RETIRADO, []],
                StatusExternoPedido::RETIRADO => [self::CONCLUIR, []],
                default => [null, []],
            };

            if ($acao === null) {
                return false;
            }

            $this->aplicar($registro, $acao, $atributos);
            $pedidoExterno->setRawAttributes($registro->getAttributes(), true);

            return true;
        });
    }

    /**
     * Se o pedido pede a recusa automática: `#recusar` (sem diferenciar
     * maiúsculas) na `observacao` do pedido ou na de algum item, como o app
     * mandou (payload_original).
     */
    public static function pedeRecusa(PedidoExterno $pedidoExterno): bool
    {
        $payload = $pedidoExterno->payload_original ?? [];
        $observacoes = [$payload['observacao'] ?? null];

        foreach ((array) ($payload['itens'] ?? []) as $item) {
            $observacoes[] = is_array($item) ? ($item['observacao'] ?? null) : null;
        }

        foreach ($observacoes as $observacao) {
            if (is_string($observacao) && Str::contains($observacao, self::MARCADOR_RECUSA, ignoreCase: true)) {
                return true;
            }
        }

        return false;
    }

    /** Se há aviso `pedido.*` de saída do pedido de teste ainda pendente no canal. */
    public static function temAvisoPendente(PedidoExterno $pedidoExterno): bool
    {
        return IntegracaoMensagem::query()
            ->where('direcao', DirecaoMensagemEnum::SAIDA->value)
            ->where('status', StatusMensagemEnum::PENDENTE->value)
            ->doMesmoPedidoDeTeste((int) $pedidoExterno->canal_id, (string) $pedidoExterno->id_externo)
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $atributos
     *
     * @throws SimulacaoPedidoTesteException
     */
    private function executar(PedidoExterno $pedidoExterno, string $acao, array $atributos = []): PedidoExterno
    {
        $this->garantirTeste($pedidoExterno);

        return DB::transaction(function () use ($pedidoExterno, $acao, $atributos): PedidoExterno {
            $registro = $this->travar($pedidoExterno);
            $this->aplicar($registro, $acao, $atributos);

            return $pedidoExterno->setRawAttributes($registro->getAttributes(), true);
        });
    }

    private function travar(PedidoExterno $pedidoExterno): PedidoExterno
    {
        return PedidoExterno::query()->whereKey($pedidoExterno->getKey())->lockForUpdate()->firstOrFail();
    }

    /**
     * Confere a transição sobre o registro travado, grava e publica o evento
     * do novo status (o `concluido` não tem evento).
     *
     * @param  array<string, mixed>  $atributos
     *
     * @throws SimulacaoPedidoTesteException
     */
    private function aplicar(PedidoExterno $registro, string $acao, array $atributos): void
    {
        [$origens, $destino, $descricao] = self::TRANSICOES[$acao];

        if (! in_array($registro->status_externo, $origens, true)) {
            throw SimulacaoPedidoTesteException::transicaoInvalida($registro, $descricao, StatusExternoPedido::rotulo((string) $registro->status_externo));
        }

        $registro->forceFill([
            ...$atributos,
            'status_externo' => $destino,
            'status_atualizado_em' => now(),
        ])->save();

        $evento = EventoIntegracaoEnum::deStatusExterno($destino);
        $canal = $registro->canal;

        if ($evento !== null && $canal !== null) {
            $this->publicador->publicar($canal, $evento, SituacaoPedidoExterno::de($registro));
        }
    }

    /** @throws SimulacaoPedidoTesteException */
    private function garantirTeste(PedidoExterno $pedidoExterno): void
    {
        if (! $pedidoExterno->ehTeste()) {
            throw SimulacaoPedidoTesteException::naoEhTeste($pedidoExterno);
        }
    }

    private static function textoDoMotivo(string $motivo): ?string
    {
        $motivo = trim($motivo);

        return $motivo !== '' ? Str::limit($motivo, 255, '') : null;
    }
}

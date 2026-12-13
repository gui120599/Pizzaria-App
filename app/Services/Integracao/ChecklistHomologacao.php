<?php

namespace App\Services\Integracao;

use App\Enums\DirecaoMensagemEnum;
use App\Enums\StatusMensagemEnum;
use App\Models\CanalIntegracao;
use App\Models\IntegracaoMensagem;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Checklist de homologação do canal (Fase 4, D51): os 12 passos do roteiro,
 * marcados pelo que ficou registrado em integracao_mensagens, sem marcação
 * manual. Cada passo é feito na data da primeira mensagem que o comprova.
 *
 * - Entrada (requisição do app): `tipo` é o nome da rota sem o prefixo
 *   `parceiros.v1.` (RegistroMensagensService) e o `http_status` é o que a
 *   API respondeu. Em modo teste toda requisição é registrada (D50),
 *   inclusive as consultas bem-sucedidas.
 * - Saída (webhook): `tipo` é o evento e conta só a mensagem `enviado` (o app
 *   respondeu 2xx).
 *
 * Simplificações: o passo 8 ("cancelou aguardando aceite") é qualquer
 * cancelamento respondido com 200, e o passo 9 é qualquer cancelamento
 * respondido com 409. Uma consulta agregada só, para a tela.
 */
class ChecklistHomologacao
{
    /**
     * chave => [passo, direção, tipo, HTTP exigido (null = qualquer 2xx, para a saída enviada)].
     *
     * @var array<string, array{0: string, 1: DirecaoMensagemEnum, 2: string, 3: ?int}>
     */
    private const PASSOS = [
        'consultou_loja' => ['Consultou a loja (GET /loja)', DirecaoMensagemEnum::ENTRADA, 'loja', 200],
        'baixou_catalogo' => ['Baixou o catálogo (GET /catalogo)', DirecaoMensagemEnum::ENTRADA, 'catalogo', 200],
        'consultou_versao' => ['Consultou a versão do catálogo (GET /catalogo/versao)', DirecaoMensagemEnum::ENTRADA, 'catalogo.versao', 200],
        'enviou_pedido' => ['Enviou um pedido aceito (POST /pedidos → 201)', DirecaoMensagemEnum::ENTRADA, 'pedidos.store', 201],
        'reenviou_pedido' => ['Reenviou o mesmo pedido e recebeu 200 com o mesmo id', DirecaoMensagemEnum::ENTRADA, 'pedidos.store', 200],
        'recebeu_422' => ['Recebeu um 422 de validação (POST /pedidos)', DirecaoMensagemEnum::ENTRADA, 'pedidos.store', 422],
        'consultou_pedido' => ['Consultou um pedido (GET /pedidos/{id})', DirecaoMensagemEnum::ENTRADA, 'pedidos.show', 200],
        'cancelou_aguardando' => ['Cancelou um pedido aguardando aceite (200)', DirecaoMensagemEnum::ENTRADA, 'pedidos.cancelar', 200],
        'cancelamento_negado' => ['Recebeu 409 ao cancelar depois do preparo', DirecaoMensagemEnum::ENTRADA, 'pedidos.cancelar', 409],
        'evento_teste' => ['Evento de teste entregue (teste.ping, 2xx)', DirecaoMensagemEnum::SAIDA, 'teste.ping', null],
        'ciclo_webhook' => ['Ciclo completo entregue por webhook (pedido.retirado, 2xx)', DirecaoMensagemEnum::SAIDA, 'pedido.retirado', null],
        'recusa_webhook' => ['Recusa entregue por webhook (pedido.recusado, 2xx)', DirecaoMensagemEnum::SAIDA, 'pedido.recusado', null],
    ];

    /**
     * Os 12 passos na ordem do roteiro, com a data da primeira mensagem que
     * comprova cada um (null = pendente). Uma consulta.
     *
     * @return list<array{chave: string, passo: string, feito_em: ?CarbonInterface}>
     */
    public static function para(CanalIntegracao $canal): array
    {
        $primeiras = self::primeirasMensagens($canal);

        $passos = [];

        foreach (self::PASSOS as $chave => [$passo, $direcao, $tipo, $http]) {
            $passos[] = [
                'chave' => $chave,
                'passo' => $passo,
                'feito_em' => $primeiras[self::chave($direcao->value, $tipo, $direcao === DirecaoMensagemEnum::SAIDA ? null : $http)] ?? null,
            ];
        }

        return $passos;
    }

    /**
     * Quantos passos já foram feitos.
     *
     * @param  list<array{chave: string, passo: string, feito_em: ?CarbonInterface}>  $passos
     */
    public static function feitos(array $passos): int
    {
        return count(array_filter($passos, fn (array $passo): bool => $passo['feito_em'] !== null));
    }

    /** Total de passos do roteiro. */
    public static function total(): int
    {
        return count(self::PASSOS);
    }

    /**
     * Primeira mensagem de cada combinação que interessa ao checklist:
     * entradas por tipo e HTTP; saídas enviadas por tipo (o HTTP não entra
     * na chave: `enviado` já é 2xx).
     *
     * @return array<string, CarbonInterface>
     */
    private static function primeirasMensagens(CanalIntegracao $canal): array
    {
        $tiposEntrada = [];
        $tiposSaida = [];

        foreach (self::PASSOS as [, $direcao, $tipo]) {
            if ($direcao === DirecaoMensagemEnum::SAIDA) {
                $tiposSaida[] = $tipo;
            } else {
                $tiposEntrada[] = $tipo;
            }
        }

        $linhas = IntegracaoMensagem::query()
            ->toBase()
            ->select(['direcao', 'tipo', DB::raw("CASE WHEN direcao = 'saida' THEN NULL ELSE http_status END AS http"), DB::raw('MIN(created_at) AS primeira')])
            ->where('canal_id', $canal->getKey())
            ->where(fn ($query) => $query
                ->where(fn ($entrada) => $entrada
                    ->where('direcao', DirecaoMensagemEnum::ENTRADA->value)
                    ->whereIn('tipo', array_values(array_unique($tiposEntrada))))
                ->orWhere(fn ($saida) => $saida
                    ->where('direcao', DirecaoMensagemEnum::SAIDA->value)
                    ->where('status', StatusMensagemEnum::ENVIADO->value)
                    ->whereIn('tipo', array_values(array_unique($tiposSaida)))))
            ->groupBy('direcao', 'tipo', 'http')
            ->get();

        $primeiras = [];

        foreach ($linhas as $linha) {
            $primeiras[self::chave((string) $linha->direcao, (string) $linha->tipo, $linha->http !== null ? (int) $linha->http : null)] = Carbon::parse($linha->primeira);
        }

        return $primeiras;
    }

    private static function chave(string $direcao, string $tipo, ?int $http): string
    {
        return $direcao.'|'.$tipo.'|'.($http ?? '');
    }
}

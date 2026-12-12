<?php

namespace App\Console\Commands;

use App\Enums\DirecaoMensagemEnum;
use App\Enums\StatusMensagemEnum;
use App\Models\CanalIntegracao;
use App\Models\IntegracaoMensagem;
use App\Services\Integracao\Saida\EnviadorDeWebhook;
use App\Services\Integracao\Saida\ResultadoEnvio;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Throwable;

/**
 * Envia os avisos de saída (webhooks) pendentes e vencidos dos canais ativos
 * com URL (D31, D32): as retentativas e o que o envio logo depois da resposta
 * não conseguiu mandar. Lote limitado e parada depois de LIMITE_SEGUNDOS para
 * não segurar processo PHP (F11). A reserva de cada linha fica no
 * EnviadorDeWebhook, então rodar junto com o job não envia duas vezes.
 *
 * Um erro numa mensagem é reportado, conta como falha e o lote segue com as
 * outras. O comando ignora a trava de "app sem conexão" do envio imediato.
 */
class IntegracaoEnviarMensagens extends Command
{
    /** Depois disso não pega mensagem nova (cada envio pode levar até 8 s). */
    public const LIMITE_SEGUNDOS = 40;

    protected $signature = 'integracao:enviar-mensagens {--limite=30 : Máximo de mensagens por execução}';

    protected $description = 'Envia aos apps de delivery os avisos (webhooks) pendentes, com retentativas';

    public function handle(EnviadorDeWebhook $enviador): int
    {
        $inicio = microtime(true);
        $limite = max(1, (int) $this->option('limite'));

        $ids = $this->pendentesVencidas()->limit($limite)->pluck('id');

        $contagem = [
            ResultadoEnvio::ENVIADO => 0,
            ResultadoEnvio::REAGENDADO => 0,
            ResultadoEnvio::FALHOU => 0,
            ResultadoEnvio::PULADO => 0,
        ];

        foreach ($ids as $id) {
            if (microtime(true) - $inicio >= self::LIMITE_SEGUNDOS) {
                break;
            }

            try {
                $mensagem = IntegracaoMensagem::find($id);

                if ($mensagem === null) {
                    continue;
                }

                $contagem[$enviador->enviar($mensagem)->situacao]++;
            } catch (Throwable $erro) {
                report($erro);
                $contagem[ResultadoEnvio::FALHOU]++;
            }
        }

        $this->info(sprintf(
            'Enviadas: %d. Reagendadas: %d. Falharam: %d. Puladas: %d.',
            $contagem[ResultadoEnvio::ENVIADO],
            $contagem[ResultadoEnvio::REAGENDADO],
            $contagem[ResultadoEnvio::FALHOU],
            $contagem[ResultadoEnvio::PULADO],
        ));

        return self::SUCCESS;
    }

    /**
     * Saídas pendentes com a próxima tentativa nula ou vencida, de canais
     * ativos com URL, por ordem de id. Deixa de fora a que tem uma anterior
     * do mesmo pedido pendente e ainda não vencida (D36): ela só seria pulada
     * e gastaria lugar no lote. Se a anterior está vencida, vem antes na lista
     * e, saindo, libera esta na mesma passada. O evento `pedido.*` de pedido
     * de teste (D45, `pedido_id` nulo) segue a mesma regra, com o pedido
     * identificado pelo canal e pelo `dados.id_externo` do corpo.
     *
     * @return Builder<IntegracaoMensagem>
     */
    private function pendentesVencidas(): Builder
    {
        $agora = now();

        return IntegracaoMensagem::query()
            ->where('direcao', DirecaoMensagemEnum::SAIDA->value)
            ->where('status', StatusMensagemEnum::PENDENTE->value)
            ->where(fn (Builder $query) => $query
                ->whereNull('proxima_tentativa_em')
                ->orWhere('proxima_tentativa_em', '<=', $agora))
            ->whereIn('canal_id', CanalIntegracao::query()
                ->ativos()
                ->whereNotNull('webhook_url')
                ->where('webhook_url', '<>', '')
                ->select('id'))
            ->whereNotExists(fn (QueryBuilder $query) => $query
                ->selectRaw('1')
                ->from('integracao_mensagens as anterior')
                ->whereColumn('anterior.pedido_id', 'integracao_mensagens.pedido_id')
                ->whereColumn('anterior.id', '<', 'integracao_mensagens.id')
                ->where('anterior.direcao', DirecaoMensagemEnum::SAIDA->value)
                ->where('anterior.status', StatusMensagemEnum::PENDENTE->value)
                ->where('anterior.proxima_tentativa_em', '>', $agora))
            ->whereNotExists(fn (QueryBuilder $query) => $query
                ->selectRaw('1')
                ->from('integracao_mensagens as anterior')
                ->whereNull('integracao_mensagens.pedido_id')
                ->where('integracao_mensagens.tipo', 'like', IntegracaoMensagem::PREFIXO_EVENTO_PEDIDO.'%')
                ->whereNull('anterior.pedido_id')
                ->where('anterior.tipo', 'like', IntegracaoMensagem::PREFIXO_EVENTO_PEDIDO.'%')
                ->whereColumn('anterior.canal_id', 'integracao_mensagens.canal_id')
                ->whereColumn('anterior.payload->dados->id_externo', 'integracao_mensagens.payload->dados->id_externo')
                ->whereColumn('anterior.id', '<', 'integracao_mensagens.id')
                ->where('anterior.direcao', DirecaoMensagemEnum::SAIDA->value)
                ->where('anterior.status', StatusMensagemEnum::PENDENTE->value)
                ->where('anterior.proxima_tentativa_em', '>', $agora))
            ->orderBy('id');
    }
}

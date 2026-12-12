<?php

namespace App\Services\Integracao\Saida;

use App\Enums\DirecaoMensagemEnum;
use App\Enums\StatusMensagemEnum;
use App\Models\CanalIntegracao;
use App\Models\IntegracaoMensagem;
use App\Notifications\Integracao\MensagemIntegracaoFalhouNotification;
use App\Services\Cozinha\ProducaoService;
use App\Services\Integracao\RegistroMensagensService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

/**
 * Envia ao app a mensagem de saída gravada pelo PublicadorDeEventos: reserva
 * a linha (D31), respeita a ordem por pedido (D36) e o canal inativo (D37),
 * assina o corpo (D33) e aplica as retentativas e os limites (D32).
 *
 * Quem chama: EnviarMensagemIntegracaoJob (primeira tentativa, depois da
 * resposta), o comando integracao:enviar-mensagens (retentativas), a tela de
 * mensagens (reenviar) e o evento de teste do canal (enviarAgora).
 */
class EnviadorDeWebhook
{
    /** Tentativas antes de a mensagem virar `falhou` (D32). */
    public const MAXIMO_TENTATIVAS = 5;

    /** Espera, em minutos, depois da 1ª, 2ª, 3ª e 4ª tentativa que falhou (D32). */
    public const ESPERAS_MINUTOS = [1, 5, 15, 60];

    /** Por quanto tempo a reserva segura a linha contra um segundo envio (D31). */
    public const MINUTOS_RESERVA = 2;

    /** Prefixo da chave de cache do aviso de falha aos gestores (dedupe por canal, D41). */
    public const CHAVE_AVISO_FALHA = 'integracao:mensagem-falhou-notificado:';

    /**
     * Prefixo da trava de "app sem conexão" por canal: depois de uma falha de
     * conexão (recusada ou tempo esgotado), o envio logo depois da resposta
     * (EnviarMensagemIntegracaoJob) não tenta por SEGUNDOS_SEM_CONEXAO e deixa
     * a mensagem para o comando. Assim um app fora do ar não segura um
     * processo PHP de 3 a 8 s a cada fato do balcão. O comando, o reenvio e
     * o evento de teste ignoram a trava.
     */
    public const CHAVE_SEM_CONEXAO = 'integracao:canal-sem-conexao:';

    public const SEGUNDOS_SEM_CONEXAO = 60;

    /** Texto que substitui a URL do canal nos erros gravados e notificados (pode ter token ou usuário e senha). */
    public const URL_MASCARADA = '[URL do webhook]';

    private const SEGUNDOS_CONEXAO = 3;

    private const SEGUNDOS_TOTAL = 8;

    private const LIMITE_ERRO = 1000;

    public function __construct(private readonly RegistroMensagensService $registro) {}

    /**
     * Uma tentativa com retentativa: se falhar, reagenda (+1, +5, +15, +60 min)
     * e, na quinta, marca `falhou` e avisa os gestores.
     */
    public function enviar(IntegracaoMensagem $mensagem): ResultadoEnvio
    {
        return $this->tentar($mensagem, tentativaUnica: false);
    }

    /**
     * Uma tentativa só, sem reagendar e sem avisar os gestores: se falhar, a
     * mensagem vira `falhou` na hora. Para o evento de teste do canal (D42),
     * que mostra o resultado na tela.
     *
     * `ignorarCanalInativo`: envia mesmo com o canal desativado. O evento de
     * teste usa porque a homologação acontece antes de ativar o canal. Canal
     * excluído ou sem URL continua recusado.
     */
    public function enviarAgora(IntegracaoMensagem $mensagem, bool $ignorarCanalInativo = false): ResultadoEnvio
    {
        return $this->tentar($mensagem, tentativaUnica: true, ignorarCanalInativo: $ignorarCanalInativo);
    }

    /**
     * Reenvio pela tela (D40): só saída `falhou` ou `enviado`. Volta para
     * `pendente` com as tentativas zeradas e envia agora, com o mesmo corpo
     * e o mesmo `id_evento` (o app deduplica por ele).
     */
    public function reenviar(IntegracaoMensagem $mensagem): ResultadoEnvio
    {
        $voltou = IntegracaoMensagem::query()
            ->whereKey($mensagem->id)
            ->where('direcao', DirecaoMensagemEnum::SAIDA->value)
            ->whereIn('status', [StatusMensagemEnum::FALHOU->value, StatusMensagemEnum::ENVIADO->value])
            ->update([
                'status' => StatusMensagemEnum::PENDENTE->value,
                'tentativas' => 0,
                'proxima_tentativa_em' => null,
                'ultimo_erro' => null,
                'enviado_em' => null,
            ]);

        if ($voltou === 0) {
            return ResultadoEnvio::pulado('Só dá para reenviar aviso de saída já enviado ou que falhou.');
        }

        return $this->enviar($mensagem->refresh());
    }

    /**
     * Depois da reserva, qualquer erro (corpo que não monta, segredo que não
     * decifra, banco) vira falha registrada: conta a tentativa, grava o erro
     * e segue as retentativas. Sem isso a linha ficaria reservada e voltaria
     * a cada 2 minutos sem nunca gastar tentativa, e o erro derrubaria o lote
     * do comando.
     */
    private function tentar(IntegracaoMensagem $mensagem, bool $tentativaUnica, bool $ignorarCanalInativo = false): ResultadoEnvio
    {
        if ($mensagem->direcao !== DirecaoMensagemEnum::SAIDA) {
            return ResultadoEnvio::pulado('Só mensagens de saída são enviadas.');
        }

        if (! $this->reservar($mensagem)) {
            return ResultadoEnvio::pulado('A mensagem não está pendente e vencida, ou outro envio já a reservou.');
        }

        $canal = null;

        try {
            $mensagem->refresh();
            $canal = CanalIntegracao::withTrashed()->find($mensagem->canal_id);

            if ($canal === null || $canal->trashed() || (! $canal->ativo && ! $ignorarCanalInativo) || blank($canal->webhook_url)) {
                $motivo = 'Canal inativo, excluído ou sem URL do webhook.';

                if ($tentativaUnica) {
                    return $this->registrar($mensagem, null, $motivo, null, null, tentativaUnica: true, contaTentativa: false);
                }

                $this->liberar($mensagem);

                return ResultadoEnvio::pulado($motivo.' A mensagem espera o canal voltar.');
            }

            if ($this->temAnteriorPendenteDoPedido($mensagem)) {
                $this->liberar($mensagem);

                return ResultadoEnvio::pulado('Há aviso anterior do mesmo pedido pendente: este sai depois dele.');
            }

            $erroDeConfiguracao = $this->erroDeConfiguracao($canal);

            if ($erroDeConfiguracao !== null) {
                return $this->registrar($mensagem, null, $erroDeConfiguracao, null, null, $tentativaUnica, contaTentativa: true, canal: $canal);
            }

            return $this->postar($mensagem, $canal, $tentativaUnica);
        } catch (Throwable $erro) {
            report($erro);

            return $this->registrar($mensagem, null, self::erroInesperado($erro), null, null, $tentativaUnica, contaTentativa: true, canal: $canal);
        }
    }

    /**
     * Canal que não dá para avisar como está cadastrado: não envia e registra
     * a falha com o motivo, para aparecer na tela de mensagens (D43: https
     * fora do modo teste; D33: todo aviso vai assinado).
     */
    private function erroDeConfiguracao(CanalIntegracao $canal): ?string
    {
        $url = mb_strtolower((string) $canal->webhook_url);

        if (! str_starts_with($url, 'https://') && ! str_starts_with($url, 'http://')) {
            return 'A URL do webhook precisa começar com https://.';
        }

        if (! $canal->modo_teste && ! str_starts_with($url, 'https://')) {
            return 'A URL do webhook precisa ser https:// fora do modo teste.';
        }

        if (blank($canal->webhook_segredo)) {
            return 'Canal sem segredo do webhook: cadastre o segredo e reenvie.';
        }

        return null;
    }

    private static function erroInesperado(Throwable $erro): string
    {
        if ($erro instanceof DecryptException) {
            return 'Não deu para ler o segredo do webhook: cadastre o segredo de novo e reenvie.';
        }

        return 'Erro ao preparar o envio: '.$erro->getMessage();
    }

    /** Se o canal está na trava de "app sem conexão" (EnviarMensagemIntegracaoJob não tenta enquanto isso). */
    public static function canalSemConexao(int $canalId): bool
    {
        return Cache::has(self::CHAVE_SEM_CONEXAO.$canalId);
    }

    /**
     * Reserva atômica (D31): empurra a próxima tentativa para daqui a
     * MINUTOS_RESERVA só se a linha está pendente e vencida. O job e o
     * comando podem chamar ao mesmo tempo; só um consegue.
     */
    private function reservar(IntegracaoMensagem $mensagem): bool
    {
        $agora = now();

        return IntegracaoMensagem::query()
            ->whereKey($mensagem->id)
            ->where('direcao', DirecaoMensagemEnum::SAIDA->value)
            ->where('status', StatusMensagemEnum::PENDENTE->value)
            ->where(fn (Builder $query) => $query
                ->whereNull('proxima_tentativa_em')
                ->orWhere('proxima_tentativa_em', '<=', $agora))
            ->update(['proxima_tentativa_em' => $agora->copy()->addMinutes(self::MINUTOS_RESERVA)]) === 1;
    }

    /**
     * Desfaz a reserva sem gastar tentativa (canal inativo, D37; outra do
     * pedido na frente, D36). Volta para `proxima_tentativa_em` nula: a
     * reserva só pega linha já vencida, então nula equivale ao que era e não
     * fura o intervalo das retentativas. O comando só pega canais ativos, por
     * isso ela fica parada até o canal voltar.
     */
    private function liberar(IntegracaoMensagem $mensagem): void
    {
        IntegracaoMensagem::query()
            ->whereKey($mensagem->id)
            ->where('status', StatusMensagemEnum::PENDENTE->value)
            ->update(['proxima_tentativa_em' => null]);
    }

    /**
     * D36: a mensagem de um pedido só sai depois que as anteriores dele saíram
     * ou falharam. O pedido de teste (D45) não tem pedido no ERP: o evento
     * `pedido.*` dele sai com `pedido_id` nulo e é identificado pelo canal e
     * pelo `dados.id_externo` do corpo (IntegracaoMensagem::scopeDoMesmoPedidoDeTeste).
     */
    private function temAnteriorPendenteDoPedido(IntegracaoMensagem $mensagem): bool
    {
        $anteriores = IntegracaoMensagem::query()
            ->where('direcao', DirecaoMensagemEnum::SAIDA->value)
            ->where('status', StatusMensagemEnum::PENDENTE->value)
            ->where('id', '<', $mensagem->id);

        if ($mensagem->pedido_id !== null) {
            return $anteriores->where('pedido_id', $mensagem->pedido_id)->exists();
        }

        $idExterno = $mensagem->idExternoDoPedidoDeTeste();

        if ($idExterno === null) {
            return false;
        }

        return $anteriores->doMesmoPedidoDeTeste((int) $mensagem->canal_id, $idExterno)->exists();
    }

    private function postar(IntegracaoMensagem $mensagem, CanalIntegracao $canal, bool $tentativaUnica): ResultadoEnvio
    {
        $idEvento = (string) ($mensagem->payload['id_evento'] ?? '');
        $corpo = $this->corpo($mensagem);

        $cabecalhos = [
            'X-Evento' => $mensagem->tipo,
            'X-Id-Evento' => $idEvento,
            'X-Tentativa' => (string) ($mensagem->tentativas + 1),
        ];

        $cabecalhos['X-Assinatura'] = 'sha256='.hash_hmac('sha256', $corpo, (string) $canal->webhook_segredo);

        $httpStatus = null;
        $resposta = null;
        $erro = null;
        $inicio = hrtime(true);

        try {
            $response = Http::withBody($corpo, 'application/json')
                ->withHeaders($cabecalhos)
                ->connectTimeout(self::SEGUNDOS_CONEXAO)
                ->timeout(self::SEGUNDOS_TOTAL)
                ->withoutRedirecting()
                ->post((string) $canal->webhook_url);

            $httpStatus = $response->status();
            $resposta = $this->registro->corpo($response->body());
            Cache::forget(self::CHAVE_SEM_CONEXAO.$canal->id);

            if (! $response->successful()) {
                $erro = $this->erroHttp($response);
            }
        } catch (ConnectionException $e) {
            Cache::put(self::CHAVE_SEM_CONEXAO.$canal->id, true, now()->addSeconds(self::SEGUNDOS_SEM_CONEXAO));
            $erro = 'Sem resposta do app (conexão recusada ou tempo esgotado): '.$e->getMessage();
        } catch (Throwable $e) {
            report($e);
            $erro = 'Erro ao enviar: '.$e->getMessage();
        }

        $milissegundos = (int) round((hrtime(true) - $inicio) / 1_000_000);

        return $this->registrar($mensagem, $httpStatus, $erro, $resposta, $milissegundos, $tentativaUnica, contaTentativa: true, idEventoEnviado: $idEvento, canal: $canal);
    }

    /**
     * Corpo da D33, gerado uma vez e assinado nestes bytes exatos. As chaves
     * do topo são reordenadas (`evento`, `id_evento`, `ocorrido_em`, `dados`)
     * porque o JSON do MySQL devolve o `payload` em outra ordem.
     */
    private function corpo(IntegracaoMensagem $mensagem): string
    {
        $payload = (array) $mensagem->payload;
        $dados = $payload['dados'] ?? [];

        return json_encode([
            'evento' => $payload['evento'] ?? $mensagem->tipo,
            'id_evento' => $payload['id_evento'] ?? null,
            'ocorrido_em' => $payload['ocorrido_em'] ?? null,
            'dados' => $dados === [] ? new stdClass : $dados,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    private function erroHttp(Response $response): string
    {
        $status = $response->status();

        if ($response->redirect()) {
            $destino = $response->header('Location');

            return "O app respondeu com redirecionamento (HTTP {$status})".($destino !== '' ? " para {$destino}" : '').', que não é seguido. Confira a URL do webhook.';
        }

        return "O app respondeu HTTP {$status}.";
    }

    /**
     * Grava o resultado da tentativa (D32) com a linha travada. Só vale se a
     * linha ainda está pendente com o mesmo `id_evento` enviado: o publicador
     * pode trocar o corpo de uma `catalogo.atualizado` pendente enquanto o
     * HTTP está no ar. Nesse caso a mensagem continua pendente, sem contar a
     * tentativa, e o corpo novo sai na próxima passada do comando.
     *
     * @param  array<array-key, mixed>|null  $resposta
     */
    private function registrar(
        IntegracaoMensagem $mensagem,
        ?int $httpStatus,
        ?string $erro,
        ?array $resposta,
        ?int $milissegundos,
        bool $tentativaUnica,
        bool $contaTentativa,
        ?string $idEventoEnviado = null,
        ?CanalIntegracao $canal = null,
    ): ResultadoEnvio {
        if ($erro !== null && $canal !== null) {
            $erro = self::mascararUrl($erro, (string) $canal->webhook_url);
        }

        $gravada = DB::transaction(function () use ($mensagem, $httpStatus, $erro, $resposta, $tentativaUnica, $contaTentativa, $idEventoEnviado): ?IntegracaoMensagem {
            $atual = IntegracaoMensagem::query()->lockForUpdate()->find($mensagem->id);

            if ($atual === null || $atual->status !== StatusMensagemEnum::PENDENTE) {
                return null;
            }

            if ($idEventoEnviado !== null && ($atual->payload['id_evento'] ?? null) !== $idEventoEnviado) {
                $atual->update(['proxima_tentativa_em' => null]);

                return null;
            }

            if ($contaTentativa) {
                $atual->tentativas++;
                $atual->http_status = $httpStatus;
                $atual->resposta = $resposta;
            }

            if ($erro === null) {
                $atual->status = StatusMensagemEnum::ENVIADO;
                $atual->enviado_em = now();
                $atual->ultimo_erro = null;
                $atual->proxima_tentativa_em = null;
            } else {
                $atual->ultimo_erro = Str::limit($erro, self::LIMITE_ERRO);
                $esgotou = $tentativaUnica || $atual->tentativas >= self::MAXIMO_TENTATIVAS;
                $atual->status = $esgotou ? StatusMensagemEnum::FALHOU : StatusMensagemEnum::PENDENTE;
                $atual->proxima_tentativa_em = $esgotou
                    ? null
                    : now()->addMinutes(self::ESPERAS_MINUTOS[max(0, $atual->tentativas - 1)]);
            }

            $atual->save();

            return $atual;
        });

        if ($gravada === null) {
            return new ResultadoEnvio(ResultadoEnvio::PULADO, $httpStatus, $milissegundos, 'O corpo da mensagem mudou durante o envio: a versão nova sai em seguida.');
        }

        $situacao = match ($gravada->status) {
            StatusMensagemEnum::ENVIADO => ResultadoEnvio::ENVIADO,
            StatusMensagemEnum::FALHOU => ResultadoEnvio::FALHOU,
            default => ResultadoEnvio::REAGENDADO,
        };

        if ($situacao === ResultadoEnvio::FALHOU && ! $tentativaUnica && $canal !== null) {
            $this->avisarFalha($gravada, $canal);
        }

        return new ResultadoEnvio($situacao, $httpStatus, $milissegundos, $gravada->ultimo_erro);
    }

    /**
     * Troca a URL do canal no texto do erro por URL_MASCARADA: o Guzzle e o
     * cURL põem a URL inteira na mensagem, e ela pode ter `?token=` ou
     * `usuario:senha@`. Cobre a URL inteira, sem query string e fragmento, e
     * as duas com a senha já trocada por `***` (como o Guzzle escreve).
     */
    public static function mascararUrl(string $erro, string $url): string
    {
        if (blank($url)) {
            return $erro;
        }

        $semQuery = (string) preg_replace('/[?#].*$/s', '', $url);
        $variantes = [];

        foreach ([$url, $semQuery] as $variante) {
            $variantes[] = $variante;
            $variantes[] = (string) preg_replace('#^([a-z][a-z0-9+.\-]*://)([^:@/]+):[^@/]*@#i', '$1$2:***@', $variante);
            $variantes[] = (string) preg_replace('#^([a-z][a-z0-9+.\-]*://)[^@/]+@#i', '$1', $variante);
        }

        $variantes = array_values(array_unique(array_filter($variantes, fn (string $variante): bool => $variante !== '')));
        usort($variantes, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        return str_ireplace($variantes, self::URL_MASCARADA, $erro);
    }

    /**
     * D41: notificação de banco aos gestores, no máximo uma por canal por
     * hora. Um erro ao notificar é só reportado: o resultado do envio já
     * está gravado.
     */
    private function avisarFalha(IntegracaoMensagem $mensagem, CanalIntegracao $canal): void
    {
        if (! Cache::add(self::CHAVE_AVISO_FALHA.$canal->id, true, now()->addHour())) {
            return;
        }

        try {
            Notification::send(
                ProducaoService::gestores(),
                new MensagemIntegracaoFalhouNotification($mensagem, $canal->nome, (string) $mensagem->ultimo_erro),
            );
        } catch (Throwable $erro) {
            report($erro);
        }
    }
}

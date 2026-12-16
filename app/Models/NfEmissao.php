<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Número de NF reservado para uma venda. Enquanto não for autorizado, o
 * reenvio da mesma venda reaproveita este registro (e o número); se nunca
 * for autorizado, vira lacuna a inutilizar (ver scopePendentesInutilizacao).
 */
class NfEmissao extends Model
{
    use SoftDeletes;

    public const STATUS_RESERVADO = 'Reservado';

    public const STATUS_FALHA_ENVIO = 'FalhaEnvio';

    public const STATUS_AUTORIZADA = 'Issued';

    /**
     * A SEFAZ recusou o número por já existir outra nota com ele (rejeição de
     * duplicidade com chave diferente). O número está ocupado lá: não volta a
     * ser usado nem entra na inutilização (ver ReenvioNfeService::reemitirComNovoNumero).
     */
    public const STATUS_NUMERO_DUPLICADO = 'NumeroDuplicado';

    /** Status de nota recusada pela NFe.io/SEFAZ. */
    public const STATUS_COM_ERRO = ['Error', 'IssueDenied', 'Failed', 'IssueFailed'];

    /** Status em que o número já foi efetivamente usado na SEFAZ e não pode ser reaproveitado. */
    public const STATUS_NUMERO_CONSUMIDO = ['Issued', 'Cancelled', 'CancelamentoSolicitado', self::STATUS_NUMERO_DUPLICADO];

    public const DECISAO_AUTOMATICA = 'automatica';

    public const DECISAO_MANUAL = 'manual';

    protected $table = 'nf_emissoes';

    protected $fillable = [
        'venda_id',
        'numeracao_id',
        'modelo',
        'serie',
        'numero',
        'status',
        'nfeio_id',
        'chave_acesso',
        'protocolo_autorizacao',
        'decisao_envio',
        'user_id',
        'enviada_em',
        'autorizada_em',
        'erro_envio',
        'motivo_rejeicao',
        'comprador_motivo_omissao',
    ];

    protected function casts(): array
    {
        return [
            'modelo' => 'integer',
            'serie' => 'integer',
            'numero' => 'integer',
            'enviada_em' => 'datetime',
            'autorizada_em' => 'datetime',
        ];
    }

    public function venda(): BelongsTo
    {
        return $this->belongsTo(Venda::class, 'venda_id');
    }

    public function numeracao(): BelongsTo
    {
        return $this->belongsTo(NfNumeracao::class, 'numeracao_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function numeroConsumido(): bool
    {
        return in_array($this->status, self::STATUS_NUMERO_CONSUMIDO, true);
    }

    /**
     * Espelha o status vindo da NFe.io (webhook/polling/cancelamento). O motivo
     * da rejeição acompanha o status de erro; autorizada, ele é limpo.
     */
    public function atualizarStatus(string $status, ?string $motivoRejeicao = null, ?string $chaveAcesso = null): void
    {
        $this->status = $status;
        $this->chave_acesso = $chaveAcesso ?? $this->chave_acesso;

        if (in_array($status, self::STATUS_COM_ERRO, true)) {
            $this->motivo_rejeicao = $motivoRejeicao ?? $this->motivo_rejeicao;
        } elseif ($status === self::STATUS_AUTORIZADA) {
            $this->motivo_rejeicao = null;
        }

        if ($status === self::STATUS_AUTORIZADA && ! $this->autorizada_em) {
            $this->autorizada_em = now();
        }

        $this->save();
    }

    /** Mantém o status alinhado com a NFe.io a partir do id da nota lá (webhook, polling, cancelamento). */
    public static function espelharStatus(?string $nfeioId, string $status, ?string $motivoRejeicao = null, ?string $chaveAcesso = null): void
    {
        if (blank($nfeioId)) {
            return;
        }

        static::where('nfeio_id', $nfeioId)->first()?->atualizarStatus($status, $motivoRejeicao, $chaveAcesso);
    }

    /**
     * Motivo da recusa num retorno da NFe.io (consulta ou webhook): a mensagem
     * do evento mais recente em lastEvents.events (ex.: AuthorizationWithFailed
     * → "Rejeicao: Duplicidade de NFC-e"). Só para status de erro: nota
     * autorizada pode ter evento de falha antigo no histórico.
     *
     * @param  array<string, mixed>  $retorno
     */
    public static function motivoDoRetorno(array $retorno): ?string
    {
        if (! in_array($retorno['status'] ?? null, self::STATUS_COM_ERRO, true)) {
            return null;
        }

        foreach ($retorno['lastEvents']['events'] ?? [] as $evento) {
            $mensagem = $evento['data']['message'] ?? null;

            if (is_string($mensagem) && trim($mensagem) !== '') {
                return mb_substr(trim($mensagem), 0, 2000);
            }
        }

        foreach (['flowMessage', 'statusReason', 'message'] as $chave) {
            if (is_string($retorno[$chave] ?? null) && trim($retorno[$chave]) !== '') {
                return mb_substr(trim($retorno[$chave]), 0, 2000);
            }
        }

        return null;
    }

    /**
     * Chave de acesso num retorno da NFe.io (consulta, listagem ou webhook).
     *
     * @param  array<string, mixed>  $retorno
     */
    public static function chaveDoRetorno(array $retorno): ?string
    {
        $chave = $retorno['authorization']['accessKey'] ?? null;

        return is_string($chave) && preg_match('/^\d{44}$/', $chave) ? $chave : null;
    }

    /** Rejeição por número já usado em outra nota na SEFAZ (duplicidade com chave de acesso diferente). */
    public function rejeitadaPorDuplicidade(): bool
    {
        return in_array($this->status, self::STATUS_COM_ERRO, true)
            && $this->motivo_rejeicao !== null
            && str_contains(mb_strtolower($this->motivo_rejeicao), 'duplicidade');
    }

    /** Chave de acesso da nota que já ocupa o número, quando a SEFAZ a informa na rejeição ([chNFe:...]). */
    public function chaveDaDuplicidade(): ?string
    {
        return preg_match('/(\d{44})/', (string) $this->motivo_rejeicao, $achado) ? $achado[1] : null;
    }

    /**
     * Números reservados há mais de 24h e nunca autorizados — candidatos à
     * inutilização na SEFAZ (a inutilização em si ainda não é feita pelo app).
     */
    public function scopePendentesInutilizacao(Builder $query): Builder
    {
        return $query->whereNotIn('status', self::STATUS_NUMERO_CONSUMIDO)
            ->where('created_at', '<', now()->subDay());
    }
}

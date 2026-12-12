<?php

namespace App\Models;

use App\Enums\DirecaoMensagemEnum;
use App\Enums\EventoIntegracaoEnum;
use App\Enums\StatusMensagemEnum;
use Database\Factories\IntegracaoMensagemFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Mensagem trocada com um canal de integração: requisição recebida (entrada)
 * ou webhook enviado (saida). `canal_id` nulo quando a requisição não se
 * autenticou.
 */
class IntegracaoMensagem extends Model
{
    /** @use HasFactory<IntegracaoMensagemFactory> */
    use HasFactory;

    protected $table = 'integracao_mensagens';

    protected $fillable = [
        'canal_id',
        'pedido_id',
        'direcao',
        'tipo',
        'metodo',
        'rota',
        'payload',
        'resposta',
        'status',
        'tentativas',
        'http_status',
        'ultimo_erro',
        'ip',
        'proxima_tentativa_em',
        'enviado_em',
    ];

    protected function casts(): array
    {
        return [
            'direcao' => DirecaoMensagemEnum::class,
            'status' => StatusMensagemEnum::class,
            'payload' => 'array',
            'resposta' => 'array',
            'tentativas' => 'integer',
            'http_status' => 'integer',
            'proxima_tentativa_em' => 'datetime',
            'enviado_em' => 'datetime',
        ];
    }

    /** @return BelongsTo<CanalIntegracao, $this> */
    public function canal(): BelongsTo
    {
        return $this->belongsTo(CanalIntegracao::class, 'canal_id')->withTrashed();
    }

    /** @return BelongsTo<Pedido, $this> */
    public function pedido(): BelongsTo
    {
        return $this->belongsTo(Pedido::class, 'pedido_id');
    }

    /**
     * Avisos de saída que falharam e pedem atenção (badge da tela, "Reenviar
     * falhas"). O `teste.ping` fica de fora: é tentativa única por natureza
     * (D42), o resultado já aparece na hora para quem testou, e um teste que
     * falhou não deve inflar o contador para sempre.
     *
     * @param  Builder<IntegracaoMensagem>  $query
     * @return Builder<IntegracaoMensagem>
     */
    public function scopeFalhasDeAviso(Builder $query): Builder
    {
        return $query
            ->where('direcao', DirecaoMensagemEnum::SAIDA->value)
            ->where('status', StatusMensagemEnum::FALHOU->value)
            ->where('tipo', '<>', EventoIntegracaoEnum::TESTE_PING->value);
    }

    /** Se é um aviso de saída que falhou e pede atenção (mesma regra de scopeFalhasDeAviso). */
    public function contaComoFalhaDeAviso(): bool
    {
        return $this->direcao === DirecaoMensagemEnum::SAIDA
            && $this->status === StatusMensagemEnum::FALHOU
            && $this->tipo !== EventoIntegracaoEnum::TESTE_PING->value;
    }
}

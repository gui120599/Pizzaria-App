<?php

namespace App\Models;

use App\Enums\DirecaoMensagemEnum;
use App\Enums\StatusMensagemEnum;
use Database\Factories\IntegracaoMensagemFactory;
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
}

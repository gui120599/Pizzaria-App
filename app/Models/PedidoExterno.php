<?php

namespace App\Models;

use App\Services\Integracao\Pedidos\StatusExternoPedido;
use Database\Factories\PedidoExternoFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Dados do pedido recebido de um app de delivery parceiro (origem
 * APP_PARCEIRO): id no app, status publicado no contrato
 * (StatusExternoPedido), valores como o app mandou e o payload original.
 * Um por pedido; (canal_id, id_externo) é único e garante a idempotência do
 * POST /pedidos. Todas as colunas são gravadas pelos serviços da integração.
 */
class PedidoExterno extends Model
{
    /** @use HasFactory<PedidoExternoFactory> */
    use HasFactory;

    protected $table = 'pedidos_externos';

    protected $fillable = [
        'pedido_id',
        'canal_id',
        'id_externo',
        'status_externo',
        'status_atualizado_em',
        'cliente_nome',
        'cliente_telefone',
        'valor_subtotal',
        'valor_desconto',
        'taxa_entrega_app',
        'valor_pago_online',
        'metodo_pagamento',
        'tempo_estimado_minutos',
        'motivo_externo',
        'cancelamento_solicitado_em',
        'alertas',
        'payload_original',
        'criado_no_app_em',
    ];

    protected function casts(): array
    {
        return [
            'status_atualizado_em' => 'datetime',
            'valor_subtotal' => 'decimal:2',
            'valor_desconto' => 'decimal:2',
            'taxa_entrega_app' => 'decimal:2',
            'valor_pago_online' => 'decimal:2',
            'tempo_estimado_minutos' => 'integer',
            'cancelamento_solicitado_em' => 'datetime',
            'alertas' => 'array',
            'payload_original' => 'array',
            'criado_no_app_em' => 'datetime',
        ];
    }

    /**
     * Com os excluídos: o pedido do ERP pode ser excluído (soft delete) e o
     * registro do app continua sendo dele (idempotência e 409 na API).
     *
     * @return BelongsTo<Pedido, $this>
     */
    public function pedido(): BelongsTo
    {
        return $this->belongsTo(Pedido::class, 'pedido_id')->withTrashed();
    }

    /** @return BelongsTo<CanalIntegracao, $this> */
    public function canal(): BelongsTo
    {
        return $this->belongsTo(CanalIntegracao::class, 'canal_id');
    }

    /**
     * Põe em status_externo o status do contrato que corresponde ao pedido
     * (StatusExternoPedido) e, se mudou, marca status_atualizado_em.
     *
     * Chamado pelo PedidoExternoStatusObserver a cada troca de status do
     * pedido (inclusive pelos caminhos com updateQuietly, que o chamam à mão).
     * Idempotente: as chamadas explícitas dos endpoints (consulta e
     * cancelamento) ficam como rede de segurança.
     *
     * @return bool se o status mudou
     */
    public function sincronizarStatus(?Pedido $pedido = null): bool
    {
        $status = StatusExternoPedido::de($pedido ?? $this->pedido, $this);

        if ($status === $this->status_externo) {
            return false;
        }

        $this->forceFill(['status_externo' => $status, 'status_atualizado_em' => now()])->save();

        return true;
    }
}

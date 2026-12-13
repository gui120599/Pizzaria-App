<?php

namespace App\Models;

use App\Services\Integracao\Pedidos\StatusExternoPedido;
use Database\Factories\PedidoExternoFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Dados do pedido recebido de um app de delivery parceiro (origem
 * APP_PARCEIRO): id no app, status publicado no contrato
 * (StatusExternoPedido), valores como o app mandou e o payload original.
 * Um por pedido; (canal_id, id_externo) é único e garante a idempotência do
 * POST /pedidos. Todas as colunas são gravadas pelos serviços da integração.
 *
 * Pedido de teste (Fase 4, D45): recebido por um canal em modo teste, não
 * tem pedido no ERP (`pedido_id` nulo, `teste = true`). O status dele é o
 * próprio `status_externo` (não há pedido de onde calcular) e os itens
 * traduzidos ficam em `itens_resumo` para a tela. O `teste` é do pedido,
 * gravado na criação (D49): mudar o modo teste do canal não o altera.
 *
 * @phpstan-type LinhaResumo array{produto: string, sabores: list<string>, opcoes: list<string>, quantidade: float, valor: float, observacao: ?string}
 */
class PedidoExterno extends Model
{
    /** @use HasFactory<PedidoExternoFactory> */
    use HasFactory;

    protected $table = 'pedidos_externos';

    protected $fillable = [
        'pedido_id',
        'canal_id',
        'repasse_id',
        'teste',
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
        'itens_resumo',
        'payload_original',
        'criado_no_app_em',
    ];

    protected function casts(): array
    {
        return [
            'teste' => 'boolean',
            'status_atualizado_em' => 'datetime',
            'valor_subtotal' => 'decimal:2',
            'valor_desconto' => 'decimal:2',
            'taxa_entrega_app' => 'decimal:2',
            'valor_pago_online' => 'decimal:2',
            'tempo_estimado_minutos' => 'integer',
            'cancelamento_solicitado_em' => 'datetime',
            'alertas' => 'array',
            'itens_resumo' => 'array',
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
     * Repasse do app em que o pedido entrou (Fase 5A); nulo = ainda não repassado.
     *
     * @return BelongsTo<IntegracaoRepasse, $this>
     */
    public function repasse(): BelongsTo
    {
        return $this->belongsTo(IntegracaoRepasse::class, 'repasse_id');
    }

    /**
     * Pedidos ainda não repassados: o `repasse_id` é gravado na confirmação
     * do repasse e solto no estorno (D60).
     *
     * @param  Builder<PedidoExterno>  $query
     * @return Builder<PedidoExterno>
     */
    public function scopeSemRepasse(Builder $query): Builder
    {
        return $query->whereNull($query->qualifyColumn('repasse_id'));
    }

    /**
     * @param  Builder<PedidoExterno>  $query
     * @return Builder<PedidoExterno>
     */
    public function scopeTeste(Builder $query): Builder
    {
        return $query->where('teste', true);
    }

    /**
     * @param  Builder<PedidoExterno>  $query
     * @return Builder<PedidoExterno>
     */
    public function scopeReais(Builder $query): Builder
    {
        return $query->where('teste', false);
    }

    /** Pedido de canal em modo teste, sem pedido no ERP (D45). */
    public function ehTeste(): bool
    {
        return (bool) $this->teste;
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
     * Pedido de teste não tem pedido de onde calcular: o status_externo é a
     * própria fonte (D45) e nada muda aqui.
     *
     * @return bool se o status mudou
     */
    public function sincronizarStatus(?Pedido $pedido = null): bool
    {
        if ($this->ehTeste()) {
            return false;
        }

        $status = StatusExternoPedido::de($pedido ?? $this->pedido, $this);

        if ($status === $this->status_externo) {
            return false;
        }

        $this->forceFill(['status_externo' => $status, 'status_atualizado_em' => now()])->save();

        return true;
    }
}

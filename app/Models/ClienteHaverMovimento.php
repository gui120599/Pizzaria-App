<?php

namespace App\Models;

use App\Enums\TipoMovimentoHaverEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * Linha do extrato EM HAVER do cliente (crédito pré-pago). Append-only: nunca
 * é editada nem apagada; correção é sempre um movimento inverso. Valor com
 * sinal (crédito positivo, débito negativo) e saldo = soma dos movimentos —
 * ver App\Services\HaverClienteService.
 */
class ClienteHaverMovimento extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'cliente_haver_movimentos';

    protected $fillable = [
        'chm_cliente_id',
        'chm_tipo',
        'chm_valor',
        'chm_venda_id',
        'chm_pagamento_venda_id',
        'chm_sessao_caixa_id',
        'chm_opcaopagamento_id',
        'chm_lancamento_id',
        'chm_estorno_de_id',
        'chm_chave_idempotencia',
        'chm_user_id',
        'chm_observacao',
    ];

    protected function casts(): array
    {
        return [
            'chm_tipo' => TipoMovimentoHaverEnum::class,
            'chm_valor' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('O extrato do haver não pode ser editado: faça um movimento inverso.'));
        static::deleting(fn () => throw new LogicException('O extrato do haver não pode ser apagado: faça um movimento inverso.'));
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class, 'chm_cliente_id')->withTrashed();
    }

    public function venda(): BelongsTo
    {
        return $this->belongsTo(Venda::class, 'chm_venda_id');
    }

    public function pagamentoVenda(): BelongsTo
    {
        return $this->belongsTo(PagamentosVenda::class, 'chm_pagamento_venda_id');
    }

    public function sessaoCaixa(): BelongsTo
    {
        return $this->belongsTo(SessaoCaixa::class, 'chm_sessao_caixa_id');
    }

    public function opcaoPagamento(): BelongsTo
    {
        return $this->belongsTo(OpcoesPagamento::class, 'chm_opcaopagamento_id')->withTrashed();
    }

    public function lancamento(): BelongsTo
    {
        return $this->belongsTo(Lancamento::class, 'chm_lancamento_id');
    }

    public function estornoDe(): BelongsTo
    {
        return $this->belongsTo(self::class, 'chm_estorno_de_id');
    }

    /** Movimento que estornou este (se houver). */
    public function estornadoPor(): HasOne
    {
        return $this->hasOne(self::class, 'chm_estorno_de_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'chm_user_id');
    }
}

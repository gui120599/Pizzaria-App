<?php

namespace App\Models;

use App\Enums\ConectorCanalEnum;
use Database\Factories\CanalIntegracaoFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * App de delivery parceiro que consome a API /api/parceiros/v1. O token fica
 * só como hash (`token_hash`, gravado pelo TokenCanalService, fora do
 * $fillable); o segredo do webhook é criptografado pelo cast. Colunas que só
 * o sistema grava (token, último acesso, o último estado avisado ao app em
 * `catalogo_versao_avisada`/`loja_aberta_avisada`) ficam fora do $fillable.
 */
class CanalIntegracao extends Model
{
    /** @use HasFactory<CanalIntegracaoFactory> */
    use HasFactory, SoftDeletes;

    protected $table = 'canais_integracao';

    protected $fillable = [
        'nome',
        'slug',
        'conector',
        'ativo',
        'modo_teste',
        'webhook_url',
        'webhook_segredo',
        'forma_pagamento_id',
        'tempo_preparo_minutos',
        'minutos_alerta_aceite',
        'percentual_acrescimo_opcoes',
        'configuracoes',
        'fechado_ate',
    ];

    protected $hidden = ['token_hash', 'webhook_segredo'];

    /** Chave em `configuracoes` do avanço automático dos pedidos de teste (D47). */
    public const CONFIG_SIMULACAO_AUTOMATICA = 'simulacao_automatica';

    protected function casts(): array
    {
        return [
            'conector' => ConectorCanalEnum::class,
            'ativo' => 'boolean',
            'modo_teste' => 'boolean',
            'token_gerado_em' => 'datetime',
            'ultimo_acesso_em' => 'datetime',
            'webhook_segredo' => 'encrypted',
            'tempo_preparo_minutos' => 'integer',
            'minutos_alerta_aceite' => 'integer',
            'percentual_acrescimo_opcoes' => 'decimal:2',
            'configuracoes' => 'array',
            'loja_aberta_avisada' => 'boolean',
            'fechado_ate' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $canal): void {
            if (blank($canal->slug)) {
                $canal->slug = self::slugDisponivel((string) $canal->nome);
            }
        });
    }

    /**
     * Slug a partir do nome, com sufixo numérico se já existir (inclusive em
     * canal excluído, porque a coluna é unique).
     */
    public static function slugDisponivel(string $nome): string
    {
        $base = Str::limit(Str::slug($nome), 55, '') ?: 'canal';
        $slug = $base;
        $sufixo = 2;

        while (self::withTrashed()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$sufixo++;
        }

        return $slug;
    }

    /** @return HasMany<CanalProduto, $this> */
    public function produtos(): HasMany
    {
        return $this->hasMany(CanalProduto::class, 'canal_id');
    }

    /** @return HasMany<IntegracaoMensagem, $this> */
    public function mensagens(): HasMany
    {
        return $this->hasMany(IntegracaoMensagem::class, 'canal_id');
    }

    /**
     * Registros dos pedidos recebidos pelo canal (reais e de teste).
     *
     * @return HasMany<PedidoExterno, $this>
     */
    public function pedidosExternos(): HasMany
    {
        return $this->hasMany(PedidoExterno::class, 'canal_id');
    }

    /**
     * Se o avanço automático dos pedidos de teste está ligado (D47). Ligado
     * quando a chave não existe em `configuracoes`: canal de teste já nasce
     * com a simulação, e o parceiro homologa o ciclo sem alguém clicar.
     */
    public function simulacaoAutomaticaLigada(): bool
    {
        return (bool) ($this->configuracoes[self::CONFIG_SIMULACAO_AUTOMATICA] ?? true);
    }

    /** @return BelongsTo<OpcoesPagamento, $this> */
    public function formaPagamento(): BelongsTo
    {
        return $this->belongsTo(OpcoesPagamento::class, 'forma_pagamento_id');
    }

    /** Se a loja está pausada à mão nos apps (D39): `fechado_ate` ainda no futuro. */
    public function estaPausado(): bool
    {
        return $this->fechado_ate !== null && $this->fechado_ate->isFuture();
    }

    public function scopeAtivos(Builder $query): Builder
    {
        return $query->where('ativo', true);
    }

    /**
     * Canais fora do modo teste: os da operação. O "Pausar apps" e o
     * "Retomar apps" do Painel de Pedidos e o aviso de pausa só olham estes
     * (D48), para a operação não mexer sem querer num canal de homologação.
     */
    public function scopeDeProducao(Builder $query): Builder
    {
        return $query->where('modo_teste', false);
    }
}

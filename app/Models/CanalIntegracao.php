<?php

namespace App\Models;

use App\Enums\ConectorCanalEnum;
use App\Enums\DirecaoMensagemEnum;
use App\Enums\StatusMensagemEnum;
use App\Exceptions\CanalComPedidosReaisException;
use Database\Factories\CanalIntegracaoFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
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
        'comissao_percentual',
        'taxa_fixa_pedido',
        'repasse_prazo_dias',
        'repasse_dia_semana',
        'plano_despesa_comissao_id',
        'conta_destino_repasse_id',
    ];

    protected $hidden = ['token_hash', 'webhook_segredo'];

    /** Chave em `configuracoes` do avanço automático dos pedidos de teste (D47). */
    public const CONFIG_SIMULACAO_AUTOMATICA = 'simulacao_automatica';

    /**
     * Chave em `configuracoes` do mapeamento das colunas da planilha de
     * repasse do app (D58): campo => nome do cabeçalho. Ver repasseColunas().
     */
    public const CONFIG_REPASSE_COLUNAS = 'repasse_colunas';

    /**
     * Chaves em `configuracoes` dos planos dos ajustes de repasse (D59),
     * opcionais: sem elas, o ajuste a favor usa o plano de receita da forma do
     * canal e o ajuste contra usa o plano de despesa da comissão.
     */
    public const CONFIG_PLANO_RECEITA_AJUSTE = 'repasse_plano_receita_ajuste_id';

    public const CONFIG_PLANO_DESPESA_AJUSTE = 'repasse_plano_despesa_ajuste_id';

    /**
     * Cabeçalhos padrão da planilha de repasse. A comparação ignora
     * maiúsculas, acentos, espaços e pontuação: "Comissão (R$)" casa com
     * "comissao". O canal sobrescreve só as chaves que quiser.
     */
    public const REPASSE_COLUNAS_PADRAO = [
        'id_externo' => 'pedido',
        'bruto' => 'bruto',
        'comissao' => 'comissao',
        'liquido' => 'liquido',
    ];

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
            'comissao_percentual' => 'decimal:2',
            'taxa_fixa_pedido' => 'decimal:2',
            'repasse_prazo_dias' => 'integer',
            'repasse_dia_semana' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $canal): void {
            if (blank($canal->slug)) {
                $canal->slug = self::slugDisponivel((string) $canal->nome);
            }
        });

        static::forceDeleting(function (self $canal): void {
            if ($canal->temPedidosReais()) {
                throw CanalComPedidosReaisException::make();
            }

            $canal->apagarPedidosTeste();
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
     * Se o canal recebeu algum pedido real (fora do modo teste). Canal assim
     * não pode ser apagado definitivamente (`pedidos_externos.canal_id` não
     * tem cascade, e o pedido do app é histórico da operação).
     */
    public function temPedidosReais(): bool
    {
        return $this->pedidosExternos()->reais()->exists();
    }

    /**
     * Apaga os pedidos de teste do canal (D46, "Apagar pedidos de teste") e os
     * avisos `pedido.*` deles ainda pendentes no outbox, que senão sairiam
     * depois, falando de um pedido que o GET já responde 404. Os avisos já
     * enviados ou que falharam ficam, para o checklist e a depuração.
     *
     * @return int quantos pedidos de teste foram apagados
     */
    public function apagarPedidosTeste(): int
    {
        return DB::transaction(function (): int {
            $idsExternos = $this->pedidosExternos()->teste()->pluck('id_externo')->map(fn (mixed $id): string => (string) $id)->all();

            foreach (array_chunk($idsExternos, 500) as $lote) {
                IntegracaoMensagem::query()
                    ->where('direcao', DirecaoMensagemEnum::SAIDA->value)
                    ->where('status', StatusMensagemEnum::PENDENTE->value)
                    ->doMesmoPedidoDeTeste($this->id, $lote)
                    ->delete();
            }

            return $this->pedidosExternos()->teste()->delete();
        });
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

    /**
     * Mapeamento das colunas da planilha de repasse: o padrão com o que o
     * canal configurou por cima (valores vazios ficam no padrão).
     *
     * @return array{id_externo: string, bruto: string, comissao: string, liquido: string}
     */
    public function repasseColunas(): array
    {
        $configurado = array_filter(
            (array) ($this->configuracoes[self::CONFIG_REPASSE_COLUNAS] ?? []),
            static fn (mixed $cabecalho): bool => is_string($cabecalho) && trim($cabecalho) !== '',
        );

        return array_merge(self::REPASSE_COLUNAS_PADRAO, array_intersect_key($configurado, self::REPASSE_COLUNAS_PADRAO));
    }

    /** Plano de receita do ajuste a favor (D59): o configurado ou o da forma do canal. */
    public function planoReceitaAjusteRepasseId(): ?int
    {
        $configurado = $this->configuracoes[self::CONFIG_PLANO_RECEITA_AJUSTE] ?? null;

        return filled($configurado) ? (int) $configurado : $this->formaPagamento?->plano_receita_id;
    }

    /** Plano de despesa do ajuste contra (D59): o configurado ou o da comissão. */
    public function planoDespesaAjusteRepasseId(): ?int
    {
        $configurado = $this->configuracoes[self::CONFIG_PLANO_DESPESA_AJUSTE] ?? null;

        return filled($configurado) ? (int) $configurado : $this->plano_despesa_comissao_id;
    }

    /** @return BelongsTo<OpcoesPagamento, $this> */
    public function formaPagamento(): BelongsTo
    {
        return $this->belongsTo(OpcoesPagamento::class, 'forma_pagamento_id');
    }

    /**
     * Plano de despesa da comissão e das taxas do app (D56).
     *
     * @return BelongsTo<PlanoDespesa, $this>
     */
    public function planoDespesaComissao(): BelongsTo
    {
        return $this->belongsTo(PlanoDespesa::class, 'plano_despesa_comissao_id');
    }

    /**
     * Conta onde o repasse do app costuma cair (D56): sugestão de conta de
     * destino do repasse novo.
     *
     * @return BelongsTo<ContaFinanceira, $this>
     */
    public function contaDestinoRepasse(): BelongsTo
    {
        return $this->belongsTo(ContaFinanceira::class, 'conta_destino_repasse_id');
    }

    /** @return HasMany<IntegracaoRepasse, $this> */
    public function repasses(): HasMany
    {
        return $this->hasMany(IntegracaoRepasse::class, 'canal_id');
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

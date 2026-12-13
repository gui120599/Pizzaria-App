<?php

namespace App\Models;

use App\Enums\ModoRepasseApp;
use App\Enums\StatusRepasseApp;
use App\Exceptions\RepasseAppException;
use Database\Factories\IntegracaoRepasseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Repasse de um app de delivery (Fase 5A, D57): o lote do extrato do app
 * conferido contra os pedidos do ERP. Os valores são os informados conforme o
 * extrato; os pedidos incluídos ficam em `pedidos_externos.repasse_id` e cada
 * linha conferida em `integracao_repasse_itens`.
 *
 * Quem confirma e estorna (e quando) e a transferência do líquido são
 * gravados pelo serviço da confirmação, e por isso ficam fora do $fillable.
 *
 * **Valores (Tarefa 2):** `valor_bruto_informado` é o bruto como o app
 * informou; `valor_bruto` é o bruto conferido = informado − `valor_ajustes`
 * (a parte que bate com as vendas do ERP). A soma da D60 fecha com ele:
 * `valor_bruto − valor_comissao − valor_taxas + valor_ajustes = valor_liquido`.
 */
class IntegracaoRepasse extends Model
{
    /** @use HasFactory<IntegracaoRepasseFactory> */
    use HasFactory;

    protected $table = 'integracao_repasses';

    protected $fillable = [
        'canal_id',
        'periodo_inicio',
        'periodo_fim',
        'data_credito',
        'conta_destino_id',
        'valor_bruto',
        'valor_bruto_informado',
        'valor_comissao',
        'valor_taxas',
        'valor_ajustes',
        'valor_liquido',
        'modo',
        'arquivo',
        'observacoes',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => 'rascunho',
        'modo' => 'totais',
    ];

    /**
     * Só rascunho se exclui: o confirmado e o estornado são o registro do
     * que foi lançado (o Admin passa por cima da policy, por isso a guarda
     * fica no model).
     */
    protected static function booted(): void
    {
        static::deleting(function (IntegracaoRepasse $repasse): void {
            $status = StatusRepasseApp::tryFrom((string) $repasse->getRawOriginal('status')) ?? $repasse->status;

            if ($status !== StatusRepasseApp::RASCUNHO) {
                throw new RepasseAppException("O repasse #{$repasse->id} está ".mb_strtolower($status->label()).' e não pode ser excluído: só o rascunho se exclui. Para desfazer um repasse confirmado, estorne.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'periodo_inicio' => 'date',
            'periodo_fim' => 'date',
            'data_credito' => 'date',
            'valor_bruto' => 'decimal:2',
            'valor_bruto_informado' => 'decimal:2',
            'valor_comissao' => 'decimal:2',
            'valor_taxas' => 'decimal:2',
            'valor_ajustes' => 'decimal:2',
            'valor_liquido' => 'decimal:2',
            'modo' => ModoRepasseApp::class,
            'status' => StatusRepasseApp::class,
            'confirmado_em' => 'datetime',
            'estornado_em' => 'datetime',
        ];
    }

    /** @return BelongsTo<CanalIntegracao, $this> */
    public function canal(): BelongsTo
    {
        return $this->belongsTo(CanalIntegracao::class, 'canal_id')->withTrashed();
    }

    /** @return BelongsTo<ContaFinanceira, $this> */
    public function contaDestino(): BelongsTo
    {
        return $this->belongsTo(ContaFinanceira::class, 'conta_destino_id')->withTrashed();
    }

    /** @return HasMany<IntegracaoRepasseItem, $this> */
    public function itens(): HasMany
    {
        return $this->hasMany(IntegracaoRepasseItem::class, 'repasse_id');
    }

    /**
     * Pedidos do app incluídos no repasse (marcados na confirmação).
     *
     * @return HasMany<PedidoExterno, $this>
     */
    public function pedidosExternos(): HasMany
    {
        return $this->hasMany(PedidoExterno::class, 'repasse_id');
    }

    /**
     * Títulos gerados na confirmação (comissão e taxas, ajustes), D60.
     *
     * @return HasMany<Lancamento, $this>
     */
    public function lancamentos(): HasMany
    {
        return $this->hasMany(Lancamento::class, 'integracao_repasse_id');
    }

    public function ehRascunho(): bool
    {
        return $this->status === StatusRepasseApp::RASCUNHO;
    }

    /** @return BelongsTo<User, $this> */
    public function confirmadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmado_por');
    }

    /** @return BelongsTo<User, $this> */
    public function estornadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'estornado_por');
    }
}

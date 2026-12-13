<?php

namespace App\Models;

use App\Enums\SituacaoItemRepasse;
use Database\Factories\IntegracaoRepasseItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Linha conferida de um repasse de app (Fase 5A, D57): o pedido como o app
 * informou (`id_externo` e valores) ao lado do valor de venda no ERP
 * (`valor_venda`, retrato da conferência). `pedido_externo_id` é nulo quando o
 * pedido do extrato não existe no ERP.
 */
class IntegracaoRepasseItem extends Model
{
    /** @use HasFactory<IntegracaoRepasseItemFactory> */
    use HasFactory;

    protected $table = 'integracao_repasse_itens';

    protected $fillable = [
        'repasse_id',
        'pedido_externo_id',
        'id_externo',
        'valor_bruto',
        'valor_comissao',
        'valor_liquido',
        'valor_venda',
        'situacao',
        'tratamento',
    ];

    protected function casts(): array
    {
        return [
            'valor_bruto' => 'decimal:2',
            'valor_comissao' => 'decimal:2',
            'valor_liquido' => 'decimal:2',
            'valor_venda' => 'decimal:2',
            'situacao' => SituacaoItemRepasse::class,
        ];
    }

    /** @return BelongsTo<IntegracaoRepasse, $this> */
    public function repasse(): BelongsTo
    {
        return $this->belongsTo(IntegracaoRepasse::class, 'repasse_id');
    }

    /** @return BelongsTo<PedidoExterno, $this> */
    public function pedidoExterno(): BelongsTo
    {
        return $this->belongsTo(PedidoExterno::class, 'pedido_externo_id');
    }
}

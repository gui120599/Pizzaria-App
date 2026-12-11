<?php

namespace App\Models;

use Database\Factories\CanalProdutoFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Produto habilitado num canal de integração, com o preço daquele canal.
 * Um vínculo por canal e produto (unique canal_produtos_canal_produto_unique).
 */
class CanalProduto extends Model
{
    /** @use HasFactory<CanalProdutoFactory> */
    use HasFactory;

    protected $table = 'canal_produtos';

    protected $fillable = [
        'canal_id',
        'produto_id',
        'preco',
        'ativo',
        'codigo_externo',
    ];

    protected function casts(): array
    {
        return [
            'preco' => 'decimal:2',
            'ativo' => 'boolean',
        ];
    }

    /** @return BelongsTo<CanalIntegracao, $this> */
    public function canal(): BelongsTo
    {
        return $this->belongsTo(CanalIntegracao::class, 'canal_id');
    }

    /** @return BelongsTo<Produto, $this> */
    public function produto(): BelongsTo
    {
        return $this->belongsTo(Produto::class, 'produto_id');
    }
}

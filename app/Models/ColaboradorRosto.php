<?php

namespace App\Models;

use Database\Factories\ColaboradorRostoFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Uma amostra da assinatura facial do colaborador (vetor de 128 números
 * calculado no navegador). Fica criptografada; foto nenhuma é guardada.
 *
 * @property list<float> $descritor
 */
class ColaboradorRosto extends Model
{
    /** @use HasFactory<ColaboradorRostoFactory> */
    use HasFactory;

    protected $table = 'colaborador_rostos';

    protected $fillable = [
        'colaborador_id',
        'descritor',
        'consentimento_em',
        'cadastrado_por',
    ];

    protected $hidden = [
        'descritor',
    ];

    protected function casts(): array
    {
        return [
            'descritor' => 'encrypted:array',
            'consentimento_em' => 'datetime',
        ];
    }

    public function colaborador(): BelongsTo
    {
        return $this->belongsTo(Colaborador::class);
    }

    public function cadastradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cadastrado_por');
    }
}

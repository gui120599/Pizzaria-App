<?php

namespace App\Models;

use App\Support\Telefone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Cliente extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'clientes';

    protected $fillable = [
        'cliente_nome',
        'cliente_data_nascimento',
        'cliente_tipo',
        'cliente_cpf',
        'cliente_rg',
        'cliente_cnpj',
        'cliente_celular',
        'cliente_email',
        'cliente_endereco',
        'cliente_bairro',
        'cliente_cidade',
        'cliente_estado',
        'cliente_uf_estado',
        'cliente_numero_endereco',
        'cliente_cep',
        'cliente_foto', // Novo campo adicionado
        'cliente_limite_credito',
        'cliente_avulso',
    ];

    protected $casts = [
        'cliente_data_nascimento' => 'date',
        'cliente_limite_credito' => 'decimal:2',
        'cliente_avulso' => 'boolean',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    public function saveFoto($foto)
    {
        $nomeArquivo = time().'.'.$foto->getClientOriginalExtension();
        $caminho = public_path('/img/fotos_clientes');
        $foto->move($caminho, $nomeArquivo);
        $this->cliente_foto = $nomeArquivo;
        $this->save();
    }

    /** Exclui o "nome livre" de mesa (cliente_avulso) — buscas e listagens de clientes. */
    public function scopeNaoAvulsos(Builder $query): Builder
    {
        return $query->where('cliente_avulso', false);
    }

    /**
     * Busca pelo celular comparando a chave normalizada (App\Support\Telefone):
     * número completo bate com qualquer formato equivalente já gravado;
     * pedaço de número (busca enquanto digita) bate por trecho.
     */
    public function scopeBuscarPorTelefone(Builder $query, string $termo): Builder
    {
        if ($canonico = Telefone::canonico($termo)) {
            return $query->where('cliente_celular_normalizado', $canonico);
        }

        $digitos = Telefone::digitos($termo);

        if ($digitos === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(fn (Builder $q) => $q
            ->where('cliente_celular_normalizado', 'like', "%{$digitos}%")
            ->orWhere('cliente_celular', 'like', "%{$digitos}%"));
    }

    public function pedidos()
    {
        return $this->hasMany(Pedido::class, 'pedido_cliente_id');
    }

    public function vendas()
    {
        return $this->hasMany(Venda::class, 'venda_cliente_id');
    }

    public function lancamentosReceber()
    {
        return $this->hasMany(Lancamento::class, 'cliente_id');
    }

    /** Extrato do crédito EM HAVER (pré-pago) — não confundir com o fiado (lancamentosReceber). */
    public function haverMovimentos()
    {
        return $this->hasMany(ClienteHaverMovimento::class, 'chm_cliente_id');
    }

    /** Soma do saldo em aberto (Pendente/Parcial) dos títulos a receber deste cliente. */
    public function saldoDevedor(): float
    {
        return (float) $this->lancamentosReceber()
            ->receber()
            ->pendentes()
            ->withSum('pagamentos', 'valor')
            ->get()
            ->sum(fn (Lancamento $lancamento) => $lancamento->valor_restante);
    }

    /** Quanto ainda cabe em fiado dado o limite cadastrado. Null = sem crédito liberado (nenhum limite configurado). */
    public function limiteCreditoDisponivel(): ?float
    {
        if ($this->cliente_limite_credito === null) {
            return null;
        }

        return max(0.0, (float) $this->cliente_limite_credito - $this->saldoDevedor());
    }
}

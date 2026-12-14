<?php

namespace App\Models;

use App\Concerns\TemVigenciaRecorrente;
use App\Enums\CanalPromocaoDescontoEnum;
use App\Enums\ModoCupomEnum;
use App\Enums\ModoOutrasPromocoesEnum;
use App\Enums\TipoDescontoEnum;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Promoção "Desconto no Pedido" (ex.: 5% em qualquer pedido): desconto
 * automático, sem código, rateado nas linhas do pedido pelo
 * PromocaoDescontoPedidoService. Onde vale (canais), em quais produtos, como
 * convive com outras promoções e com cupom são escolhas do cadastro.
 */
class PromocaoDescontoPedido extends Model
{
    use HasFactory;
    use SoftDeletes;
    use TemVigenciaRecorrente;

    protected $table = 'promocoes_desconto_pedido';

    protected $fillable = [
        'pdp_nome',
        'pdp_descricao',
        'pdp_imagem',
        'pdp_imagem_mobile',
        'pdp_ativa',
        'pdp_ordem',
        'pdp_recorrente',
        'pdp_inicio',
        'pdp_fim',
        'pdp_dias_semana',
        'pdp_hora_inicio',
        'pdp_hora_fim',
        'pdp_data_final_recorrencia',
        'pdp_tipo_desconto',
        'pdp_valor_desconto',
        'pdp_teto_desconto',
        'pdp_valor_minimo_pedido',
        'pdp_canais',
        'pdp_opcoes_entrega',
        'pdp_modo_outras_promocoes',
        'pdp_modo_cupom',
        'pdp_anunciar_cardapio',
    ];

    /** Cache por instância das categorias do escopo já com as subcategorias. */
    private ?array $categoriasDoEscopo = null;

    protected function casts(): array
    {
        return [
            'pdp_ativa' => 'boolean',
            'pdp_recorrente' => 'boolean',
            'pdp_anunciar_cardapio' => 'boolean',
            'pdp_inicio' => 'datetime',
            'pdp_fim' => 'datetime',
            'pdp_dias_semana' => 'array',
            'pdp_hora_inicio' => 'datetime:H:i:s',
            'pdp_hora_fim' => 'datetime:H:i:s',
            'pdp_data_final_recorrencia' => 'date',
            'pdp_tipo_desconto' => TipoDescontoEnum::class,
            'pdp_valor_desconto' => 'decimal:2',
            'pdp_teto_desconto' => 'decimal:2',
            'pdp_valor_minimo_pedido' => 'decimal:2',
            'pdp_canais' => 'array',
            'pdp_opcoes_entrega' => 'array',
            'pdp_modo_outras_promocoes' => ModoOutrasPromocoesEnum::class,
            'pdp_modo_cupom' => ModoCupomEnum::class,
            'pdp_ordem' => 'integer',
        ];
    }

    public function pedidos(): HasMany
    {
        return $this->hasMany(Pedido::class, 'pedido_promocao_desconto_id');
    }

    /** Formas de pagamento aceitas; vazio = todas. */
    public function opcoesPagamento(): BelongsToMany
    {
        return $this->belongsToMany(OpcoesPagamento::class, 'promocao_desconto_pedido_opcoes_pagamento', 'pdp_id', 'opcaopag_id');
    }

    /** Produtos do escopo; com categorias também vazias = todos os produtos. */
    public function produtos(): BelongsToMany
    {
        return $this->belongsToMany(Produto::class, 'promocao_desconto_pedido_produtos', 'pdp_id', 'produto_id');
    }

    /** Categorias do escopo (valem também as subcategorias). */
    public function categorias(): BelongsToMany
    {
        return $this->belongsToMany(Categoria::class, 'promocao_desconto_pedido_categorias', 'pdp_id', 'categoria_id');
    }

    /**
     * Ativas e dentro da janela de vigência. Como na relâmpago, o banco filtra
     * grosso (`pdp_ativa`) e a recorrência é conferida em PHP.
     */
    public function scopeVigente(Builder $query, ?CarbonInterface $momento = null): Builder
    {
        $momento ??= now();

        $ids = (clone $query)->where('pdp_ativa', true)
            ->get()
            ->filter(fn (self $promocao): bool => $promocao->vigente($momento))
            ->pluck('id');

        return $query->whereIn('promocoes_desconto_pedido.id', $ids);
    }

    public function valeNoCanal(?CanalPromocaoDescontoEnum $canal): bool
    {
        return $canal !== null && in_array($canal->value, (array) $this->pdp_canais, true);
    }

    public function restringeEntrega(): bool
    {
        return array_filter((array) $this->pdp_opcoes_entrega) !== [];
    }

    /**
     * Sem restrição tudo vale. Pedido sem opção de entrega (mesa, PDV, ou
     * opção ainda não escolhida) também passa: ali quem decide é o canal.
     */
    public function valeNaEntrega(?int $opcaoEntregaId): bool
    {
        if (! $this->restringeEntrega() || $opcaoEntregaId === null) {
            return true;
        }

        return in_array($opcaoEntregaId, array_map('intval', (array) $this->pdp_opcoes_entrega), true);
    }

    public function restringePagamento(): bool
    {
        return $this->opcoesPagamento->isNotEmpty();
    }

    /**
     * Sem restrição todas as formas valem. Com restrição:
     * - null = forma ainda não escolhida (prévia da sacola/balcão): passa, e
     *   o envio confere com a forma escolhida;
     * - [] = pedido sem forma definida ("paga no caixa", mesa) ou fiado: não vale;
     * - com formas: todas precisam estar na lista.
     *
     * @param  list<int>|null  $opcoesPagamentoIds
     */
    public function pagamentoAceito(?array $opcoesPagamentoIds): bool
    {
        if (! $this->restringePagamento() || $opcoesPagamentoIds === null) {
            return true;
        }

        $ids = array_values(array_filter(array_map('intval', $opcoesPagamentoIds)));

        if ($ids === []) {
            return false;
        }

        $aceitas = $this->opcoesPagamento->pluck('id')->map(fn ($id): int => (int) $id)->all();

        return array_diff($ids, $aceitas) === [];
    }

    /** "Pix ou Dinheiro" (vazio quando aceita todas as formas). */
    public function textoPagamentos(): string
    {
        $nomes = $this->opcoesPagamento->pluck('opcaopag_nome')->filter()->values();

        return $nomes->count() <= 1
            ? (string) $nomes->first()
            : $nomes->slice(0, -1)->implode(', ').' ou '.$nomes->last();
    }

    public function restringeProdutos(): bool
    {
        return $this->produtos->isNotEmpty() || $this->categorias->isNotEmpty();
    }

    /**
     * O produto está no escopo? Escopo vazio = todos. A categoria vale também
     * para as subcategorias (calculadas agora: produto ou subcategoria
     * cadastrados depois entram sozinhos).
     */
    public function valeParaProduto(int $produtoId, ?int $categoriaId): bool
    {
        if (! $this->restringeProdutos()) {
            return true;
        }

        if ($this->produtos->contains('id', $produtoId)) {
            return true;
        }

        return $categoriaId !== null && in_array($categoriaId, $this->idsCategoriasDoEscopo(), true);
    }

    /** @return list<int> */
    public function idsCategoriasDoEscopo(): array
    {
        if ($this->categoriasDoEscopo !== null) {
            return $this->categoriasDoEscopo;
        }

        $ids = [];

        foreach ($this->categorias as $categoria) {
            $ids = [...$ids, (int) $categoria->id, ...array_map('intval', $categoria->idsDescendentes())];
        }

        return $this->categoriasDoEscopo = array_values(array_unique($ids));
    }

    public function ehPercentual(): bool
    {
        return $this->pdp_tipo_desconto !== TipoDescontoEnum::VALOR_FIXO;
    }

    /** "5% OFF" ou "R$ 10,00 OFF". */
    public function textoDesconto(): string
    {
        $valor = (float) $this->pdp_valor_desconto;

        if ($this->ehPercentual()) {
            $numero = fmod($valor, 1.0) === 0.0 ? number_format($valor, 0, ',', '.') : number_format($valor, 2, ',', '.');

            return $numero.'% OFF';
        }

        return 'R$ '.number_format($valor, 2, ',', '.').' OFF';
    }

    /**
     * Regras em texto curto para cards e avisos: "a partir de R$ 50,00",
     * "até R$ 15,00 de desconto", "Pix ou Dinheiro".
     *
     * @return list<string>
     */
    public function restricoesEmTexto(): array
    {
        $restricoes = [];

        if ((float) $this->pdp_valor_minimo_pedido > 0) {
            $restricoes[] = 'Pedidos a partir de R$ '.number_format((float) $this->pdp_valor_minimo_pedido, 2, ',', '.');
        }

        if ($this->ehPercentual() && (float) $this->pdp_teto_desconto > 0) {
            $restricoes[] = 'Desconto de até R$ '.number_format((float) $this->pdp_teto_desconto, 2, ',', '.');
        }

        if ($this->restringePagamento()) {
            $restricoes[] = 'Pagamento: '.$this->textoPagamentos();
        }

        if ($this->restringeProdutos()) {
            $nomes = $this->categorias->pluck('categoria_nome')
                ->merge($this->produtos->pluck('produto_descricao'))
                ->filter()
                ->values();

            $restricoes[] = 'Vale para: '.$nomes->take(4)->implode(', ').($nomes->count() > 4 ? '…' : '');
        }

        return $restricoes;
    }

    public function urlImagem(): ?string
    {
        return filled($this->pdp_imagem) ? asset('storage/'.$this->pdp_imagem) : null;
    }

    public function urlImagemMobile(): ?string
    {
        return filled($this->pdp_imagem_mobile) ? asset('storage/'.$this->pdp_imagem_mobile) : null;
    }

    // ── Implementação dos acessores de TemVigenciaRecorrente ────────────────

    protected function vigAtiva(): bool
    {
        return (bool) $this->pdp_ativa;
    }

    protected function vigRecorrente(): bool
    {
        return (bool) $this->pdp_recorrente;
    }

    protected function vigInicio(): ?CarbonInterface
    {
        return $this->pdp_inicio;
    }

    protected function vigFim(): ?CarbonInterface
    {
        return $this->pdp_fim;
    }

    protected function vigDiasSemana(): array
    {
        return $this->pdp_dias_semana ?? [];
    }

    protected function vigHoraInicio(): ?CarbonInterface
    {
        return $this->pdp_hora_inicio;
    }

    protected function vigHoraFim(): ?CarbonInterface
    {
        return $this->pdp_hora_fim;
    }

    protected function vigDataFinalRecorrencia(): ?CarbonInterface
    {
        return $this->pdp_data_final_recorrencia;
    }

    /** Sem saldo: nada a resetar. */
    protected function vigUltimoResetEm(): ?CarbonInterface
    {
        return null;
    }

    /** Sem saldo: nunca esgota. */
    protected function vigEsgotada(): bool
    {
        return false;
    }
}

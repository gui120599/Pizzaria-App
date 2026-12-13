<?php

namespace App\Models;

use App\Enums\SituacaoItemRepasse;
use App\Enums\TratamentoItemRepasse;
use Database\Factories\IntegracaoRepasseItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Linha conferida de um repasse de app (Fase 5A, D57): o pedido como o app
 * informou (`id_externo` e valores) ao lado do valor de venda no ERP
 * (`valor_venda`, retrato da conferência). `pedido_externo_id` é nulo quando o
 * pedido do extrato não existe no ERP.
 *
 * **Regras da conferência (Tarefa 2, MontadorRepasse):**
 * - `valor_venda` nulo = o ERP não tem a receber por essa linha (pedido não
 *   encontrado, cancelado ou recusado, ainda em andamento ou já repassado em
 *   outro repasse confirmado). Só linha com `valor_venda` marca o pedido na
 *   confirmação;
 * - a linha `id_externo` = ID_DIFERENCA_TOTAL (sem pedido) é a divergência
 *   de total do modo por totais: `valor_bruto` é o bruto digitado e
 *   `valor_venda` a soma das vendas dos pedidos;
 * - `comissao_prevista`, `taxa_prevista` e `liquido_previsto` são a previsão
 *   do pedido (PrevisaoRepasse), base do aviso de comissão diferente;
 * - `repasse_anterior_id` é o repasse confirmado que já levou o pedido da
 *   linha (situação `ja_repassado`, RepassesAnteriores) e `justificativa` o
 *   motivo digitado ao aceitar essa linha como ajuste.
 */
class IntegracaoRepasseItem extends Model
{
    /** @use HasFactory<IntegracaoRepasseItemFactory> */
    use HasFactory;

    /** `id_externo` da linha que representa a divergência de total (modo por totais). */
    public const ID_DIFERENCA_TOTAL = '(diferença de total)';

    /**
     * Diferença entre o bruto do app e a venda do ERP que vira ajuste de
     * arredondamento automático, sem pedir tratamento (linha `conferido`).
     */
    public const ARREDONDAMENTO_MAXIMO_CENTAVOS = 1;

    protected $table = 'integracao_repasse_itens';

    protected $fillable = [
        'repasse_id',
        'pedido_externo_id',
        'repasse_anterior_id',
        'id_externo',
        'valor_bruto',
        'valor_comissao',
        'valor_liquido',
        'valor_venda',
        'comissao_prevista',
        'taxa_prevista',
        'liquido_previsto',
        'situacao',
        'tratamento',
        'justificativa',
    ];

    protected function casts(): array
    {
        return [
            'valor_bruto' => 'decimal:2',
            'valor_comissao' => 'decimal:2',
            'valor_liquido' => 'decimal:2',
            'valor_venda' => 'decimal:2',
            'comissao_prevista' => 'decimal:2',
            'taxa_prevista' => 'decimal:2',
            'liquido_previsto' => 'decimal:2',
            'situacao' => SituacaoItemRepasse::class,
            'tratamento' => TratamentoItemRepasse::class,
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

    /** @return BelongsTo<IntegracaoRepasse, $this> */
    public function repasseAnterior(): BelongsTo
    {
        return $this->belongsTo(IntegracaoRepasse::class, 'repasse_anterior_id');
    }

    /** Rótulo da situação na tela, com o repasse anterior da linha já repassada. */
    public function rotuloSituacao(): string
    {
        return $this->situacao === SituacaoItemRepasse::JA_REPASSADO && $this->repasse_anterior_id !== null
            ? "Já repassado (repasse #{$this->repasse_anterior_id})"
            : $this->situacao->label();
    }

    /** Linha já repassada que a gerência aceitou de novo como ajuste, com justificativa. */
    public function jaRepassadoJustificado(): bool
    {
        return $this->repasse_anterior_id !== null
            && $this->tratamento === TratamentoItemRepasse::AJUSTE
            && filled($this->justificativa);
    }

    public function ehDiferencaDeTotal(): bool
    {
        return $this->pedido_externo_id === null && $this->id_externo === self::ID_DIFERENCA_TOTAL;
    }

    /** A linha conta nos totais do repasse (não foi tirada). */
    public function estaNoRepasse(): bool
    {
        return $this->tratamento !== TratamentoItemRepasse::REMOVIDO;
    }

    /** Divergência que ainda exige tratamento antes de confirmar (D59). */
    public function divergenteSemTratamento(): bool
    {
        return $this->tratamento === null && in_array($this->situacao, [
            SituacaoItemRepasse::DIVERGENTE,
            SituacaoItemRepasse::NAO_ENCONTRADO,
            SituacaoItemRepasse::CANCELADO_COBRADO,
            SituacaoItemRepasse::JA_REPASSADO,
        ], true);
    }

    /** A confirmação grava o `repasse_id` no pedido desta linha. */
    public function marcaPedido(): bool
    {
        return $this->pedido_externo_id !== null && $this->valor_venda !== null && $this->estaNoRepasse();
    }

    /**
     * Ajuste da linha, em centavos: bruto informado pelo app − venda do ERP
     * (`valor_venda` nulo vale zero: o bruto inteiro vira ajuste). Positivo =
     * a favor da loja. Vale para:
     * - a linha aceita como ajuste (`tratamento` = ajuste);
     * - o arredondamento automático: linha `conferido` com bruto e venda, cuja
     *   diferença (até ARREDONDAMENTO_MAXIMO_CENTAVOS) entra sem tratamento,
     *   para o bruto conferido ser sempre a venda do ERP.
     * Zero na linha tirada do repasse, na sem bruto informado (pré-carregada
     * do modo por totais) e nas demais.
     */
    public function ajusteEmCentavos(): int
    {
        if (! $this->estaNoRepasse() || $this->valor_bruto === null) {
            return 0;
        }

        $diferenca = (int) round((float) $this->valor_bruto * 100) - (int) round((float) $this->valor_venda * 100);

        if ($this->tratamento === TratamentoItemRepasse::AJUSTE) {
            return $diferenca;
        }

        return $this->ehArredondamento() ? $diferenca : 0;
    }

    /** Linha conferida com diferença de centavo entre o bruto do app e a venda (ajuste automático). */
    public function ehArredondamento(): bool
    {
        if ($this->situacao !== SituacaoItemRepasse::CONFERIDO || $this->tratamento !== null || $this->valor_bruto === null || $this->valor_venda === null) {
            return false;
        }

        $diferenca = abs((int) round((float) $this->valor_bruto * 100) - (int) round((float) $this->valor_venda * 100));

        return $diferenca > 0 && $diferenca <= self::ARREDONDAMENTO_MAXIMO_CENTAVOS;
    }
}

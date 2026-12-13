<?php

namespace Tests\Support;

use App\Enums\Comportamento;
use App\Enums\FormaPagamento;
use App\Enums\PedidoOrigemEnum;
use App\Enums\Periodicidade;
use App\Enums\StatusLancamento;
use App\Enums\StatusPedidoEnum;
use App\Enums\TipoLancamento;
use App\Models\Caixa;
use App\Models\CanalIntegracao;
use App\Models\ContaFinanceira;
use App\Models\Lancamento;
use App\Models\OpcoesPagamento;
use App\Models\Pedido;
use App\Models\PedidoExterno;
use App\Models\PlanoDespesa;
use App\Models\PlanoReceita;
use App\Models\SessaoCaixa;
use App\Models\User;
use App\Models\Venda;
use App\Services\Integracao\Pedidos\StatusExternoPedido;
use Illuminate\Support\Str;

/**
 * Cenário dos repasses de app (Fase 5A): canal AppX com 12% de comissão,
 * forma do canal com a conta "A receber – AppX" e plano de receita, plano de
 * despesa da comissão, conta bancária de destino e uma sessão de caixa
 * fechada. Os pedidos nascem retirados, com a venda na sessão; contabilizar()
 * faz o que o fechamento faz para a forma do canal (D25): a receita já paga
 * na conta "A receber", ligada à sessão.
 */
trait CenarioRepasseApp
{
    protected CanalIntegracao $canal;

    protected ContaFinanceira $contaAReceber;

    protected ContaFinanceira $banco;

    protected OpcoesPagamento $forma;

    protected PlanoDespesa $planoComissao;

    protected PlanoReceita $planoReceita;

    protected SessaoCaixa $sessao;

    protected User $usuario;

    protected function montarCenarioRepasse(): void
    {
        $this->usuario = User::factory()->admin()->create(['name_first' => 'Gerente']);
        $this->actingAs($this->usuario);

        $this->contaAReceber = ContaFinanceira::factory()->create(['nome' => 'A receber – AppX', 'data_saldo_inicial' => '2026-01-01']);
        $this->banco = ContaFinanceira::factory()->banco()->create(['nome' => 'Banco', 'data_saldo_inicial' => '2026-01-01']);
        $this->planoReceita = PlanoReceita::create(['nome' => 'Vendas por app']);
        $this->planoComissao = PlanoDespesa::create(['nome' => 'Comissão de apps de delivery', 'comportamento' => Comportamento::Variavel, 'periodicidade' => Periodicidade::Eventual]);
        $this->forma = OpcoesPagamento::create([
            'opcaopag_nome' => 'Online – AppX',
            'opcaopag_desc_nfe' => 'others',
            'opcaopag_tipo_taxa' => 'N/A',
            'opcaopag_envio_automatico_nfe' => false,
            'opcaopag_fora_do_caixa' => true,
            'plano_receita_id' => $this->planoReceita->id,
            'conta_financeira_id' => $this->contaAReceber->id,
        ]);
        $this->canal = CanalIntegracao::factory()->create([
            'nome' => 'AppX',
            'forma_pagamento_id' => $this->forma->id,
            'comissao_percentual' => 12,
            'plano_despesa_comissao_id' => $this->planoComissao->id,
            'conta_destino_repasse_id' => $this->banco->id,
        ]);
        $this->sessao = $this->novaSessao();
    }

    protected function novaSessao(): SessaoCaixa
    {
        return SessaoCaixa::create([
            'sessaocaixa_caixa_id' => Caixa::create(['caixa_nome' => 'Caixa '.Str::random(4)])->id,
            'sessaocaixa_status' => 'FECHADA',
            'sessaocaixa_data_hora_abertura' => now()->subHours(8),
            'sessaocaixa_data_hora_fechamento' => now(),
            'sessaocaixa_saldo_inicial' => 0,
            'sessaocaixa_user_id' => $this->usuario->id,
        ]);
    }

    /**
     * Pedido do canal retirado no ERP, com a venda na sessão (sem sessão
     * quando `$sessao` = false; sem venda quando `$comVenda` = false).
     *
     * @param  array<string, mixed>  $atributos
     */
    protected function pedidoRetirado(
        float $valor,
        ?string $idExterno = null,
        string $criadoEm = '2026-12-08 20:00:00',
        SessaoCaixa|false|null $sessao = null,
        bool $comVenda = true,
        array $atributos = [],
    ): PedidoExterno {
        $venda = $comVenda ? Venda::create([
            'venda_sessao_caixa_id' => $sessao === false ? null : ($sessao ?? $this->sessao)->id,
            'venda_status' => 'FINALIZADA',
            'venda_valor_total' => $valor,
        ]) : null;

        $pedido = Pedido::create([
            'pedido_status' => StatusPedidoEnum::ENTREGUE->value,
            'pedido_origem' => PedidoOrigemEnum::APP_PARCEIRO,
            'pedido_venda_id' => $venda?->id,
        ]);

        return PedidoExterno::factory()->doCanal($this->canal)->doPedido($pedido)->create(array_merge([
            'id_externo' => $idExterno ?? 'APP-'.fake()->unique()->numerify('######'),
            'status_externo' => StatusExternoPedido::RETIRADO,
            'valor_subtotal' => $valor,
            'valor_desconto' => 0,
            'created_at' => $criadoEm,
        ], $atributos));
    }

    /**
     * O que o fechamento da sessão lança para a forma do canal: a receita já
     * paga na conta "A receber", ligada à sessão (que passa a contar como
     * contabilizada).
     */
    protected function contabilizar(float $valor, ?SessaoCaixa $sessao = null): Lancamento
    {
        $sessao ??= $this->sessao;

        $lancamento = Lancamento::create([
            'tipo' => TipoLancamento::Receber,
            'sessao_caixa_id' => $sessao->id,
            'plano_receita_id' => $this->planoReceita->id,
            'descricao' => "Vendas Online – AppX — Sessão #{$sessao->id}",
            'valor' => $valor,
            'vencimento' => today(),
            'status' => StatusLancamento::Pendente,
        ]);

        $lancamento->registrarPagamento(
            valor: $valor,
            data: today(),
            forma: FormaPagamento::Transferencia,
            contaFinanceiraId: $this->contaAReceber->id,
            foraDaSessao: true,
        );

        return $lancamento;
    }

    protected function saldo(ContaFinanceira $conta): float
    {
        return round((float) $conta->fresh()->saldo_atual, 2);
    }
}

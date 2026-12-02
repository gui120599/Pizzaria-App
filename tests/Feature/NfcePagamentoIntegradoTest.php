<?php

namespace Tests\Feature;

use App\Models\CartoesPagamento;
use App\Models\Maquininha;
use App\Models\OpcoesPagamento;
use App\Models\PagamentosVenda;
use App\Models\Venda;
use App\Services\NfeIoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Rejeição 392: pagamento integrado (tpIntegra=1) sem CNPJ da credenciadora,
 * bandeira ou autorização. Todo Pix recebido na maquininha Stone caía nela.
 */
class NfcePagamentoIntegradoTest extends TestCase
{
    use RefreshDatabase;

    private Venda $venda;

    private Maquininha $stone;

    private OpcoesPagamento $pix;

    private OpcoesPagamento $credito;

    protected function setUp(): void
    {
        parent::setUp();

        $this->venda = Venda::create(['venda_status' => 'FINALIZADA', 'venda_valor_itens' => 100, 'venda_valor_total' => 100, 'venda_valor_pago' => 100]);
        $this->stone = Maquininha::create(['nome' => 'Sunmi', 'operadora' => 'stone']);
        $this->pix = OpcoesPagamento::create(['opcaopag_nome' => 'Pix QRCode', 'opcaopag_desc_nfe' => 'InstantPayment', 'opcaopag_tipo_taxa' => 'N/A', 'opcaopag_valor_percentual_taxa' => 0]);
        $this->credito = OpcoesPagamento::create(['opcaopag_nome' => 'Cartão Crédito', 'opcaopag_desc_nfe' => 'creditCard', 'opcaopag_tipo_taxa' => 'N/A', 'opcaopag_valor_percentual_taxa' => 0]);
    }

    /** @param  array<string, mixed>  $atributos */
    private function pagamento(OpcoesPagamento $opcao, array $atributos = []): void
    {
        PagamentosVenda::create($atributos + [
            'pg_venda_venda_id' => $this->venda->id,
            'pg_venda_opcaopagamento_id' => $opcao->id,
            'pg_venda_valor_pagamento' => 100,
            'pg_venda_valor_recebido' => 100,
            'pg_venda_valor_pago_pelo_cliente' => 100,
            'pg_venda_valor_troco' => 0,
        ]);
    }

    /** @return array<string, mixed> */
    private function cartaoDaNota(): array
    {
        $metodo = new ReflectionMethod(NfeIoService::class, 'montarPagamentos');
        [$grupo] = $metodo->invoke(app(NfeIoService::class), $this->venda->fresh()->load('pagamentos.opcaoPagamento', 'pagamentos.cartao', 'pagamentos.maquininha'));

        return $grupo['paymentDetail'][0]['card'];
    }

    public function test_pix_integrado_na_stone_leva_cnpj_da_stone_bandeira_outros_e_autorizacao(): void
    {
        $this->pagamento($this->pix, ['pg_venda_tipo_integracao' => 'integrated', 'pg_venda_maquininha_id' => $this->stone->id, 'pg_venda_numero_autorizacao_cartao' => 'KOJFDOT78P']);

        $this->assertSame([
            'federalTaxNumber' => '16501555000157',
            'flag' => 'Other',
            'authorization' => 'KOJFDOT78P',
            'integrationPaymentType' => 'integrated',
        ], $this->cartaoDaNota());
    }

    public function test_cartao_integrado_com_bandeira_mantem_os_dados_cadastrados(): void
    {
        $visa = CartoesPagamento::create(['cartao_bandeira' => 'Visa', 'cartao_cnpj_credenciadora' => '31551765000143']);
        $this->pagamento($this->credito, ['pg_venda_tipo_integracao' => 'integrated', 'pg_venda_maquininha_id' => $this->stone->id, 'pg_venda_cartao_id' => $visa->id, 'pg_venda_numero_autorizacao_cartao' => 'A1']);

        $cartao = $this->cartaoDaNota();
        $this->assertSame('31551765000143', $cartao['federalTaxNumber']);
        // O banco de testes tem o enum antigo em minúsculas; em produção o valor gravado é "Visa".
        $this->assertEqualsIgnoringCase('Visa', $cartao['flag']);
        $this->assertSame('integrated', $cartao['integrationPaymentType']);
    }

    public function test_bandeira_vai_com_o_nome_da_nfeio_e_nao_com_o_rotulo(): void
    {
        $outros = CartoesPagamento::create(['cartao_bandeira' => 'Outros', 'cartao_cnpj_credenciadora' => '11222333000181']);
        $this->pagamento($this->credito, ['pg_venda_tipo_integracao' => 'notIntegrated', 'pg_venda_cartao_id' => $outros->id]);

        $this->assertEqualsIgnoringCase('Other', $this->cartaoDaNota()['flag']);
    }

    public function test_integrado_sem_autorizacao_sai_como_nao_integrado(): void
    {
        $this->pagamento($this->pix, ['pg_venda_tipo_integracao' => 'integrated', 'pg_venda_maquininha_id' => $this->stone->id]);

        $this->assertSame('notIntegrated', $this->cartaoDaNota()['integrationPaymentType']);
    }

    public function test_integrado_fora_da_stone_sem_cnpj_sai_como_nao_integrado(): void
    {
        $this->pagamento($this->pix, ['pg_venda_tipo_integracao' => 'integrated', 'pg_venda_numero_autorizacao_cartao' => 'X1']);

        $this->assertSame('notIntegrated', $this->cartaoDaNota()['integrationPaymentType']);
    }

    public function test_pix_lancado_a_mao_segue_como_antes(): void
    {
        $this->pagamento($this->pix, ['pg_venda_tipo_integracao' => 'notIntegrated']);

        $this->assertSame([
            'federalTaxNumber' => null,
            'flag' => null,
            'authorization' => null,
            'integrationPaymentType' => 'notIntegrated',
        ], $this->cartaoDaNota());
    }
}

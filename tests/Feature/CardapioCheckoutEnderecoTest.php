<?php

namespace Tests\Feature;

use App\Enums\ProdutoTipoEnum;
use App\Models\Categoria;
use App\Models\Cliente;
use App\Models\HorarioFuncionamento;
use App\Models\OpcoesEntregas;
use App\Models\Pedido;
use App\Models\Produto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Endereço digitado no checkout do cardápio × endereço do cadastro do cliente. */
class CardapioCheckoutEnderecoTest extends TestCase
{
    use RefreshDatabase;

    private const TELEFONE = '(62) 98877-6655';

    private OpcoesEntregas $entrega;

    private OpcoesEntregas $retirada;

    private Produto $pizza;

    protected function setUp(): void
    {
        parent::setUp();

        HorarioFuncionamento::create([
            'horario_dia_semana' => now()->dayOfWeek,
            'horario_ativo' => true,
            'horario_abertura' => '00:00:00',
            'horario_fechamento' => '23:59:59',
        ]);
        $this->entrega = OpcoesEntregas::create(['opcaoentrega_nome' => 'Entregar', 'opcaoentrega_requer_endereco' => true, 'opcaoentrega_valor_frete' => 0, 'opcaoentrega_min_valor_frete' => 0]);
        $this->retirada = OpcoesEntregas::create(['opcaoentrega_nome' => 'Retirada', 'opcaoentrega_valor_frete' => 0, 'opcaoentrega_min_valor_frete' => 0]);
        $this->pizza = Produto::create([
            'produto_descricao' => 'Calabresa',
            'produto_categoria_id' => Categoria::create(['categoria_nome' => 'Cardápio', 'categoria_cardapio' => true])->id,
            'produto_tipo' => ProdutoTipoEnum::PRODUZIDO->value,
            'produto_preco_venda' => 50.00,
            'produto_cardapio' => true,
        ]);
    }

    public function test_pedidos_com_o_endereco_pre_preenchido_nao_somam_numero_e_bairro_no_cadastro(): void
    {
        $cliente = $this->clienteComEndereco();

        for ($pedido = 0; $pedido < 3; $pedido++) {
            $preenchido = $this->getJson(route('cardapio.lookup_cliente', ['telefone' => self::TELEFONE]))->json('endereco');
            $this->assertSame('Rua do Cadastro, 100, Centro', $preenchido);

            $this->checkout($this->entrega, $preenchido)->assertOk();
        }

        $this->assertDatabaseHas('clientes', [
            'id' => $cliente->id,
            'cliente_endereco' => 'Rua do Cadastro',
            'cliente_numero_endereco' => '100',
            'cliente_bairro' => 'Centro',
        ]);
        $this->assertSame(['Rua do Cadastro, 100, Centro'], Pedido::pluck('pedido_endereco_entrega')->unique()->values()->all());
    }

    public function test_endereco_pre_preenchido_com_outra_caixa_e_espacos_conta_como_o_mesmo(): void
    {
        $cliente = $this->clienteComEndereco();

        $this->checkout($this->entrega, '  rua do cadastro ,100,   CENTRO ')->assertOk();

        $this->assertDatabaseHas('clientes', ['id' => $cliente->id, 'cliente_endereco' => 'Rua do Cadastro', 'cliente_numero_endereco' => '100', 'cliente_bairro' => 'Centro']);
    }

    public function test_endereco_novo_no_cardapio_vira_o_endereco_do_cadastro_sem_o_numero_e_bairro_antigos(): void
    {
        $cliente = $this->clienteComEndereco();

        $this->checkout($this->entrega, 'Rua Nova, 200, Jardim América')->assertOk();

        $this->assertDatabaseHas('clientes', [
            'id' => $cliente->id,
            'cliente_endereco' => 'Rua Nova, 200, Jardim América',
            'cliente_numero_endereco' => null,
            'cliente_bairro' => null,
        ]);
        $this->getJson(route('cardapio.lookup_cliente', ['telefone' => self::TELEFONE]))
            ->assertJson(['encontrado' => true, 'endereco' => 'Rua Nova, 200, Jardim América']);
    }

    public function test_retirada_sem_endereco_nao_apaga_o_endereco_do_cadastro(): void
    {
        $cliente = $this->clienteComEndereco();

        $this->checkout($this->retirada, null)->assertOk();

        $this->assertDatabaseHas('clientes', ['id' => $cliente->id, 'cliente_endereco' => 'Rua do Cadastro', 'cliente_numero_endereco' => '100', 'cliente_bairro' => 'Centro']);
    }

    public function test_cliente_novo_fica_com_o_endereco_digitado(): void
    {
        $this->checkout($this->entrega, 'Rua das Flores, 15, Setor Sul')->assertOk();

        $this->assertDatabaseHas('clientes', ['cliente_celular_normalizado' => '62988776655', 'cliente_endereco' => 'Rua das Flores, 15, Setor Sul']);
    }

    public function test_endereco_maior_que_o_cadastro_comporta_e_recusado_com_mensagem(): void
    {
        $this->checkout($this->entrega, str_repeat('a', 256))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['endereco' => 'O endereço de entrega pode ter no máximo 255 caracteres.']);

        $this->assertSame(0, Pedido::count());
    }

    private function clienteComEndereco(): Cliente
    {
        return Cliente::create([
            'cliente_nome' => 'Maria',
            'cliente_tipo' => 'Física',
            'cliente_celular' => self::TELEFONE,
            'cliente_endereco' => 'Rua do Cadastro',
            'cliente_numero_endereco' => '100',
            'cliente_bairro' => 'Centro',
        ]);
    }

    private function checkout(OpcoesEntregas $opcao, ?string $endereco): TestResponse
    {
        return $this->postJson(route('cardapio.checkout'), [
            'nome' => 'Maria',
            'telefone' => self::TELEFONE,
            'opcao_entrega_id' => $opcao->id,
            'endereco' => $endereco,
            'pagamento_nome' => 'Dinheiro',
            'itens' => [['id' => $this->pizza->id, 'qty' => 1]],
        ]);
    }
}

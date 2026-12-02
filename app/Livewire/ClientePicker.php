<?php

namespace App\Livewire;

use App\Models\Cliente;
use App\Services\ClienteResolverService;
use App\Services\IBGEServices;
use App\Support\Telefone;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Busca/seleção de cliente pro atendimento de pedido — telefone com busca
 * automática (mesma regra de PedidoController::resolverCliente()), CEP com
 * autopreenchimento (via IBGEServices::buscaCep(), mesmo padrão já usado em
 * ClienteForm), e opção de pedido sem cliente cadastrado (pedido_cliente_id
 * já é nullable, com withDefault() no relacionamento).
 *
 * Só entrega dados normalizados via evento — a resolução final (criar/
 * atualizar o Cliente de verdade) acontece no save() da Page pai, igual ao
 * resolverCliente() legado: achou por telefone -> atualiza nome/endereço
 * (nunca apaga endereço já salvo se vier em branco); não achou -> cria.
 */
class ClientePicker extends Component
{
    private const UFS = [
        'AC' => 'Acre', 'AL' => 'Alagoas', 'AP' => 'Amapá', 'AM' => 'Amazonas',
        'BA' => 'Bahia', 'CE' => 'Ceará', 'DF' => 'Distrito Federal', 'ES' => 'Espírito Santo',
        'GO' => 'Goiás', 'MA' => 'Maranhão', 'MT' => 'Mato Grosso', 'MS' => 'Mato Grosso do Sul',
        'MG' => 'Minas Gerais', 'PA' => 'Pará', 'PB' => 'Paraíba', 'PR' => 'Paraná',
        'PE' => 'Pernambuco', 'PI' => 'Piauí', 'RJ' => 'Rio de Janeiro', 'RN' => 'Rio Grande do Norte',
        'RS' => 'Rio Grande do Sul', 'RO' => 'Rondônia', 'RR' => 'Roraima', 'SC' => 'Santa Catarina',
        'SP' => 'São Paulo', 'SE' => 'Sergipe', 'TO' => 'Tocantins',
    ];

    /**
     * Campos que a página pai recebe em clienteData: pelo evento
     * pedido-cliente-atualizado e pelo espelho no navegador
     * (cliente-picker.blade.php), que os copia a cada digitação para o
     * "Salvar" da página nunca sair com o valor antigo.
     *
     * @var list<string>
     */
    public const CAMPOS_DO_PEDIDO = [
        'clienteId', 'celular', 'nome',
        'enderecoRua', 'enderecoNumero', 'enderecoBairro', 'enderecoCidade', 'enderecoUf', 'enderecoCep',
        'enderecoEntrega', 'semCliente',
    ];

    public ?int $clienteId = null;

    public string $celular = '';

    public string $nome = '';

    public string $enderecoRua = '';

    public string $enderecoNumero = '';

    public string $enderecoBairro = '';

    public string $enderecoCidade = '';

    public string $enderecoUf = '';

    public string $enderecoCep = '';

    /**
     * Endereço de entrega em texto livre, gravado no pedido em edição. Nulo no
     * pedido novo (campos estruturados acima). Preenchido, a tela mostra só
     * este campo e nunca o completa sozinha com o cadastro do cliente — só pelo
     * botão "usar endereço do cadastro".
     */
    public ?string $enderecoEntrega = null;

    public bool $clienteEncontrado = false;

    public bool $cepNaoEncontrado = false;

    public bool $semCliente = false;

    /** A opção de entrega do pedido exige endereço: o bloco já abre expandido. */
    public bool $requerEndereco = false;

    /** Só mostra o bloco de endereço quando a opção de entrega escolhida exige (Atender Pedido). */
    public bool $enderecoSomenteComEntrega = false;

    public bool $buscaModalAberta = false;

    public string $buscaQuery = '';

    public function mount(array $inicial = [], bool $enderecoSomenteComEntrega = false): void
    {
        $this->enderecoSomenteComEntrega = $enderecoSomenteComEntrega;
        $this->clienteId = $inicial['clienteId'] ?? null;
        $this->celular = (string) Telefone::formatar($inicial['celular'] ?? null);
        $this->nome = $inicial['nome'] ?? '';
        $this->enderecoRua = $inicial['enderecoRua'] ?? '';
        $this->enderecoNumero = $inicial['enderecoNumero'] ?? '';
        $this->enderecoBairro = $inicial['enderecoBairro'] ?? '';
        $this->enderecoCidade = $inicial['enderecoCidade'] ?? '';
        $this->enderecoUf = $inicial['enderecoUf'] ?? '';
        $this->enderecoCep = $inicial['enderecoCep'] ?? '';
        $this->enderecoEntrega = isset($inicial['enderecoEntrega']) ? (string) $inicial['enderecoEntrega'] : null;
        $this->semCliente = $inicial['semCliente'] ?? false;
        $this->requerEndereco = (bool) ($inicial['requerEndereco'] ?? false);
        $this->clienteEncontrado = (bool) $this->clienteId;
    }

    public function updatedCelular(): void
    {
        if (Telefone::canonico($this->celular) !== null) {
            $this->buscarPorCelular($this->celular);
        } else {
            $this->clienteEncontrado = false;
            $this->clienteId = null;
        }

        $this->emitirMudanca();
    }

    private function buscarPorCelular(string $celular): void
    {
        $cliente = app(ClienteResolverService::class)->buscarPorCelular($celular);

        if (! $cliente) {
            $this->clienteEncontrado = false;
            $this->clienteId = null;

            return;
        }

        $this->preencherDoCliente($cliente);
    }

    private function preencherDoCliente(Cliente $cliente): void
    {
        $this->clienteId = $cliente->id;
        $this->clienteEncontrado = true;
        $this->nome = $cliente->cliente_nome;

        if ($this->enderecoEntrega !== null) {
            return;
        }

        // Não sobrescreve o que o atendente já digitou nesta tela — só
        // preenche o que ainda está em branco (mesma regra de "não apagar
        // endereço já salvo" do resolverCliente() legado, na outra direção).
        $this->enderecoRua = $this->enderecoRua !== '' ? $this->enderecoRua : (string) ($cliente->cliente_endereco ?? '');
        $this->enderecoNumero = $this->enderecoNumero !== '' ? $this->enderecoNumero : (string) ($cliente->cliente_numero_endereco ?? '');
        $this->enderecoBairro = $this->enderecoBairro !== '' ? $this->enderecoBairro : (string) ($cliente->cliente_bairro ?? '');
        $this->enderecoCidade = $this->enderecoCidade !== '' ? $this->enderecoCidade : (string) ($cliente->cliente_cidade ?? '');
        $this->enderecoUf = $this->enderecoUf !== '' ? $this->enderecoUf : (string) ($cliente->cliente_uf_estado ?? '');
        $this->enderecoCep = $this->enderecoCep !== '' ? $this->enderecoCep : (string) ($cliente->cliente_cep ?? '');
    }

    public function selecionarDaBusca(int $clienteId): void
    {
        $cliente = Cliente::find($clienteId);

        if (! $cliente) {
            return;
        }

        $this->preencherDoCliente($cliente);
        $this->celular = (string) Telefone::formatar($cliente->cliente_celular);
        $this->buscaModalAberta = false;
        $this->buscaQuery = '';
        $this->emitirMudanca();
    }

    /** Endereço atual do cadastro do cliente selecionado, no mesmo formato do snapshot do pedido. */
    #[Computed]
    public function enderecoDoCadastro(): ?string
    {
        $cliente = $this->clienteId ? Cliente::find($this->clienteId) : null;

        if (! $cliente) {
            return null;
        }

        $partes = array_filter([
            $cliente->cliente_endereco,
            $cliente->cliente_numero_endereco,
            $cliente->cliente_bairro,
            $cliente->cliente_cidade,
        ], fn ($v) => filled($v));

        return $partes !== [] ? implode(', ', $partes) : null;
    }

    public function usarEnderecoDoCadastro(): void
    {
        $endereco = $this->enderecoDoCadastro();

        if ($this->enderecoEntrega === null || $endereco === null) {
            return;
        }

        $this->enderecoEntrega = $endereco;
        $this->emitirMudanca();
    }

    #[Computed]
    public function resultadosBusca(): Collection
    {
        if (trim($this->buscaQuery) === '') {
            return collect();
        }

        $digitos = preg_replace('/\D/', '', $this->buscaQuery) ?? '';

        return Cliente::query()
            ->naoAvulsos()
            ->where(fn ($query) => $query
                ->where('cliente_nome', 'like', "%{$this->buscaQuery}%")
                ->when($digitos !== '', fn ($q) => $q->orWhere(fn ($w) => $w->buscarPorTelefone($digitos))))
            ->limit(10)
            ->get();
    }

    public function buscarPorCep(): void
    {
        $cep = preg_replace('/\D/', '', $this->enderecoCep) ?? '';
        $this->cepNaoEncontrado = false;

        if (strlen($cep) !== 8) {
            return;
        }

        $dados = IBGEServices::buscaCep($cep);

        if (empty($dados) || ! empty($dados['erro'])) {
            $this->cepNaoEncontrado = true;

            return;
        }

        $uf = strtoupper((string) ($dados['uf'] ?? ''));

        $this->enderecoRua = $this->enderecoRua !== '' ? $this->enderecoRua : (string) ($dados['logradouro'] ?? '');
        $this->enderecoBairro = $this->enderecoBairro !== '' ? $this->enderecoBairro : (string) ($dados['bairro'] ?? '');
        $this->enderecoCidade = $this->enderecoCidade !== '' ? $this->enderecoCidade : (string) ($dados['localidade'] ?? '');
        $this->enderecoUf = $this->enderecoUf !== '' ? $this->enderecoUf : $uf;

        $this->emitirMudanca();
    }

    public function updatedSemCliente(): void
    {
        if ($this->semCliente) {
            $this->clienteId = null;
            $this->clienteEncontrado = false;
        }

        $this->emitirMudanca();
    }

    public function updated(string $name): void
    {
        if ($name === 'nome' || str_starts_with($name, 'endereco')) {
            $this->emitirMudanca();
        }
    }

    /** Nome do estado a partir da UF, mesma tabela usada em ClienteForm — sem chamada de API a cada digitação. */
    public function nomeEstado(): ?string
    {
        return self::UFS[strtoupper($this->enderecoUf)] ?? null;
    }

    private function emitirMudanca(): void
    {
        $this->dispatch('pedido-cliente-atualizado', dados: collect(self::CAMPOS_DO_PEDIDO)
            ->mapWithKeys(fn (string $campo): array => [$campo => $this->{$campo}])
            ->all());
    }

    public function render()
    {
        return view('livewire.cliente-picker');
    }
}

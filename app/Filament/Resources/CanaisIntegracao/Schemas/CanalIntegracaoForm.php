<?php

namespace App\Filament\Resources\CanaisIntegracao\Schemas;

use App\Enums\ConectorCanalEnum;
use App\Enums\Financeiro\TipoContaFinanceira;
use App\Models\CanalIntegracao;
use App\Models\ContaFinanceira;
use App\Models\OpcoesPagamento;
use App\Models\PlanoDespesa;
use App\Models\PlanoReceita;
use App\Services\Integracao\ChecklistHomologacao;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Leandrocfe\FilamentPtbrFormFields\Money;

class CanalIntegracaoForm
{
    /** Aviso padrão do modo teste. */
    public const AJUDA_MODO_TESTE = 'Para homologação com o parceiro. Pedidos recebidos em modo teste não entram na operação (painel, cozinha, estoque, caixa).';

    /**
     * Aviso ao desligar o modo teste de um canal com pedidos de teste (D49):
     * eles continuam de teste, e o recomendado é um canal separado para a
     * produção. Não impede salvar.
     */
    public const AVISO_DESLIGAR_MODO_TESTE = 'Atenção: os pedidos de teste deste canal continuam como teste (não viram pedidos reais). O recomendado é criar outro canal para a produção e manter este para homologação.';

    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Canal')
                ->icon('heroicon-o-arrows-right-left')
                ->columns(2)
                ->columnSpanFull()
                ->schema([
                    TextInput::make('nome')
                        ->label('Nome')
                        ->required()
                        ->maxLength(100)
                        ->placeholder('Ex.: App Parceiro'),

                    TextInput::make('slug')
                        ->label('Identificador')
                        ->maxLength(60)
                        ->alphaDash()
                        ->unique(ignoreRecord: true)
                        ->required(fn (string $operation): bool => $operation === 'edit')
                        ->helperText('Usado nos registros de mensagens. Em branco, é gerado a partir do nome.'),

                    Select::make('conector')
                        ->label('Formato da API')
                        ->options(collect(ConectorCanalEnum::cases())
                            ->mapWithKeys(fn (ConectorCanalEnum $conector): array => [$conector->value => $conector->label()])
                            ->all())
                        ->disableOptionWhen(fn (string $value): bool => $value !== ConectorCanalEnum::API_PROPRIA->value)
                        ->default(ConectorCanalEnum::API_PROPRIA->value)
                        ->selectablePlaceholder(false)
                        ->required()
                        ->helperText('Open Delivery ainda não está disponível.'),

                    Select::make('forma_pagamento_id')
                        ->label('Forma de pagamento dos pedidos')
                        ->relationship(
                            'formaPagamento',
                            'opcaopag_nome',
                            modifyQueryUsing: fn (Builder $query, ?CanalIntegracao $record): Builder => $query->where(fn (Builder $formas): Builder => $formas
                                ->doCanalDeApp()
                                ->when($record?->forma_pagamento_id, fn (Builder $atual, int|string $id): Builder => $atual->orWhere($formas->qualifyColumn('id'), $id))),
                        )
                        ->searchable()
                        ->preload()
                        ->rule(fn (): Closure => self::regraFormaDoCanal())
                        ->helperText('Usada nos pedidos que chegarem por este canal. Só aparecem formas "fora do caixa" e sem envio automático de NFC-e (a nota é do app). Use "Criar forma do canal" se não houver nenhuma.'),

                    TextInput::make('tempo_preparo_minutos')
                        ->label('Tempo estimado')
                        ->numeric()
                        ->integer()
                        ->minValue(1)
                        ->maxValue(600)
                        ->default(40)
                        ->suffix('min')
                        ->required()
                        ->helperText('Informado ao app na situação da loja.'),

                    TextInput::make('minutos_alerta_aceite')
                        ->label('Alerta de pedido sem aceite')
                        ->numeric()
                        ->integer()
                        ->minValue(1)
                        ->maxValue(120)
                        ->default(5)
                        ->suffix('min')
                        ->required(),

                    TextInput::make('percentual_acrescimo_opcoes')
                        ->label('Acréscimo em adicionais e opções')
                        ->numeric()
                        ->minValue(0)
                        ->maxValue(999.99)
                        ->step(0.01)
                        ->default(0)
                        ->suffix('%')
                        ->required()
                        ->helperText('Aplicado ao valor de adicionais e opções de perguntas (ex.: borda) no catálogo do canal. Os produtos têm preço próprio na aba Produtos.'),

                    Toggle::make('ativo')
                        ->label('Ativo')
                        ->default(false)
                        ->helperText('Desativado, o token deixa de funcionar e o app não acessa a API.'),

                    Toggle::make('modo_teste')
                        ->label('Modo teste')
                        ->default(true)
                        ->live()
                        ->helperText(fn (Get $get, ?CanalIntegracao $record): string => self::ajudaModoTeste((bool) $get('modo_teste'), $record)),
                ]),

            Section::make('Homologação')
                ->description('Passos do roteiro de homologação, marcados sozinhos pelas mensagens trocadas com o app.')
                ->icon('heroicon-o-clipboard-document-check')
                ->columns(2)
                ->columnSpanFull()
                ->collapsible()
                ->visible(fn (?CanalIntegracao $record): bool => (bool) $record?->modo_teste)
                ->schema(fn (?CanalIntegracao $record): array => self::passosHomologacao($record)),

            self::secaoRepasse(),

            Section::make('Webhook')
                ->description('Endereço para avisar o app sobre pedidos, catálogo e loja. Use "Enviar evento de teste" para conferir.')
                ->icon('heroicon-o-bell-alert')
                ->columns(2)
                ->columnSpanFull()
                ->collapsible()
                ->collapsed()
                ->schema([
                    TextInput::make('webhook_url')
                        ->label('URL do webhook')
                        ->url()
                        ->maxLength(255)
                        ->rule(fn (Get $get): Closure => self::regraWebhookHttps((bool) $get('modo_teste')))
                        ->helperText('Precisa ser https://. http:// só é aceito com o canal em modo teste.'),

                    TextInput::make('webhook_segredo')
                        ->label('Segredo do webhook')
                        ->password()
                        ->revealable()
                        // O segredo não volta para a tela (fica oculto no model): em branco mantém o atual.
                        ->dehydrated(fn (?string $state): bool => filled($state))
                        ->required(fn (Get $get, ?CanalIntegracao $record): bool => self::exigeSegredo($get('webhook_url'), $record))
                        ->validationMessages(['required' => 'Cadastre o segredo do webhook: sem ele os avisos não saem assinados.'])
                        ->helperText('Obrigatório com a URL preenchida. Em branco mantém o segredo atual.'),
                ]),
        ]);
    }

    /** Dias da semana do repasse, no `dayOfWeek` do Carbon (0 = domingo). */
    public const DIAS_DA_SEMANA = [
        0 => 'Domingo',
        1 => 'Segunda-feira',
        2 => 'Terça-feira',
        3 => 'Quarta-feira',
        4 => 'Quinta-feira',
        5 => 'Sexta-feira',
        6 => 'Sábado',
    ];

    /**
     * Condições comerciais do app (Fase 5A, D56): a base da previsão de cada
     * pedido (comissão, líquido e data) e dos lançamentos da confirmação do
     * repasse. Os planos dos ajustes e as colunas da planilha ficam em
     * `configuracoes` (CanalIntegracao::CONFIG_*).
     */
    public static function secaoRepasse(): Section
    {
        $colunas = [
            'id_externo' => 'Coluna do id do pedido',
            'bruto' => 'Coluna do bruto',
            'comissao' => 'Coluna da comissão',
            'liquido' => 'Coluna do líquido',
        ];

        return Section::make('Repasse')
            ->description('Condições do app para prever e conferir os repasses (Financeiro › Repasses dos apps).')
            ->icon('heroicon-o-banknotes')
            ->columns(2)
            ->columnSpanFull()
            ->collapsible()
            ->collapsed()
            ->schema([
                TextInput::make('comissao_percentual')
                    ->label('Comissão')
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(100)
                    ->step(0.01)
                    ->suffix('%')
                    ->helperText('Sobre o valor da venda (sem a taxa de entrega do app).'),

                Money::make('taxa_fixa_pedido')
                    ->label('Taxa fixa por pedido')
                    // Opcional: vazio fica vazio (o Money sozinho grava 0,00).
                    ->formatStateUsing(fn (mixed $state): ?string => filled($state) && (float) $state > 0 ? number_format((float) $state, 2, ',', '.') : null)
                    ->dehydrateStateUsing(fn (mixed $state): ?float => self::dinheiroOuNulo($state))
                    ->helperText('Opcional. Cobrada pelo app em cada pedido, além da comissão.'),

                TextInput::make('repasse_prazo_dias')
                    ->label('Prazo do repasse')
                    ->numeric()
                    ->integer()
                    ->minValue(0)
                    ->maxValue(365)
                    ->suffix('dias')
                    ->helperText('Dias depois do pedido. Com o dia da semana, é o prazo mínimo.'),

                Select::make('repasse_dia_semana')
                    ->label('Dia da semana do repasse')
                    ->options(self::DIAS_DA_SEMANA)
                    ->placeholder('Sem dia fixo')
                    ->helperText('Quando o app paga num dia fixo da semana.'),

                Select::make('plano_despesa_comissao_id')
                    ->label('Plano de despesa da comissão')
                    ->options(fn (): array => PlanoDespesa::query()->orderBy('nome')->pluck('nome', 'id')->all())
                    ->searchable()
                    ->helperText('A comissão e as taxas do app viram despesa neste plano.'),

                Select::make('conta_destino_repasse_id')
                    ->label('Conta onde o repasse cai')
                    ->options(fn (): array => self::contasDeDestino())
                    ->searchable()
                    ->helperText('Sugerida em cada repasse novo.'),

                Select::make('configuracoes.'.CanalIntegracao::CONFIG_PLANO_RECEITA_AJUSTE)
                    ->label('Plano do ajuste a favor')
                    ->options(fn (): array => PlanoReceita::query()->orderBy('nome')->pluck('nome', 'id')->all())
                    ->searchable()
                    ->placeholder('O plano de receita da forma do canal')
                    ->helperText('Quando o app paga mais que a venda (ex.: desconto patrocinado pelo app).'),

                Select::make('configuracoes.'.CanalIntegracao::CONFIG_PLANO_DESPESA_AJUSTE)
                    ->label('Plano do ajuste contra')
                    ->options(fn (): array => PlanoDespesa::query()->orderBy('nome')->pluck('nome', 'id')->all())
                    ->searchable()
                    ->placeholder('O plano da comissão')
                    ->helperText('Quando o app paga menos que a venda.'),

                ...collect($colunas)->map(fn (string $rotulo, string $campo): TextInput => TextInput::make('configuracoes.'.CanalIntegracao::CONFIG_REPASSE_COLUNAS.'.'.$campo)
                    ->label($rotulo)
                    ->maxLength(60)
                    ->placeholder(CanalIntegracao::REPASSE_COLUNAS_PADRAO[$campo])
                    ->helperText('Cabeçalho na planilha do app. Em branco, vale o padrão.'))
                    ->values()
                    ->all(),
            ]);
    }

    /**
     * Contas que podem receber o repasse: todas menos o Caixa PDV (o dinheiro
     * do app nunca passa pela gaveta).
     *
     * @return array<int, string>
     */
    public static function contasDeDestino(): array
    {
        return ContaFinanceira::query()
            ->ordenadas()
            ->where('tipo', '!=', TipoContaFinanceira::CaixaPdv)
            ->pluck('nome', 'id')
            ->all();
    }

    /** Valor de um Money opcional: vazio ou zero vira null. */
    public static function dinheiroOuNulo(mixed $state): ?float
    {
        if ($state === null || $state === '') {
            return null;
        }

        $valor = is_numeric($state) ? (float) $state : (int) preg_replace('/\D/', '', (string) $state) / 100;

        return $valor > 0 ? round($valor, 2) : null;
    }

    public static function ajudaModoTeste(bool $modoTeste, ?CanalIntegracao $record): string
    {
        if (! $modoTeste && $record !== null && $record->pedidosExternos()->teste()->exists()) {
            return self::AVISO_DESLIGAR_MODO_TESTE;
        }

        return self::AJUDA_MODO_TESTE;
    }

    /**
     * Checklist de homologação (D51) em entradas só de leitura: o progresso
     * e um item por passo, com a data em que foi feito ou "pendente". Uma
     * consulta (ChecklistHomologacao::para).
     *
     * @return list<TextEntry>
     */
    public static function passosHomologacao(?CanalIntegracao $record): array
    {
        if ($record === null || ! $record->modo_teste) {
            return [];
        }

        $passos = ChecklistHomologacao::para($record);
        $feitos = ChecklistHomologacao::feitos($passos);
        $total = ChecklistHomologacao::total();

        $entradas = [
            TextEntry::make('homologacao_progresso')
                ->label('Progresso')
                ->state("{$feitos} de {$total} passos concluídos")
                ->badge()
                ->color($feitos === $total ? 'success' : 'warning')
                ->columnSpanFull(),
        ];

        foreach ($passos as $indice => $passo) {
            $entradas[] = TextEntry::make('homologacao_'.$passo['chave'])
                ->label(($indice + 1).'. '.$passo['passo'])
                ->state($passo['feito_em'] !== null ? '✓ '.$passo['feito_em']->format('d/m/Y H:i') : 'pendente')
                ->badge()
                ->color($passo['feito_em'] !== null ? 'success' : 'gray');
        }

        return $entradas;
    }

    /**
     * D43: a URL do webhook precisa ser `https://`, exceto com o canal em
     * modo teste (a homologação pode usar `http://`). Outro esquema (ftp://,
     * por exemplo, que o `->url()` aceita) é recusado sempre.
     */
    public static function regraWebhookHttps(bool $modoTeste): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($modoTeste): void {
            if (blank($value)) {
                return;
            }

            $url = mb_strtolower((string) $value);

            if (str_starts_with($url, 'https://')) {
                return;
            }

            if ($modoTeste && str_starts_with($url, 'http://')) {
                return;
            }

            $fail($modoTeste
                ? 'A URL do webhook precisa começar com https:// ou http://.'
                : 'A URL do webhook precisa começar com https://. http:// só é aceito com o canal em modo teste.');
        };
    }

    /**
     * O segredo é obrigatório com a URL preenchida enquanto o canal ainda não
     * tem um salvo: todo aviso vai assinado (D33). Lê o valor cru (cifrado)
     * para não decifrar o segredo só para saber se existe.
     */
    public static function exigeSegredo(mixed $webhookUrl, ?CanalIntegracao $record): bool
    {
        return filled($webhookUrl) && blank($record?->getRawOriginal('webhook_segredo'));
    }

    /**
     * Validação no servidor da forma do canal: só forma fora do caixa e sem
     * envio automático de NFC-e (OpcoesPagamento::serveParaCanalDeApp). A
     * forma já vinculada que não cumpre continua visível no select, mas o
     * canal só salva depois de trocá-la.
     */
    public static function regraFormaDoCanal(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (blank($value)) {
                return;
            }

            $forma = OpcoesPagamento::find($value);

            if ($forma === null || ! $forma->serveParaCanalDeApp()) {
                $fail('A forma de pagamento do canal precisa ser "fora do caixa" e sem envio automático de NFC-e: a nota do pedido de app é do app.');
            }
        };
    }
}

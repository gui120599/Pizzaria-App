<?php

namespace App\Filament\Resources\CanaisIntegracao\Schemas;

use App\Enums\ConectorCanalEnum;
use App\Models\CanalIntegracao;
use App\Models\OpcoesPagamento;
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

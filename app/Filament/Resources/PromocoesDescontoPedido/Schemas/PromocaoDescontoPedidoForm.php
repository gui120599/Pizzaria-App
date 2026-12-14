<?php

namespace App\Filament\Resources\PromocoesDescontoPedido\Schemas;

use App\Enums\CanalPromocaoDescontoEnum;
use App\Enums\ModoCupomEnum;
use App\Enums\ModoOutrasPromocoesEnum;
use App\Enums\ProdutoTipoEnum;
use App\Enums\TipoDescontoEnum;
use App\Models\Categoria;
use App\Models\OpcoesEntregas;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Leandrocfe\FilamentPtbrFormFields\Money;

class PromocaoDescontoPedidoForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Identificação')
                ->columns(2)
                ->columnSpanFull()
                ->schema([
                    TextInput::make('pdp_nome')
                        ->label('Nome')
                        ->placeholder('5% em qualquer pedido')
                        ->required()
                        ->maxLength(255),
                    TextInput::make('pdp_ordem')
                        ->label('Ordem')
                        ->helperText('Com duas promoções valendo ao mesmo tempo, fica a que der o maior desconto; a ordem só desempata.')
                        ->numeric()
                        ->default(0),
                    TextInput::make('pdp_descricao')
                        ->label('Descrição')
                        ->maxLength(255)
                        ->columnSpanFull(),
                    Toggle::make('pdp_ativa')
                        ->label('Ativa')
                        ->helperText('Desligue para encerrar a promoção imediatamente, sem apagá-la. Pedidos já feitos mantêm o desconto.')
                        ->default(true),
                ]),

            Section::make('Desconto')
                ->columns(2)
                ->columnSpanFull()
                ->schema([
                    ToggleButtons::make('pdp_tipo_desconto')
                        ->label('Tipo')
                        ->options([
                            TipoDescontoEnum::PERCENTUAL->value => 'Percentual (%)',
                            TipoDescontoEnum::VALOR_FIXO->value => 'Valor fixo (R$)',
                        ])
                        ->default(TipoDescontoEnum::PERCENTUAL->value)
                        ->inline()
                        ->live()
                        ->required(),
                    TextInput::make('pdp_valor_desconto')
                        ->label('Desconto')
                        ->numeric()
                        ->step(0.01)
                        ->minValue(0.01)
                        ->maxValue(fn (Get $get): ?float => self::ehPercentual($get) ? 100 : null)
                        ->prefix(fn (Get $get): ?string => self::ehPercentual($get) ? null : 'R$')
                        ->suffix(fn (Get $get): ?string => self::ehPercentual($get) ? '%' : null)
                        ->required(),
                    Money::make('pdp_valor_minimo_pedido')
                        ->label('Valor mínimo do pedido')
                        ->helperText('Em branco = qualquer valor. Soma de todos os itens, já com as outras promoções, sem a taxa de entrega.')
                        ->formatStateUsing(fn ($state): ?string => self::moedaOuNulo($state))
                        ->dehydrateStateUsing(fn ($state): ?float => self::valorOuNulo($state)),
                    Money::make('pdp_teto_desconto')
                        ->label('Desconto de até')
                        ->helperText('Em branco = sem teto. Ex.: 10% com teto de R$ 15,00.')
                        ->formatStateUsing(fn ($state): ?string => self::moedaOuNulo($state))
                        ->dehydrateStateUsing(fn ($state): ?float => self::valorOuNulo($state)),
                ]),

            Section::make('Vigência')
                ->columns(2)
                ->columnSpanFull()
                ->schema([
                    Toggle::make('pdp_recorrente')
                        ->label('Recorrente')
                        ->helperText('Em vez de uma janela única, repete em dias da semana fixos (ex.: toda terça e quinta, das 18h às 23h).')
                        ->live()
                        ->columnSpanFull(),

                    DateTimePicker::make('pdp_inicio')
                        ->label(fn (Get $get): string => $get('pdp_recorrente') ? 'A partir de' : 'Início')
                        ->seconds(false)
                        ->required(),
                    DateTimePicker::make('pdp_fim')
                        ->label('Fim')
                        ->seconds(false)
                        ->after('pdp_inicio')
                        ->required(fn (Get $get): bool => ! $get('pdp_recorrente'))
                        ->visible(fn (Get $get): bool => ! $get('pdp_recorrente')),

                    DatePicker::make('pdp_data_final_recorrencia')
                        ->label('Repetir até (opcional)')
                        ->helperText('Em branco = para sempre.')
                        ->visible(fn (Get $get): bool => (bool) $get('pdp_recorrente')),
                    CheckboxList::make('pdp_dias_semana')
                        ->label('Dias da semana')
                        ->helperText('Em branco = todos os dias.')
                        ->options([
                            0 => 'Domingo',
                            1 => 'Segunda',
                            2 => 'Terça',
                            3 => 'Quarta',
                            4 => 'Quinta',
                            5 => 'Sexta',
                            6 => 'Sábado',
                        ])
                        ->columns(4)
                        ->bulkToggleable()
                        ->visible(fn (Get $get): bool => (bool) $get('pdp_recorrente'))
                        ->columnSpanFull(),
                    TimePicker::make('pdp_hora_inicio')
                        ->label('Horário de início')
                        ->seconds(false)
                        ->visible(fn (Get $get): bool => (bool) $get('pdp_recorrente')),
                    TimePicker::make('pdp_hora_fim')
                        ->label('Horário de fim')
                        ->seconds(false)
                        ->helperText('Em branco nos dois = vale o dia inteiro.')
                        ->visible(fn (Get $get): bool => (bool) $get('pdp_recorrente')),
                ]),

            Section::make('Onde vale')
                ->description('O desconto entra sozinho, sem cupom, nos pontos marcados. Pedidos de app de delivery nunca recebem: o valor precisa bater com o que o app cobrou.')
                ->columnSpanFull()
                ->schema([
                    CheckboxList::make('pdp_canais')
                        ->label('Canais')
                        ->options(CanalPromocaoDescontoEnum::class)
                        ->default(array_map(fn (CanalPromocaoDescontoEnum $canal): string => $canal->value, CanalPromocaoDescontoEnum::cases()))
                        ->helperText('Mesa (garçom e QR): cada rodada é um pedido, então o valor mínimo e o teto valem por rodada.')
                        ->columns(2)
                        ->bulkToggleable()
                        ->required()
                        ->validationMessages(['required' => 'Marque ao menos um canal.']),
                    CheckboxList::make('pdp_opcoes_entrega')
                        ->label('Opções de entrega aceitas')
                        ->helperText('Em branco = todas. Com restrição, pedido sem opção de entrega (mesa, PDV) não recebe.')
                        ->options(fn (): array => OpcoesEntregas::whereNull('deleted_at')->pluck('opcaoentrega_nome', 'id')->all())
                        ->columns(3),
                    CheckboxList::make('opcoesPagamento')
                        ->relationship('opcoesPagamento', 'opcaopag_nome')
                        ->label('Formas de pagamento aceitas')
                        ->helperText('Em branco = todas. Com forma definida, não vale em mesa, em "paga no caixa" nem no fiado; no cardápio o cliente é avisado no checkout, no Atender Pedido o atendente confirma ao salvar e no PDV o desconto sai ao registrar uma forma não aceita.')
                        ->columns(3)
                        ->bulkToggleable(),
                ]),

            Section::make('Em quais produtos')
                ->description('Deixe os dois vazios para valer em todos os produtos. Com escolha, o desconto incide só nesses itens; o valor mínimo continua olhando o pedido inteiro.')
                ->columns(2)
                ->columnSpanFull()
                ->schema([
                    Select::make('categorias')
                        ->relationship('categorias', 'categoria_nome')
                        ->label('Categorias')
                        ->helperText('Inclui as subcategorias, e produto cadastrado depois entra sozinho.')
                        ->multiple()
                        ->searchable()
                        ->preload()
                        ->getOptionLabelFromRecordUsing(fn (Categoria $categoria): string => $categoria->pai
                            ? $categoria->pai->categoria_nome.' › '.$categoria->categoria_nome
                            : $categoria->categoria_nome),
                    Select::make('produtos')
                        ->relationship(
                            'produtos',
                            'produto_descricao',
                            modifyQueryUsing: fn ($query) => $query->whereIn('produto_tipo', [ProdutoTipoEnum::PRODUZIDO->value, ProdutoTipoEnum::REVENDA->value]),
                        )
                        ->label('Produtos')
                        ->multiple()
                        ->searchable()
                        ->preload(),
                ]),

            Section::make('Combinação')
                ->columns(2)
                ->columnSpanFull()
                ->schema([
                    Radio::make('pdp_modo_outras_promocoes')
                        ->label('Com outras promoções')
                        ->helperText('Relâmpago, combo, Promoção Adicional e preço promocional do produto.')
                        ->options(ModoOutrasPromocoesEnum::class)
                        ->default(ModoOutrasPromocoesEnum::ACUMULA)
                        ->required(),
                    Radio::make('pdp_modo_cupom')
                        ->label('Com cupom')
                        ->options(ModoCupomEnum::class)
                        ->default(ModoCupomEnum::SUBSTITUI)
                        ->required(),
                ]),

            Section::make('Anunciar no cardápio')
                ->description('Com anúncio, a promoção aparece no aviso ao abrir o cardápio e numa faixa no topo. Sem ele, o desconto continua entrando na sacola.')
                ->columns(2)
                ->columnSpanFull()
                ->collapsible()
                ->schema([
                    Toggle::make('pdp_anunciar_cardapio')
                        ->label('Anunciar no cardápio')
                        ->default(true)
                        ->columnSpanFull(),
                    FileUpload::make('pdp_imagem')
                        ->label('Imagem para computador')
                        ->helperText('1680 × 640 px (faixa larga, 21:8). JPG ou PNG, até 5MB.')
                        ->disk('public')
                        ->directory('promocoes_desconto_pedido')
                        ->visibility('public')
                        ->image()
                        ->imageEditor()
                        ->imageResizeMode('cover')
                        ->imageCropAspectRatio('21:8')
                        ->imageResizeTargetWidth(1680)
                        ->imageResizeTargetHeight(640)
                        ->maxSize(5120),
                    FileUpload::make('pdp_imagem_mobile')
                        ->label('Imagem para celular')
                        ->helperText('1080 × 1080 px (quadrada, 1:1). Sem ela, vale a de computador (e vice-versa).')
                        ->disk('public')
                        ->directory('promocoes_desconto_pedido')
                        ->visibility('public')
                        ->image()
                        ->imageEditor()
                        ->imageResizeMode('cover')
                        ->imageCropAspectRatio('1:1')
                        ->imageResizeTargetWidth(1080)
                        ->imageResizeTargetHeight(1080)
                        ->maxSize(5120),
                ]),
        ]);
    }

    private static function ehPercentual(Get $get): bool
    {
        $tipo = $get('pdp_tipo_desconto');

        return ($tipo instanceof TipoDescontoEnum ? $tipo->value : $tipo) !== TipoDescontoEnum::VALOR_FIXO->value;
    }

    /** Money opcional: null continua null (sem virar "0,00" e salvar 0). */
    private static function moedaOuNulo(mixed $state): ?string
    {
        return $state !== null && (float) $state > 0 ? number_format((float) $state, 2, ',', '.') : null;
    }

    private static function valorOuNulo(mixed $state): ?float
    {
        if ($state === null || $state === '') {
            return null;
        }

        $valor = is_numeric($state) ? (float) $state : (int) preg_replace('/\D/', '', (string) $state) / 100;

        return $valor > 0 ? round($valor, 2) : null;
    }
}

<?php

namespace App\Filament\Resources\CanaisIntegracao\RelationManagers;

use App\Enums\ProdutoTipoEnum;
use App\Models\CanalIntegracao;
use App\Models\CanalProduto;
use App\Models\Categoria;
use App\Models\Produto;
use App\Services\Integracao\Catalogo\CatalogoPublicado;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Leandrocfe\FilamentPtbrFormFields\Money;

/**
 * Produtos publicados no catálogo do canal, com o preço do canal. Toda
 * mudança de vínculo, preço ou ativo descarta o catálogo em cache
 * (CatalogoPublicado::esquecer) para o app ver na próxima consulta.
 */
class ProdutosRelationManager extends RelationManager
{
    protected static string $relationship = 'produtos';

    protected static ?string $title = 'Produtos';

    protected static ?string $modelLabel = 'produto do canal';

    protected static ?string $pluralModelLabel = 'produtos do canal';

    /** Só o que o cliente compra vai para o app; insumos e consumo interno ficam de fora. */
    private const TIPOS_VENDAVEIS = [
        ProdutoTipoEnum::PRODUZIDO,
        ProdutoTipoEnum::REVENDA,
    ];

    /** Mexer nos produtos do canal altera o canal: exige poder editá-lo (ações custom não passam pela policy sozinhas). */
    private function podeEditarCanal(): bool
    {
        return ! $this->canal()->trashed() && Gate::allows('update', $this->getOwnerRecord());
    }

    private function canal(): CanalIntegracao
    {
        /** @var CanalIntegracao */
        return $this->getOwnerRecord();
    }

    private function esquecerCatalogo(): void
    {
        app(CatalogoPublicado::class)->esquecer($this->canal());
    }

    /** Preço do cardápio + X%, em 2 casas. */
    public static function precoComAcrescimo(float|string|null $precoVenda, float|string|null $percentual): float
    {
        return round((float) $precoVenda * (1 + (float) $percentual / 100), 2);
    }

    /** Produtos vendáveis (não excluídos) que ainda não têm vínculo com este canal. */
    private function produtosSemVinculo(): Builder
    {
        return Produto::query()
            ->whereIn('produto_tipo', array_map(fn (ProdutoTipoEnum $tipo): string => $tipo->value, self::TIPOS_VENDAVEIS))
            ->whereDoesntHave('canaisIntegracao', fn (Builder $query): Builder => $query->where('canal_id', $this->canal()->getKey()));
    }

    /**
     * Produtos a adicionar, no formato "Calabresa — Pizza Grande (R$ 50,00)".
     *
     * @return array<int, string>
     */
    private function opcoesProdutosSemVinculo(): array
    {
        return $this->produtosSemVinculo()
            ->with('categoria:id,categoria_nome')
            ->orderBy('produto_descricao')
            ->get(['id', 'produto_descricao', 'produto_categoria_id', 'produto_preco_venda'])
            ->mapWithKeys(fn (Produto $produto): array => [
                $produto->id => sprintf(
                    '%s — %s (R$ %s)',
                    $produto->produto_descricao,
                    $produto->categoria?->categoria_nome ?? 'Sem categoria',
                    number_format((float) $produto->produto_preco_venda, 2, ',', '.'),
                ),
            ])
            ->all();
    }

    /**
     * Cria o vínculo (ativo) dos produtos informados que ainda não estão no canal.
     *
     * @param  list<int>  $produtoIds
     */
    private function vincular(array $produtoIds, float|string|null $percentual): int
    {
        $produtos = $this->produtosSemVinculo()->whereKey($produtoIds)->get(['id', 'produto_preco_venda']);

        // firstOrCreate: outro usuário pode ter vinculado o mesmo produto entre a
        // leitura acima e a gravação (unique canal_id + produto_id).
        return DB::transaction(fn (): int => $produtos
            ->filter(fn (Produto $produto): bool => $this->canal()->produtos()->firstOrCreate(
                ['produto_id' => $produto->id],
                ['preco' => self::precoComAcrescimo($produto->produto_preco_venda, $percentual), 'ativo' => true],
            )->wasRecentlyCreated)
            ->count());
    }

    private static function campoPercentual(): TextInput
    {
        return TextInput::make('percentual')
            ->label('Preço = cardápio +')
            ->numeric()
            ->minValue(-99.99)
            ->maxValue(999.99)
            ->step(0.01)
            ->default(0)
            ->suffix('%')
            ->required()
            ->helperText('0 = mesmo preço do cardápio. Arredondado em 2 casas.');
    }

    /** Variação do preço do canal sobre o do cardápio, ex.: "+10,0%". */
    private static function diferencaPercentual(CanalProduto $vinculo): ?float
    {
        $precoCardapio = (float) $vinculo->produto?->produto_preco_venda;

        if ($precoCardapio <= 0) {
            return null;
        }

        return round(((float) $vinculo->preco / $precoCardapio - 1) * 100, 1);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Money::make('preco')
                ->label('Preço no canal')
                ->required()
                ->minValue(0.01),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->inverseRelationship('canal')
            ->recordTitle(fn (CanalProduto $record): string => (string) $record->produto?->produto_descricao)
            // Vínculo de produto excluído não vai para o catálogo: fica fora da lista também.
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereHas('produto')->with('produto.categoria'))
            ->defaultSort('produto.produto_descricao')
            ->emptyStateHeading('Nenhum produto no canal')
            ->emptyStateDescription('Adicione produtos ou habilite uma categoria inteira para publicar no app.')
            ->emptyStateIcon('heroicon-o-cube')
            ->columns([
                TextColumn::make('produto.produto_descricao')
                    ->label('Produto')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('produto.categoria.categoria_nome')
                    ->label('Categoria')
                    ->badge()
                    ->color('gray'),

                TextColumn::make('produto.produto_preco_venda')
                    ->label('Preço do cardápio')
                    ->money('BRL'),

                TextColumn::make('preco')
                    ->label('Preço do canal')
                    ->money('BRL')
                    ->weight('bold')
                    ->sortable(),

                TextColumn::make('diferenca')
                    ->label('Diferença')
                    ->state(fn (CanalProduto $record): ?float => self::diferencaPercentual($record))
                    ->formatStateUsing(fn (float $state): string => ($state > 0 ? '+' : '').number_format($state, 1, ',', '.').'%')
                    ->placeholder('—')
                    ->badge()
                    ->color(fn (?float $state): string => match (true) {
                        $state === null, $state == 0 => 'gray',
                        $state > 0 => 'info',
                        default => 'warning',
                    }),

                ToggleColumn::make('ativo')
                    ->label('Ativo')
                    ->disabled(fn (): bool => ! $this->podeEditarCanal())
                    ->afterStateUpdated(fn (): mixed => $this->esquecerCatalogo()),
            ])
            ->deferFilters(false)
            ->filters([
                SelectFilter::make('categoria')
                    ->label('Categoria')
                    ->modifyFormFieldUsing(fn (Select $select): Select => $select->helperText('Inclui as subcategorias.'))
                    ->multiple()
                    ->searchable()
                    // Só as categorias dos produtos do canal (e as mães delas).
                    ->options(fn (): array => Categoria::opcoesComAncestrais(
                        Produto::query()
                            ->whereHas('canaisIntegracao', fn (Builder $query): Builder => $query->where('canal_id', $this->canal()->getKey()))
                            ->distinct()
                            ->pluck('produto_categoria_id')
                            ->all(),
                    ))
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        filled($data['values'] ?? null),
                        fn (Builder $q): Builder => $q->whereHas('produto', fn (Builder $produto): Builder => $produto
                            ->whereIn('produto_categoria_id', Categoria::idsComSubcategorias($data['values']))),
                    )),

                TernaryFilter::make('ativo')
                    ->label('Ativo no canal')
                    ->trueLabel('Só os ativos')
                    ->falseLabel('Só os inativos'),
            ])
            ->headerActions([
                Action::make('adicionarProdutos')
                    ->label('Adicionar produtos')
                    ->icon(Heroicon::OutlinedPlus)
                    ->modalHeading('Adicionar produtos ao canal')
                    ->modalSubmitActionLabel('Adicionar')
                    ->authorize(fn (): bool => $this->podeEditarCanal())
                    ->schema([
                        Select::make('produtos')
                            ->label('Produtos')
                            ->multiple()
                            ->searchable()
                            ->options(fn (): array => $this->opcoesProdutosSemVinculo())
                            ->required()
                            ->helperText('Só aparecem os produtos que ainda não estão no canal.'),
                        self::campoPercentual(),
                    ])
                    ->action(function (array $data): void {
                        $criados = $this->vincular(array_map('intval', (array) $data['produtos']), $data['percentual']);
                        $this->esquecerCatalogo();

                        Notification::make()->success()->title("{$criados} produto(s) adicionado(s) ao canal")->send();
                    }),

                Action::make('habilitarCategoria')
                    ->label('Habilitar categoria inteira')
                    ->icon(Heroicon::OutlinedSquares2x2)
                    ->color('gray')
                    ->modalHeading('Habilitar categoria inteira')
                    ->modalSubmitActionLabel('Habilitar')
                    ->modalDescription('Adiciona ao canal os produtos da categoria (e das subcategorias) que ainda não estão nele e reativa os que estão desativados. Preço dos já vinculados não muda.')
                    ->authorize(fn (): bool => $this->podeEditarCanal())
                    ->schema([
                        Select::make('categoria_id')
                            ->label('Categoria')
                            ->options(fn (): array => Categoria::query()->orderBy('categoria_nome')->pluck('categoria_nome', 'id')->all())
                            ->searchable()
                            ->required(),
                        self::campoPercentual()
                            ->helperText('Vale para os produtos novos no canal. 0 = mesmo preço do cardápio.'),
                    ])
                    ->action(function (array $data): void {
                        $categoriaIds = Categoria::idsComSubcategorias([(int) $data['categoria_id']]);

                        $novos = $this->vincular(
                            $this->produtosSemVinculo()->whereIn('produto_categoria_id', $categoriaIds)->pluck('id')->all(),
                            $data['percentual'],
                        );

                        $reativados = $this->canal()->produtos()
                            ->where('ativo', false)
                            ->whereHas('produto', fn (Builder $query): Builder => $query->whereIn('produto_categoria_id', $categoriaIds))
                            ->update(['ativo' => true]);

                        $this->esquecerCatalogo();

                        Notification::make()
                            ->success()
                            ->title('Categoria habilitada no canal')
                            ->body("{$novos} produto(s) adicionado(s), {$reativados} reativado(s).")
                            ->send();
                    }),
            ])
            ->recordActions([
                EditAction::make()
                    ->label('Editar preço')
                    ->modalHeading(fn (CanalProduto $record): string => "Preço de {$record->produto?->produto_descricao} no canal")
                    ->authorize(fn (): bool => $this->podeEditarCanal())
                    ->after(fn (): mixed => $this->esquecerCatalogo()),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('copiarPrecoCardapio')
                        ->label('Copiar preço do cardápio + X%')
                        ->icon(Heroicon::OutlinedCurrencyDollar)
                        ->modalSubmitActionLabel('Aplicar')
                        ->authorize(fn (): bool => $this->podeEditarCanal())
                        ->schema([self::campoPercentual()])
                        ->action(function (Collection $records, array $data): void {
                            $records->loadMissing('produto');

                            foreach ($records as $vinculo) {
                                $vinculo->update(['preco' => self::precoComAcrescimo($vinculo->produto?->produto_preco_venda, $data['percentual'])]);
                            }

                            $this->esquecerCatalogo();
                            Notification::make()->success()->title("Preço atualizado em {$records->count()} produto(s)")->send();
                        })
                        ->deselectRecordsAfterCompletion(),

                    BulkAction::make('ativar')
                        ->label('Ativar')
                        ->icon(Heroicon::OutlinedCheckCircle)
                        ->authorize(fn (): bool => $this->podeEditarCanal())
                        ->action(function (Collection $records): void {
                            CanalProduto::query()->whereKey($records->modelKeys())->update(['ativo' => true]);
                            $this->esquecerCatalogo();
                        })
                        ->deselectRecordsAfterCompletion(),

                    BulkAction::make('desativar')
                        ->label('Desativar')
                        ->icon(Heroicon::OutlinedNoSymbol)
                        ->color('warning')
                        ->authorize(fn (): bool => $this->podeEditarCanal())
                        ->action(function (Collection $records): void {
                            CanalProduto::query()->whereKey($records->modelKeys())->update(['ativo' => false]);
                            $this->esquecerCatalogo();
                        })
                        ->deselectRecordsAfterCompletion(),

                    DeleteBulkAction::make()
                        ->label('Remover do canal')
                        ->modalHeading('Remover produtos do canal')
                        ->modalDescription('Os produtos saem do catálogo do app. Para voltar, adicione de novo (com novo preço).')
                        ->authorize(fn (): bool => $this->podeEditarCanal())
                        ->after(fn (): mixed => $this->esquecerCatalogo()),
                ]),
            ]);
    }
}

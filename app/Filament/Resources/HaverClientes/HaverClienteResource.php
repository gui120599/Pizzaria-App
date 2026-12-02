<?php

namespace App\Filament\Resources\HaverClientes;

use App\Enums\TipoMovimentoHaverEnum;
use App\Filament\Resources\HaverClientes\Pages\ListHaverClientes;
use App\Filament\Resources\HaverClientes\Widgets\HaverClientesStats;
use App\Models\ClienteHaverMovimento;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Relatório do EM HAVER (crédito pré-pago dos clientes): todos os movimentos,
 * só leitura. Ajuste e estorno ficam na aba "Em haver" do cliente.
 */
class HaverClienteResource extends Resource
{
    protected static ?string $model = ClienteHaverMovimento::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWallet;

    protected static ?string $navigationLabel = 'Haver de clientes';

    protected static ?string $modelLabel = 'movimento em haver';

    protected static ?string $pluralModelLabel = 'Haver de clientes';

    protected static ?string $slug = 'haver-clientes';

    protected static UnitEnum|string|null $navigationGroup = 'Comercial';

    protected static ?int $navigationSort = 31;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['cliente', 'usuario', 'opcaoPagamento']))
            ->defaultSort('id', 'desc')
            ->emptyStateHeading('Nenhum movimento em haver')
            ->columns([
                TextColumn::make('created_at')->label('Data')->dateTime('d/m/Y H:i')->sortable(),
                TextColumn::make('cliente.cliente_nome')->label('Cliente')->searchable()
                    ->url(fn (ClienteHaverMovimento $record): string => route('filament.admin.resources.clientes.edit', $record->chm_cliente_id)),
                TextColumn::make('chm_tipo')->label('Tipo')->badge(),
                TextColumn::make('chm_valor')->label('Valor')->money('BRL')->weight('bold')
                    ->color(fn ($state): string => (float) $state < 0 ? 'danger' : 'success'),
                TextColumn::make('chm_venda_id')->label('Venda')->prefix('#')->placeholder('—')->searchable(),
                TextColumn::make('chm_pagamento_venda_id')->label('Pagamento')->prefix('#')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('chm_sessao_caixa_id')->label('Sessão de caixa')->prefix('#')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('chm_lancamento_id')->label('Título')->prefix('#')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('chm_observacao')->label('Observação')->placeholder('—')->wrap(),
                TextColumn::make('usuario.name')->label('Por')->placeholder('Sistema'),
            ])
            ->filters([
                Filter::make('periodo')
                    ->schema([
                        DatePicker::make('de')->label('De'),
                        DatePicker::make('ate')->label('Até'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['de'] ?? null, fn (Builder $q, $de) => $q->whereDate('created_at', '>=', $de))
                        ->when($data['ate'] ?? null, fn (Builder $q, $ate) => $q->whereDate('created_at', '<=', $ate))),
                SelectFilter::make('chm_cliente_id')
                    ->label('Cliente')
                    ->relationship('cliente', 'cliente_nome')
                    ->searchable(),
                SelectFilter::make('chm_tipo')
                    ->label('Tipo')
                    ->options(TipoMovimentoHaverEnum::class)
                    ->multiple(),
                SelectFilter::make('chm_user_id')
                    ->label('Usuário')
                    ->relationship('usuario', 'name')
                    ->searchable()
                    ->preload(),
            ]);
    }

    public static function getWidgets(): array
    {
        return [HaverClientesStats::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListHaverClientes::route('/'),
        ];
    }
}

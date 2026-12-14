<?php

namespace App\Filament\Resources\PromocoesDescontoPedido\Tables;

use App\Enums\CanalPromocaoDescontoEnum;
use App\Models\PromocaoDescontoPedido;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class PromocoesDescontoPedidoTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('pdp_nome')
                    ->label('Promoção')
                    ->description(fn (PromocaoDescontoPedido $record): ?string => $record->restringeProdutos() ? 'Produtos selecionados' : 'Todos os produtos')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('desconto')
                    ->label('Desconto')
                    ->state(fn (PromocaoDescontoPedido $record): string => $record->textoDesconto())
                    ->description(fn (PromocaoDescontoPedido $record): ?string => implode(' · ', array_filter([
                        $record->pdp_valor_minimo_pedido ? 'mín. R$ '.number_format((float) $record->pdp_valor_minimo_pedido, 2, ',', '.') : null,
                        $record->pdp_teto_desconto ? 'até R$ '.number_format((float) $record->pdp_teto_desconto, 2, ',', '.') : null,
                    ])) ?: null)
                    ->badge()
                    ->color('success'),

                // Derivado de pdp_ativa + vigência; não há coluna no banco.
                TextColumn::make('status')
                    ->label('Status')
                    ->state(fn (PromocaoDescontoPedido $record) => $record->status())
                    ->badge(),

                TextColumn::make('vigencia')
                    ->label('Vigência')
                    ->state(fn (PromocaoDescontoPedido $record): string => $record->textoVigencia())
                    ->wrap(),

                TextColumn::make('pdp_canais')
                    ->label('Onde vale')
                    ->state(fn (PromocaoDescontoPedido $record): array => collect((array) $record->pdp_canais)
                        ->map(fn (string $canal): ?string => CanalPromocaoDescontoEnum::tryFrom($canal)?->getLabel())
                        ->filter()
                        ->values()
                        ->all())
                    ->badge()
                    ->color('gray')
                    ->wrap(),

                ToggleColumn::make('pdp_ativa')
                    ->label('Ativa'),
            ])
            ->filters([
                Filter::make('vigentes')
                    ->label('Somente vigentes')
                    ->query(fn (Builder $query) => $query->vigente()),
                TrashedFilter::make(),
            ])
            ->defaultSort('pdp_inicio', 'desc')
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
                RestoreAction::make(),
                ForceDeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                    RestoreBulkAction::make(),
                    ForceDeleteBulkAction::make(),
                ]),
            ]);
    }
}

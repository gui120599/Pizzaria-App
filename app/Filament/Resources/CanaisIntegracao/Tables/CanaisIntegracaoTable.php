<?php

namespace App\Filament\Resources\CanaisIntegracao\Tables;

use App\Enums\ConectorCanalEnum;
use App\Filament\Resources\CanaisIntegracao\Support\GerarTokenCanalAction;
use App\Models\CanalIntegracao;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class CanaisIntegracaoTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('nome')
            ->columns([
                TextColumn::make('nome')
                    ->label('Nome')
                    ->searchable()
                    ->sortable()
                    ->weight('bold')
                    ->description(fn (CanalIntegracao $record): string => $record->slug),

                TextColumn::make('conector')
                    ->label('Formato')
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn (ConectorCanalEnum $state): string => $state->label()),

                IconColumn::make('ativo')
                    ->label('Ativo')
                    ->boolean(),

                IconColumn::make('modo_teste')
                    ->label('Modo teste')
                    ->boolean()
                    ->trueColor('warning')
                    ->falseColor('gray'),

                TextColumn::make('produtos_count')
                    ->label('Produtos habilitados')
                    ->counts(['produtos' => fn (Builder $query): Builder => $query->where('ativo', true)])
                    ->badge()
                    ->color('gray')
                    ->sortable(),

                TextColumn::make('ultimo_acesso_em')
                    ->label('Último acesso')
                    ->since()
                    ->placeholder('Nunca')
                    ->description(fn (CanalIntegracao $record): ?string => $record->ultimo_ip)
                    ->sortable(),

                TextColumn::make('token_gerado_em')
                    ->label('Token gerado em')
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('Sem token')
                    ->sortable(),
            ])
            ->deferFilters(false)
            ->filters([
                TrashedFilter::make(),
            ])
            ->recordActions([
                GerarTokenCanalAction::make(),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                    ForceDeleteBulkAction::make()
                        ->before(function (ForceDeleteBulkAction $action, Collection $records): void {
                            $comPedidosReais = $records->filter(fn (CanalIntegracao $canal): bool => $canal->temPedidosReais());

                            if ($comPedidosReais->isNotEmpty()) {
                                Notification::make()
                                    ->danger()
                                    ->title('Nenhum canal foi apagado definitivamente')
                                    ->body('Têm pedidos reais e não podem ser apagados definitivamente: '.$comPedidosReais->pluck('nome')->join(', ').'.')
                                    ->send();
                                $action->cancel();
                            }
                        }),
                    RestoreBulkAction::make(),
                ]),
            ]);
    }
}

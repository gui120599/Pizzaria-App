<?php

namespace App\Filament\Resources\RepassesApps\Tables;

use App\Enums\ModoRepasseApp;
use App\Enums\StatusRepasseApp;
use App\Filament\Resources\RepassesApps\Support\ExtratoDoRepasse;
use App\Models\CanalIntegracao;
use App\Models\IntegracaoRepasse;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class IntegracaoRepassesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('data_credito', 'desc')
            ->columns([
                TextColumn::make('canal.nome')
                    ->label('Canal')
                    ->searchable(),

                TextColumn::make('periodo')
                    ->label('Período')
                    ->state(fn (IntegracaoRepasse $record): string => self::periodo($record)),

                TextColumn::make('data_credito')
                    ->label('Crédito')
                    ->date('d/m/Y')
                    ->placeholder('—')
                    ->sortable(),

                TextColumn::make('valor_bruto_informado')
                    ->label('Bruto')
                    ->money('BRL')
                    ->placeholder('—')
                    ->alignEnd(),

                TextColumn::make('comissao_e_taxas')
                    ->label('Comissão + taxas')
                    ->state(fn (IntegracaoRepasse $record): float => round((float) $record->valor_comissao + (float) $record->valor_taxas, 2))
                    ->money('BRL')
                    ->alignEnd(),

                TextColumn::make('valor_liquido')
                    ->label('Líquido')
                    ->money('BRL')
                    ->alignEnd()
                    ->sortable(),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (StatusRepasseApp $state): string => $state->cor())
                    ->formatStateUsing(fn (StatusRepasseApp $state): string => $state->label()),

                TextColumn::make('modo')
                    ->label('Modo')
                    ->formatStateUsing(fn (ModoRepasseApp $state): string => $state->label())
                    ->toggleable(),

                TextColumn::make('confirmadoPor.name_first')
                    ->label('Confirmado por')
                    ->placeholder('—')
                    ->toggleable(),
            ])
            ->deferFilters(false)
            ->filters([
                SelectFilter::make('canal_id')
                    ->label('Canal')
                    ->options(fn (): array => CanalIntegracao::query()->deProducao()->orderBy('nome')->pluck('nome', 'id')->all()),

                SelectFilter::make('status')
                    ->label('Status')
                    ->options(collect(StatusRepasseApp::cases())
                        ->mapWithKeys(fn (StatusRepasseApp $status): array => [$status->value => $status->label()])
                        ->all()),

                Filter::make('periodo')
                    ->schema([
                        DatePicker::make('de')->label('Período de'),
                        DatePicker::make('ate')->label('Até'),
                    ])
                    ->columns(2)
                    ->query(fn (Builder $query, array $data): Builder => self::filtrarPeriodo($query, $data['de'] ?? null, $data['ate'] ?? null))
                    ->indicateUsing(fn (array $data): array => array_values(array_filter([
                        ($data['de'] ?? null) ? 'Período de '.Carbon::parse($data['de'])->format('d/m/Y') : null,
                        ($data['ate'] ?? null) ? 'Até '.Carbon::parse($data['ate'])->format('d/m/Y') : null,
                    ]))),
            ])
            ->recordActions([
                ViewAction::make(),
                DeleteAction::make()
                    ->visible(fn (IntegracaoRepasse $record): bool => $record->ehRascunho())
                    ->after(ExtratoDoRepasse::apagarArquivo(...)),
            ]);
    }

    /**
     * Repasses cujo período cruza o intervalo do filtro (um repasse de 07 a
     * 13/12 aparece filtrando de 10 a 20/12).
     *
     * @param  Builder<IntegracaoRepasse>  $query
     * @return Builder<IntegracaoRepasse>
     */
    public static function filtrarPeriodo(Builder $query, ?string $de, ?string $ate): Builder
    {
        return $query
            ->when($de, fn (Builder $q, string $de): Builder => $q->whereDate('periodo_fim', '>=', Carbon::parse($de)->toDateString()))
            ->when($ate, fn (Builder $q, string $ate): Builder => $q->whereDate('periodo_inicio', '<=', Carbon::parse($ate)->toDateString()));
    }

    public static function periodo(IntegracaoRepasse $repasse): string
    {
        return $repasse->periodo_inicio->format('d/m').' a '.$repasse->periodo_fim->format('d/m/Y');
    }
}

<?php

namespace App\Filament\Resources\MensagensIntegracao\Tables;

use App\Enums\DirecaoMensagemEnum;
use App\Enums\EventoIntegracaoEnum;
use App\Enums\StatusMensagemEnum;
use App\Filament\Resources\MensagensIntegracao\Schemas\IntegracaoMensagemInfolist;
use App\Filament\Resources\MensagensIntegracao\Support\ReenviarMensagemAction;
use App\Models\IntegracaoMensagem;
use App\Services\Integracao\RegistroMensagensService;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class MensagensIntegracaoTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')
                    ->label('Data')
                    ->dateTime('d/m/Y H:i:s')
                    ->sortable(),

                TextColumn::make('canal.nome')
                    ->label('Canal')
                    ->placeholder('Sem canal'),

                TextColumn::make('direcao')
                    ->label('Direção')
                    ->badge()
                    ->color(fn (DirecaoMensagemEnum $state): string => $state === DirecaoMensagemEnum::SAIDA ? 'info' : 'gray')
                    ->formatStateUsing(fn (DirecaoMensagemEnum $state): string => $state->label()),

                TextColumn::make('tipo')
                    ->label('Tipo')
                    ->formatStateUsing(fn (string $state): string => IntegracaoMensagemInfolist::tipo($state))
                    ->tooltip(fn (IntegracaoMensagem $record): string => $record->tipo),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (StatusMensagemEnum $state): string => $state->cor())
                    ->formatStateUsing(fn (StatusMensagemEnum $state): string => $state->label()),

                TextColumn::make('http_status')
                    ->label('HTTP')
                    ->placeholder('—'),

                TextColumn::make('tentativas')
                    ->label('Tentativas')
                    ->alignCenter(),

                TextColumn::make('proxima_tentativa_em')
                    ->label('Próxima tentativa')
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—'),

                TextColumn::make('pedido_id')
                    ->label('Pedido')
                    ->formatStateUsing(fn (int $state): string => "#{$state}")
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->deferFilters(false)
            ->filters([
                SelectFilter::make('canal_id')
                    ->label('Canal')
                    ->relationship('canal', 'nome')
                    ->preload(),

                SelectFilter::make('direcao')
                    ->label('Direção')
                    ->options(self::opcoes(DirecaoMensagemEnum::cases())),

                SelectFilter::make('status')
                    ->label('Status')
                    ->options(self::opcoes(StatusMensagemEnum::cases()))
                    ->multiple(),

                SelectFilter::make('tipo')
                    ->label('Tipo')
                    ->options(self::opcoesDeTipo())
                    ->searchable(),

                Filter::make('periodo')
                    ->schema([
                        DatePicker::make('de')->label('De'),
                        DatePicker::make('ate')->label('Até'),
                    ])
                    ->columns(2)
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['de'] ?? null, fn (Builder $q, string $de): Builder => $q->where('created_at', '>=', Carbon::parse($de)->startOfDay()))
                        ->when($data['ate'] ?? null, fn (Builder $q, string $ate): Builder => $q->where('created_at', '<', Carbon::parse($ate)->addDay()->startOfDay())))
                    ->indicateUsing(fn (array $data): array => array_values(array_filter([
                        ($data['de'] ?? null) ? 'De '.Carbon::parse($data['de'])->format('d/m/Y') : null,
                        ($data['ate'] ?? null) ? 'Até '.Carbon::parse($data['ate'])->format('d/m/Y') : null,
                    ]))),
            ])
            ->recordActions([
                ViewAction::make(),
                ReenviarMensagemAction::make(),
            ])
            ->toolbarActions([
                ReenviarMensagemAction::falhasEmLote(),
            ]);
    }

    /**
     * @param  list<DirecaoMensagemEnum|StatusMensagemEnum>  $casos
     * @return array<string, string>
     */
    private static function opcoes(array $casos): array
    {
        return collect($casos)
            ->mapWithKeys(fn (DirecaoMensagemEnum|StatusMensagemEnum $caso): array => [$caso->value => $caso->label()])
            ->all();
    }

    /**
     * Eventos de saída (EventoIntegracaoEnum) e tipos de entrada (rotas da API
     * de parceiros), agrupados. Não consulta a tabela.
     *
     * @return array<string, array<string, string>>
     */
    private static function opcoesDeTipo(): array
    {
        return [
            'Saída (avisos ao app)' => collect(EventoIntegracaoEnum::cases())
                ->mapWithKeys(fn (EventoIntegracaoEnum $evento): array => [$evento->value => $evento->label()])
                ->all(),
            'Entrada (requisições do app)' => collect(RegistroMensagensService::tiposDeEntrada())
                ->mapWithKeys(fn (string $tipo): array => [$tipo => $tipo])
                ->all(),
        ];
    }
}

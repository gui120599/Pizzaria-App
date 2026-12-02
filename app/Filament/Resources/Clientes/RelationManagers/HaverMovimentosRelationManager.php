<?php

namespace App\Filament\Resources\Clientes\RelationManagers;

use App\Exceptions\HaverClienteException;
use App\Models\Cliente;
use App\Models\ClienteHaverMovimento;
use App\Services\HaverClienteService;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * Extrato do crédito EM HAVER do cliente (append-only), com ajuste manual e
 * estorno de crédito. O adiantamento é recebido no PDV, onde o dinheiro entra
 * na sessão de caixa.
 */
class HaverMovimentosRelationManager extends RelationManager
{
    protected static string $relationship = 'haverMovimentos';

    protected static ?string $title = 'Em haver';

    protected static ?string $modelLabel = 'movimento';

    protected static ?string $pluralModelLabel = 'movimentos';

    public function table(Table $table): Table
    {
        return $table
            ->heading(fn (): string => 'Saldo em haver: R$ '.number_format($this->saldo(), 2, ',', '.'))
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['usuario', 'estornadoPor']))
            ->defaultSort('id', 'desc')
            ->emptyStateHeading('Nenhum movimento em haver')
            ->emptyStateIcon('heroicon-o-wallet')
            ->columns([
                TextColumn::make('created_at')->label('Data')->dateTime('d/m/Y H:i')->sortable(),
                TextColumn::make('chm_tipo')->label('Tipo')->badge(),
                TextColumn::make('chm_valor')->label('Valor')->money('BRL')->weight('bold')
                    ->color(fn ($state): string => (float) $state < 0 ? 'danger' : 'success'),
                TextColumn::make('chm_venda_id')->label('Venda')->prefix('#')->placeholder('—'),
                TextColumn::make('chm_observacao')->label('Observação')->placeholder('—')->wrap(),
                TextColumn::make('usuario.name')->label('Por')->placeholder('Sistema'),
            ])
            ->headerActions([
                $this->ajustarAction(),
            ])
            ->recordActions([
                $this->estornarCreditoAction(),
            ])
            ->paginated([10, 25, 50]);
    }

    private function ajustarAction(): Action
    {
        return Action::make('ajustarHaver')
            ->label('Ajustar')
            ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
            ->color('gray')
            ->authorize(fn (): bool => (bool) Auth::user()?->can(HaverClienteService::PERMISSAO_AJUSTAR))
            ->modalHeading('Ajuste manual do haver')
            ->schema([
                TextInput::make('valor')
                    ->label('Valor do ajuste')
                    ->numeric()
                    ->prefix('R$')
                    ->required()
                    ->helperText('Positivo credita, negativo debita. O saldo nunca fica negativo.'),
                Textarea::make('motivo')
                    ->label('Motivo')
                    ->required()
                    ->minLength(5)
                    ->maxLength(500),
            ])
            ->action(function (array $data, HaverClienteService $service): void {
                try {
                    $service->ajustar($this->cliente(), (float) $data['valor'], $data['motivo'], Auth::user());
                } catch (HaverClienteException $e) {
                    Notification::make()->title('Ajuste não realizado')->body($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title('Ajuste registrado')->success()->send();
            });
    }

    private function estornarCreditoAction(): Action
    {
        return Action::make('estornarCredito')
            ->label('Estornar')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('danger')
            ->visible(fn (ClienteHaverMovimento $record): bool => $record->chm_tipo->ehCredito() && $record->estornadoPor === null)
            ->authorize(fn (): bool => (bool) Auth::user()?->can(HaverClienteService::PERMISSAO_ESTORNAR))
            ->requiresConfirmation()
            ->modalHeading('Estornar crédito em haver')
            ->modalDescription('Tira este crédito do saldo do cliente. Só é possível se o cliente ainda tiver o valor em haver. Adiantamento estornado não devolve o dinheiro sozinho: faça a devolução pelo caixa.')
            ->schema([
                Textarea::make('motivo')
                    ->label('Motivo')
                    ->required()
                    ->minLength(5)
                    ->maxLength(500),
            ])
            ->action(function (ClienteHaverMovimento $record, array $data, HaverClienteService $service): void {
                try {
                    $service->estornarCredito($record, $data['motivo'], Auth::user());
                } catch (HaverClienteException $e) {
                    Notification::make()->title('Estorno não realizado')->body($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title('Crédito estornado')->success()->send();
            });
    }

    private function cliente(): Cliente
    {
        /** @var Cliente */
        return $this->getOwnerRecord();
    }

    private function saldo(): float
    {
        return app(HaverClienteService::class)->saldo($this->cliente());
    }
}

<?php

namespace App\Filament\Resources\PontoPeriodos\Pages;

use App\Enums\Ponto\StatusPeriodo;
use App\Exceptions\PontoException;
use App\Filament\Pages\EspelhoPonto;
use App\Filament\Resources\PontoPeriodos\PontoPeriodoResource;
use App\Services\Ponto\FechamentoPeriodoService;
use App\Services\Ponto\PeriodosPonto;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;

class EditPontoPeriodo extends EditRecord
{
    protected static string $resource = PontoPeriodoResource::class;

    public function getTitle(): string
    {
        return "Período {$this->record->rotulo()}";
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('espelho')
                ->label('Espelho')
                ->icon(Heroicon::OutlinedTableCells)
                ->color('gray')
                ->url(fn (): string => EspelhoPonto::getUrl(['periodo' => $this->record->id])),
            Action::make('iniciarFechamento')
                ->label('Iniciar fechamento')
                ->icon(Heroicon::OutlinedLockClosed)
                ->color('primary')
                ->visible(fn (): bool => $this->record->status === StatusPeriodo::Aberto)
                ->requiresConfirmation()
                ->modalDescription('Apura todos os dias, trava marcações e ajustes do período e gera os repasses em rascunho. Dia com marcação faltante bloqueia.')
                ->action(function (FechamentoPeriodoService $fechamento, Action $action): void {
                    try {
                        $resultado = $fechamento->iniciarFechamento($this->record, auth()->user());
                    } catch (PontoException $e) {
                        Notification::make()->title('Fechamento bloqueado')->body($e->getMessage())->danger()->persistent()->send();
                        $action->halt();
                    }

                    Notification::make()
                        ->title($resultado['repasses']->count().' repasse(s) em rascunho')
                        ->body($resultado['avisos'] === [] ? null : "Confira:\n".implode("\n", array_slice($resultado['avisos'], 0, 15)))
                        ->success()
                        ->persistent($resultado['avisos'] !== [])
                        ->send();
                    $this->refreshFormData(['status']);
                }),
            Action::make('reabrir')
                ->label('Reabrir')
                ->icon(Heroicon::OutlinedLockOpen)
                ->color('warning')
                ->visible(fn (): bool => $this->record->status === StatusPeriodo::EmConferencia)
                ->requiresConfirmation()
                ->modalDescription('Volta a aceitar marcações e correções. Os rascunhos são recalculados no próximo fechamento.')
                ->action(function (FechamentoPeriodoService $fechamento, Action $action): void {
                    try {
                        $fechamento->reabrir($this->record, auth()->user());
                    } catch (PontoException $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                        $action->halt();
                    }

                    Notification::make()->title('Período reaberto')->success()->send();
                    $this->refreshFormData(['status']);
                }),
            Action::make('excluir')
                ->label('Excluir período')
                ->icon(Heroicon::OutlinedTrash)
                ->color('danger')
                ->authorize('delete', $this->record)
                ->modalHeading(fn (): string => "Excluir o período {$this->record->rotulo()}?")
                ->modalDescription('Só período aberto e sem repasses. Batidas reais nunca são apagadas. Se abrir de novo um período com as mesmas datas, este volta.')
                ->modalSubmitActionLabel('Excluir')
                ->schema([
                    Toggle::make('desfazer_correcoes')->label('Desfazer também as correções do gestor nos dias do período')
                        ->helperText('Lançamentos pela escala, dias completos, inclusões e abonos ficam no histórico como desfeitos.')
                        ->default(true)->live(),
                    Textarea::make('justificativa')->label('Justificativa')->rows(2)->minLength(10)
                        ->required(fn (Get $get): bool => (bool) $get('desfazer_correcoes'))
                        ->visible(fn (Get $get): bool => (bool) $get('desfazer_correcoes')),
                ])
                ->action(function (array $data, PeriodosPonto $periodos, Action $action): void {
                    try {
                        $desfeitos = $periodos->excluir($this->record, auth()->user(), (bool) ($data['desfazer_correcoes'] ?? false), (string) ($data['justificativa'] ?? ''));
                    } catch (PontoException $e) {
                        Notification::make()->title('Período não excluído')->body($e->getMessage())->danger()->persistent()->send();
                        $action->halt();
                    }

                    Notification::make()
                        ->title('Período excluído')
                        ->body($desfeitos === [] ? null : collect($desfeitos)->map(fn (array $dias, string $nome): string => "{$nome}: correções desfeitas em ".count($dias).' dia(s)')->implode("\n"))
                        ->success()
                        ->send();

                    $this->redirect(PontoPeriodoResource::getUrl('index'));
                }),
            Action::make('aprovarConferidos')
                ->label('Aprovar repasses conferidos')
                ->icon(Heroicon::OutlinedCheckBadge)
                ->color('success')
                ->visible(fn (): bool => $this->record->status === StatusPeriodo::EmConferencia && (auth()->user()?->can('aprovar:repasse') ?? false))
                ->requiresConfirmation()
                ->modalDescription('Aprova todos os rascunhos: CLT só se o holerite estiver conferido; líquido negativo fica para tratar.')
                ->action(function (FechamentoPeriodoService $fechamento): void {
                    $resultado = $fechamento->aprovarConferidos($this->record, auth()->user());

                    Notification::make()
                        ->title("{$resultado['aprovados']} repasse(s) aprovado(s)")
                        ->body($resultado['recusados'] === [] ? null : implode("\n", $resultado['recusados']))
                        ->color($resultado['recusados'] === [] ? 'success' : 'warning')
                        ->persistent($resultado['recusados'] !== [])
                        ->send();
                    $this->refreshFormData(['status']);
                }),
        ];
    }
}

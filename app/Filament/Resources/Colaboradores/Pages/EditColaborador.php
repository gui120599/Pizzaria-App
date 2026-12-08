<?php

namespace App\Filament\Resources\Colaboradores\Pages;

use App\Filament\Pages\RegistrarPonto;
use App\Filament\Resources\Colaboradores\ColaboradorResource;
use App\Filament\Resources\Colaboradores\Support\DesligarColaboradorAction;
use App\Models\Colaborador;
use App\Services\Ponto\ReconhecimentoFacial;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;

class EditColaborador extends EditRecord
{
    protected static string $resource = ColaboradorResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ActionGroup::make([
                Action::make('cadastrarRosto')
                    ->label(fn (Colaborador $record): string => $record->rostos()->exists() ? 'Recadastrar rosto' : 'Cadastrar rosto')
                    ->icon(Heroicon::OutlinedFaceSmile)
                    ->url(fn (Colaborador $record): string => RegistrarPonto::getUrl(['cadastrar' => $record->id]))
                    ->visible(fn (Colaborador $record): bool => RegistrarPonto::canAccess() && $record->estaAtivoEm()),
                Action::make('removerRosto')
                    ->label('Remover rosto')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('Apaga a assinatura do rosto deste colaborador. Ele passa a registrar o ponto só pelo código, até um novo cadastro.')
                    ->visible(fn (Colaborador $record): bool => $record->rostos()->exists())
                    ->authorize('update')
                    ->action(function (Colaborador $record): void {
                        app(ReconhecimentoFacial::class)->remover($record, auth()->user());
                        Notification::make()->title('Rosto removido')->success()->send();
                    }),
            ])->label('Rosto (ponto)')->icon(Heroicon::OutlinedFaceSmile)->button()->color('gray'),
            DesligarColaboradorAction::make(),
            DeleteAction::make(),
            RestoreAction::make(),
        ];
    }

    /** CPF e PIX ficam fora do toArray() do model ($hidden); o form precisa deles. */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['cpf'] = $this->record->cpf;
        $data['chave_pix'] = $this->record->chave_pix;

        return $data;
    }
}

<?php

namespace App\Filament\Resources\Clientes\Pages;

use App\Filament\Pages\ExtratoCliente;
use App\Filament\Resources\Clientes\ClienteResource;
use App\Filament\Resources\Clientes\Widgets\DebitosClienteWidget;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;

class EditCliente extends EditRecord
{
    protected static string $resource = ClienteResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('extrato')
                ->label('Extrato')
                ->icon(Heroicon::OutlinedDocumentText)
                ->color('gray')
                ->url(fn (): string => ExtratoCliente::getUrl(['cliente' => $this->record->getKey()])),
            DeleteAction::make(),
            ForceDeleteAction::make(),
            RestoreAction::make(),
        ];
    }

    protected function getHeaderWidgets(): array
    {
        return [
            DebitosClienteWidget::class,
        ];
    }
}

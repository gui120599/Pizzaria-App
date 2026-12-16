<?php

namespace App\Filament\Resources\NotasFiscais\Pages;

use App\Filament\Pages\ConsultaNfeIo;
use App\Filament\Resources\NotasFiscais\NotaFiscalResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Enums\Width;

class ManageNotasFiscais extends ManageRecords
{
    protected static string $resource = NotaFiscalResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('consultaNfeIo')
                ->label('Consultar na NFe.io')
                ->icon('heroicon-o-cloud')
                ->color('gray')
                ->url(ConsultaNfeIo::getUrl())
                ->visible(fn (): bool => ConsultaNfeIo::canAccess()),
        ];
    }
}

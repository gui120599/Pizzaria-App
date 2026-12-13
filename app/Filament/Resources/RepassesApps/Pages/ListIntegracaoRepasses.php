<?php

namespace App\Filament\Resources\RepassesApps\Pages;

use App\Filament\Pages\AReceberApps;
use App\Filament\Resources\RepassesApps\IntegracaoRepasseResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListIntegracaoRepasses extends ListRecords
{
    protected static string $resource = IntegracaoRepasseResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('aReceber')
                ->label('A receber dos apps')
                ->icon(Heroicon::OutlinedChartBar)
                ->color('gray')
                ->url(AReceberApps::getUrl())
                ->visible(AReceberApps::canAccess()),
            CreateAction::make()
                ->label('Novo repasse'),
        ];
    }
}

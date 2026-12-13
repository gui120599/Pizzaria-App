<?php

namespace App\Filament\Resources\CanaisIntegracao\Pages;

use App\Filament\Resources\CanaisIntegracao\CanalIntegracaoResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCanaisIntegracao extends ListRecords
{
    protected static string $resource = CanalIntegracaoResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}

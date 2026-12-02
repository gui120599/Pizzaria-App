<?php

namespace App\Filament\Resources\HaverClientes\Pages;

use App\Filament\Resources\HaverClientes\HaverClienteResource;
use App\Filament\Resources\HaverClientes\Widgets\HaverClientesStats;
use Filament\Resources\Pages\ListRecords;

class ListHaverClientes extends ListRecords
{
    protected static string $resource = HaverClienteResource::class;

    protected function getHeaderWidgets(): array
    {
        return [HaverClientesStats::class];
    }
}

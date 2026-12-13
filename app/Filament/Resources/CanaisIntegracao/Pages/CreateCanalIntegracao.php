<?php

namespace App\Filament\Resources\CanaisIntegracao\Pages;

use App\Filament\Resources\CanaisIntegracao\CanalIntegracaoResource;
use Filament\Resources\Pages\CreateRecord;

class CreateCanalIntegracao extends CreateRecord
{
    protected static string $resource = CanalIntegracaoResource::class;

    /** Depois de criar, segue para a edição: é lá que se gera o token e se habilitam os produtos. */
    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('edit', ['record' => $this->getRecord()]);
    }
}

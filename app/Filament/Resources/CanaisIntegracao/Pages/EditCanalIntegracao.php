<?php

namespace App\Filament\Resources\CanaisIntegracao\Pages;

use App\Filament\Resources\CanaisIntegracao\CanalIntegracaoResource;
use App\Filament\Resources\CanaisIntegracao\Support\CriarFormaDoCanalAction;
use App\Filament\Resources\CanaisIntegracao\Support\EnviarEventoTesteAction;
use App\Filament\Resources\CanaisIntegracao\Support\GerarTokenCanalAction;
use App\Filament\Resources\CanaisIntegracao\Support\PausarAppsAction;
use App\Filament\Resources\CanaisIntegracao\Support\RetomarAppsAction;
use App\Models\CanalIntegracao;
use App\Services\Integracao\Catalogo\CatalogoPublicado;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Resources\Pages\EditRecord;

/**
 * @property CanalIntegracao $record
 */
class EditCanalIntegracao extends EditRecord
{
    protected static string $resource = CanalIntegracaoResource::class;

    protected function getHeaderActions(): array
    {
        return [
            GerarTokenCanalAction::make(),
            CriarFormaDoCanalAction::make(),
            PausarAppsAction::doCanal(),
            RetomarAppsAction::doCanal(),
            EnviarEventoTesteAction::make(),
            DeleteAction::make(),
            RestoreAction::make(),
            ForceDeleteAction::make(),
        ];
    }

    /** O percentual de acréscimo e o conector entram no catálogo publicado: descarta o cache. */
    protected function afterSave(): void
    {
        app(CatalogoPublicado::class)->esquecer($this->record);
    }
}

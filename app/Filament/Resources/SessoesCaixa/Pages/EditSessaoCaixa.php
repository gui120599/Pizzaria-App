<?php

namespace App\Filament\Resources\SessoesCaixa\Pages;

use App\Filament\Resources\SessoesCaixa\SessaoCaixaResource;
use App\Filament\Resources\SessoesCaixa\Support\RegistrarSaidaCaixaAction;
use App\Filament\Resources\SessoesCaixa\Support\RegistrarSuprimentoCaixaAction;
use App\Filament\Resources\SessoesCaixa\Support\VincularVendasSemSessaoAction;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditSessaoCaixa extends EditRecord
{
    protected static string $resource = SessaoCaixaResource::class;

    protected function getHeaderActions(): array
    {
        return [
            VincularVendasSemSessaoAction::make(),
            RegistrarSaidaCaixaAction::make(),
            RegistrarSuprimentoCaixaAction::make(),
            DeleteAction::make(),
        ];
    }
}

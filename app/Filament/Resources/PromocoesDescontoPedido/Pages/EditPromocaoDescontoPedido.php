<?php

namespace App\Filament\Resources\PromocoesDescontoPedido\Pages;

use App\Filament\Resources\PromocoesDescontoPedido\PromocaoDescontoPedidoResource;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Resources\Pages\EditRecord;

class EditPromocaoDescontoPedido extends EditRecord
{
    protected static string $resource = PromocaoDescontoPedidoResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
            RestoreAction::make(),
            ForceDeleteAction::make(),
        ];
    }
}

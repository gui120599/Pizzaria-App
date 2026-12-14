<?php

namespace App\Filament\Resources\PromocoesDescontoPedido\Pages;

use App\Filament\Resources\PromocoesDescontoPedido\PromocaoDescontoPedidoResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListPromocoesDescontoPedido extends ListRecords
{
    protected static string $resource = PromocaoDescontoPedidoResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}

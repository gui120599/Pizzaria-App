<?php

namespace App\Filament\Resources\PromocoesDescontoPedido;

use App\Filament\Resources\PromocoesDescontoPedido\Pages\CreatePromocaoDescontoPedido;
use App\Filament\Resources\PromocoesDescontoPedido\Pages\EditPromocaoDescontoPedido;
use App\Filament\Resources\PromocoesDescontoPedido\Pages\ListPromocoesDescontoPedido;
use App\Filament\Resources\PromocoesDescontoPedido\Schemas\PromocaoDescontoPedidoForm;
use App\Filament\Resources\PromocoesDescontoPedido\Tables\PromocoesDescontoPedidoTable;
use App\Models\PromocaoDescontoPedido;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use UnitEnum;

/**
 * Promoção "Desconto no Pedido" (ex.: 5% em qualquer pedido): automática,
 * sem cupom, com canais, produtos, regras e combinação escolhidos no cadastro.
 */
class PromocaoDescontoPedidoResource extends Resource
{
    protected static ?string $model = PromocaoDescontoPedido::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    protected static UnitEnum|string|null $navigationGroup = 'Cardápio';

    protected static ?string $navigationLabel = 'Desconto no Pedido';

    protected static ?string $modelLabel = 'desconto no pedido';

    protected static ?string $pluralModelLabel = 'descontos no pedido';

    protected static ?int $navigationSort = 29;

    protected static ?string $slug = 'promocoes-desconto-pedido';

    protected static ?string $recordTitleAttribute = 'pdp_nome';

    public static function form(Schema $schema): Schema
    {
        return PromocaoDescontoPedidoForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return PromocoesDescontoPedidoTable::configure($table);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->withoutGlobalScopes([SoftDeletingScope::class]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPromocoesDescontoPedido::route('/'),
            'create' => CreatePromocaoDescontoPedido::route('/create'),
            'edit' => EditPromocaoDescontoPedido::route('/{record}/edit'),
        ];
    }
}

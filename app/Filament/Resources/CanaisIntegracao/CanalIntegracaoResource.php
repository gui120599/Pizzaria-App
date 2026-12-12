<?php

namespace App\Filament\Resources\CanaisIntegracao;

use App\Filament\Resources\CanaisIntegracao\Pages\CreateCanalIntegracao;
use App\Filament\Resources\CanaisIntegracao\Pages\EditCanalIntegracao;
use App\Filament\Resources\CanaisIntegracao\Pages\ListCanaisIntegracao;
use App\Filament\Resources\CanaisIntegracao\RelationManagers\PedidosTesteRelationManager;
use App\Filament\Resources\CanaisIntegracao\RelationManagers\ProdutosRelationManager;
use App\Filament\Resources\CanaisIntegracao\Schemas\CanalIntegracaoForm;
use App\Filament\Resources\CanaisIntegracao\Tables\CanaisIntegracaoTable;
use App\Models\CanalIntegracao;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use UnitEnum;

/**
 * Apps de delivery parceiros que consomem a API /api/parceiros/v1: cadastro
 * do canal, token de acesso (mostrado uma vez) e, na edição, os produtos
 * publicados com o preço do canal, os pedidos de teste com o simulador e o
 * checklist de homologação (Fase 4).
 */
class CanalIntegracaoResource extends Resource
{
    protected static ?string $model = CanalIntegracao::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static ?string $navigationLabel = 'Canais de Integração';

    protected static ?string $modelLabel = 'canal de integração';

    protected static ?string $pluralModelLabel = 'Canais de Integração';

    /** Sem isso o Filament escreve "Canais De Integração" (mesmo padrão de RepasseResource). */
    protected static bool $hasTitleCaseModelLabel = false;

    protected static UnitEnum|string|null $navigationGroup = 'Configurações';

    protected static ?int $navigationSort = 40;

    protected static ?string $recordTitleAttribute = 'nome';

    protected static ?string $slug = 'canais-integracao';

    public static function form(Schema $schema): Schema
    {
        return CanalIntegracaoForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return CanaisIntegracaoTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            ProdutosRelationManager::class,
            PedidosTesteRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCanaisIntegracao::route('/'),
            'create' => CreateCanalIntegracao::route('/create'),
            'edit' => EditCanalIntegracao::route('/{record}/edit'),
        ];
    }

    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return parent::getRecordRouteBindingEloquentQuery()
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }
}

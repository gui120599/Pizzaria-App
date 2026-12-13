<?php

namespace App\Filament\Resources\RepassesApps;

use App\Filament\Resources\RepassesApps\Pages\CreateIntegracaoRepasse;
use App\Filament\Resources\RepassesApps\Pages\ListIntegracaoRepasses;
use App\Filament\Resources\RepassesApps\Pages\ViewIntegracaoRepasse;
use App\Filament\Resources\RepassesApps\RelationManagers\ItensRelationManager;
use App\Filament\Resources\RepassesApps\Schemas\IntegracaoRepasseInfolist;
use App\Filament\Resources\RepassesApps\Tables\IntegracaoRepassesTable;
use App\Models\IntegracaoRepasse;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Repasses dos apps de delivery (Fase 5A, D57 a D61): o extrato de cada app
 * conferido contra os pedidos do ERP e lançado no financeiro.
 *
 * - **Novo repasse** (CreateIntegracaoRepasse): canal e período, depois o
 *   extrato por totais ou por planilha; cria o rascunho já conferido.
 * - **Página do repasse** (ViewIntegracaoRepasse): totais, conferência,
 *   avisos e pendências, as linhas com o tratamento de cada divergência e
 *   as ações Refazer conferência, Alterar crédito, Confirmar e Estornar.
 *   Não há página de edição: o rascunho muda pelas ações, e o confirmado
 *   não se edita (estorna e refaz, D60).
 */
class IntegracaoRepasseResource extends Resource
{
    protected static ?string $model = IntegracaoRepasse::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static ?string $navigationLabel = 'Repasses dos apps';

    protected static ?string $modelLabel = 'repasse de app';

    protected static ?string $pluralModelLabel = 'Repasses dos apps';

    /** Sem isso o Filament escreve "Repasse De App" (mesmo padrão do CanalIntegracaoResource). */
    protected static bool $hasTitleCaseModelLabel = false;

    protected static UnitEnum|string|null $navigationGroup = 'Financeiro';

    /** Logo depois do Extrato das contas (13) e da Sessão de Caixa (11). */
    protected static ?int $navigationSort = 16;

    protected static ?string $slug = 'repasses-apps';

    public static function infolist(Schema $schema): Schema
    {
        return IntegracaoRepasseInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return IntegracaoRepassesTable::configure($table);
    }

    /** @return Builder<IntegracaoRepasse> */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['canal', 'confirmadoPor']);
    }

    public static function getRelations(): array
    {
        return [
            ItensRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListIntegracaoRepasses::route('/'),
            'create' => CreateIntegracaoRepasse::route('/create'),
            'view' => ViewIntegracaoRepasse::route('/{record}'),
        ];
    }
}

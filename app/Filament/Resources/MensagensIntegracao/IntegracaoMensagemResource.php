<?php

namespace App\Filament\Resources\MensagensIntegracao;

use App\Enums\DirecaoMensagemEnum;
use App\Enums\StatusMensagemEnum;
use App\Filament\Resources\MensagensIntegracao\Pages\ListMensagensIntegracao;
use App\Filament\Resources\MensagensIntegracao\Pages\ViewIntegracaoMensagem;
use App\Filament\Resources\MensagensIntegracao\Schemas\IntegracaoMensagemInfolist;
use App\Filament\Resources\MensagensIntegracao\Tables\MensagensIntegracaoTable;
use App\Models\IntegracaoMensagem;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Mensagens trocadas com os apps de delivery (D40): requisições recebidas
 * (entrada) e avisos enviados por webhook (saída). Só leitura, com "Reenviar"
 * para aviso de saída e o badge de navegação com as falhas. Permissões do
 * canal (IntegracaoMensagemPolicy).
 */
class IntegracaoMensagemResource extends Resource
{
    protected static ?string $model = IntegracaoMensagem::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxStack;

    protected static ?string $navigationLabel = 'Mensagens de integração';

    protected static ?string $modelLabel = 'mensagem de integração';

    protected static ?string $pluralModelLabel = 'mensagens de integração';

    /** Sem isso o Filament escreve "Mensagens De Integração" (mesmo padrão do CanalIntegracaoResource). */
    protected static bool $hasTitleCaseModelLabel = false;

    protected static UnitEnum|string|null $navigationGroup = 'Configurações';

    /** Logo depois de Canais de Integração (40). */
    protected static ?int $navigationSort = 41;

    protected static ?string $slug = 'mensagens-integracao';

    /**
     * Avisos de saída que falharam. Contagem pelo índice (status,
     * proxima_tentativa_em); null esconde o badge quando não há falha.
     */
    public static function getNavigationBadge(): ?string
    {
        $falhas = IntegracaoMensagem::query()
            ->where('status', StatusMensagemEnum::FALHOU->value)
            ->where('direcao', DirecaoMensagemEnum::SAIDA->value)
            ->count();

        return $falhas > 0 ? (string) $falhas : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Avisos aos apps que falharam';
    }

    public static function infolist(Schema $schema): Schema
    {
        return IntegracaoMensagemInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return MensagensIntegracaoTable::configure($table);
    }

    /** @return Builder<IntegracaoMensagem> */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('canal');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMensagensIntegracao::route('/'),
            'view' => ViewIntegracaoMensagem::route('/{record}'),
        ];
    }
}

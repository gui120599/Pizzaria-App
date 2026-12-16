<?php

namespace App\Filament\Resources\NotasFiscais;

use App\Filament\Resources\NotasFiscais\Pages\ManageNotasFiscais;
use App\Filament\Resources\NotasFiscais\Tables\NotasFiscaisTable;
use App\Models\Empresa;
use App\Models\NfEmissao;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * NFC-e emitidas pelo sistema, uma linha por número da sequência própria
 * (nf_emissoes). Mostra os números sem nota autorizada, que viram lacunas
 * na numeração da SEFAZ até a venda ser corrigida e reenviada. Só leitura:
 * as ações mexem na venda pelos mesmos serviços da tabela de vendas.
 */
class NotaFiscalResource extends Resource
{
    protected static ?string $model = NfEmissao::class;

    protected static ?string $slug = 'notas-fiscais';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static UnitEnum|string|null $navigationGroup = 'Comercial';

    protected static ?string $navigationLabel = 'Notas fiscais (NFC-e)';

    protected static ?string $modelLabel = 'NFC-e';

    protected static ?string $pluralModelLabel = 'Notas fiscais (NFC-e)';

    protected static ?int $navigationSort = 10;

    protected static ?string $recordTitleAttribute = 'numero';

    public static function shouldRegisterNavigation(): bool
    {
        return static::canViewAny() && (Empresa::first()?->nfeIoConfigurado() ?? false);
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->can('emitir:nfe') ?? false;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return NotasFiscaisTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageNotasFiscais::route('/'),
        ];
    }
}

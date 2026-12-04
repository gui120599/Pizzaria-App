<?php

namespace App\Filament\Pages;

use App\Models\Cliente;
use App\Services\ExtratoClienteService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use UnitEnum;

/**
 * Extrato do fiado de um cliente: compras a prazo (débito) e pagamentos
 * (crédito) com saldo acumulado no período. Regra em
 * App\Services\ExtratoClienteService; o Relatório de Débitos mostra só o que
 * está em aberto. Aceita ?cliente={id} para abrir direto no cliente.
 */
class ExtratoCliente extends Page
{
    protected static string $routePath = '/extrato-cliente';

    protected static ?string $title = 'Extrato do Cliente';

    protected static ?string $navigationLabel = 'Extrato do Cliente';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static UnitEnum|string|null $navigationGroup = 'Comercial';

    protected static ?int $navigationSort = 32;

    protected string $view = 'filament.pages.extrato-cliente';

    /** @var array{cliente_id?: int|string|null, de?: ?string, ate?: ?string} */
    public ?array $filtros = [];

    public static function canAccess(): bool
    {
        return Auth::user()?->can('viewAny', Cliente::class) ?? false;
    }

    public function mount(): void
    {
        $this->form->fill([
            'cliente_id' => request()->integer('cliente') ?: null,
            'de' => now()->subMonths(3)->startOfMonth()->toDateString(),
            'ate' => now()->toDateString(),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('cliente_id')
                    ->label('Cliente')
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => Cliente::query()
                        ->where('cliente_nome', 'like', "%{$search}%")
                        ->orderBy('cliente_nome')
                        ->limit(50)
                        ->pluck('cliente_nome', 'id')
                        ->all())
                    ->getOptionLabelUsing(fn ($value): ?string => Cliente::find($value)?->cliente_nome)
                    ->placeholder('Busque pelo nome')
                    ->live()
                    ->columnSpan(2),

                DatePicker::make('de')
                    ->label('De')
                    ->native(false)
                    ->displayFormat('d/m/Y')
                    ->live(),

                DatePicker::make('ate')
                    ->label('Até')
                    ->native(false)
                    ->displayFormat('d/m/Y')
                    ->live(),
            ])
            ->columns(4)
            ->statePath('filtros');
    }

    #[Computed]
    public function cliente(): ?Cliente
    {
        return filled($this->filtros['cliente_id'] ?? null) ? Cliente::find($this->filtros['cliente_id']) : null;
    }

    #[Computed]
    public function extrato(): ?ExtratoClienteService
    {
        return self::montar($this->cliente, $this->filtros['de'] ?? null, $this->filtros['ate'] ?? null);
    }

    /** Mesma montagem da página e da impressão; período vazio = últimos 3 meses até hoje. */
    public static function montar(?Cliente $cliente, ?string $de, ?string $ate): ?ExtratoClienteService
    {
        if ($cliente === null) {
            return null;
        }

        return new ExtratoClienteService(
            $cliente,
            filled($de) ? Carbon::parse($de) : now()->subMonths(3)->startOfMonth(),
            filled($ate) ? Carbon::parse($ate) : now(),
        );
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('imprimir')
                ->label('Imprimir')
                ->icon(Heroicon::OutlinedPrinter)
                ->color('primary')
                ->visible(fn (): bool => $this->cliente !== null)
                ->url(fn (): string => route('relatorios.extrato_cliente.imprimir', [
                    'cliente' => $this->cliente?->id,
                    'de' => $this->filtros['de'] ?? null,
                    'ate' => $this->filtros['ate'] ?? null,
                ]))
                ->openUrlInNewTab(),
        ];
    }
}

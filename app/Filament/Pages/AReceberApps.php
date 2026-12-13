<?php

namespace App\Filament\Pages;

use App\Filament\Resources\RepassesApps\IntegracaoRepasseResource;
use App\Models\CanalIntegracao;
use App\Models\IntegracaoRepasse;
use App\Services\Integracao\Repasses\LinhaAReceberCanal;
use App\Services\Integracao\Repasses\QuadroAReceberApps;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use UnitEnum;

/**
 * Quadro "A receber dos apps" (Fase 5A, D61): uma linha por canal de
 * produção com os pedidos ainda sem repasse (quantidade, bruto e líquido
 * previsto), o que já passou da data prevista, o último repasse confirmado e
 * o saldo da conta "A receber – <app>" × o bruto pendente (diferença =
 * alerta). Os números saem do QuadroAReceberApps, calculados uma vez por
 * requisição para todos os canais. Exige ver os repasses.
 */
class AReceberApps extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string $routePath = '/a-receber-apps';

    protected static ?string $title = 'A receber dos apps';

    protected static ?string $navigationLabel = 'A receber dos apps';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static UnitEnum|string|null $navigationGroup = 'Financeiro';

    /** Logo depois dos Repasses dos apps (16). */
    protected static ?int $navigationSort = 17;

    protected string $view = 'filament.pages.a-receber-apps';

    public static function canAccess(): bool
    {
        return auth()->user()?->can('viewAny', IntegracaoRepasse::class) ?? false;
    }

    /** @return Collection<int, LinhaAReceberCanal> */
    #[Computed]
    public function linhas(): Collection
    {
        return app(QuadroAReceberApps::class)->linhas();
    }

    public function linha(CanalIntegracao $canal): ?LinhaAReceberCanal
    {
        return $this->linhas->get($canal->id);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(CanalIntegracao::query()->deProducao())
            ->defaultSort('nome')
            ->paginated(false)
            ->emptyStateHeading('Nenhum canal de app em produção')
            ->emptyStateDescription('Os canais em modo teste não entram no quadro.')
            ->columns([
                TextColumn::make('nome')
                    ->label('Canal')
                    ->description(fn (CanalIntegracao $record): ?string => $this->linha($record)?->temPrazo === false ? 'Sem prazo de repasse no canal' : null),

                TextColumn::make('pedidos_pendentes')
                    ->label('Pedidos sem repasse')
                    ->state(fn (CanalIntegracao $record): int => $this->linha($record)?->pedidos ?? 0)
                    ->alignCenter(),

                TextColumn::make('bruto_pendente')
                    ->label('Bruto pendente')
                    ->state(fn (CanalIntegracao $record): float => $this->linha($record)?->bruto ?? 0.0)
                    ->money('BRL')
                    ->alignEnd(),

                TextColumn::make('liquido_previsto')
                    ->label('Líquido previsto')
                    ->state(fn (CanalIntegracao $record): float => $this->linha($record)?->liquidoPrevisto ?? 0.0)
                    ->money('BRL')
                    ->alignEnd(),

                TextColumn::make('bruto_atrasado')
                    ->label('Passou da data prevista')
                    ->state(fn (CanalIntegracao $record): float => $this->linha($record)?->brutoAtrasado ?? 0.0)
                    ->money('BRL')
                    ->color(fn (float $state): ?string => $state > 0 ? 'danger' : null)
                    ->description(fn (CanalIntegracao $record): ?string => self::descricaoAtraso($this->linha($record)))
                    ->wrap()
                    ->alignEnd(),

                TextColumn::make('ultimo_repasse')
                    ->label('Último repasse')
                    ->state(fn (CanalIntegracao $record): ?string => $this->linha($record)?->ultimoRepasse?->format('d/m/Y'))
                    ->placeholder('Nenhum')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('saldo_a_receber')
                    ->label('Saldo "A receber"')
                    ->state(fn (CanalIntegracao $record): ?float => $this->linha($record)?->saldo)
                    ->money('BRL')
                    ->placeholder('Sem conta na forma')
                    ->alignEnd(),

                TextColumn::make('diferenca')
                    ->label('Diferença')
                    ->state(fn (CanalIntegracao $record): ?float => $this->linha($record)?->diferenca)
                    ->money('BRL')
                    ->badge()
                    ->color(fn (CanalIntegracao $record): string => $this->linha($record)?->temDiferenca() ? 'danger' : 'success')
                    ->tooltip('Saldo da conta "A receber" − bruto pendente. Diferente de zero: há sessão de caixa ainda não contabilizada ou lançamento manual na conta.')
                    ->placeholder('—')
                    ->alignEnd(),
            ])
            ->recordActions([
                Action::make('novoRepasse')
                    ->label('Novo repasse')
                    ->icon(Heroicon::OutlinedPlus)
                    ->iconButton()
                    ->tooltip('Novo repasse')
                    ->url(fn (CanalIntegracao $record): string => IntegracaoRepasseResource::getUrl('create', ['canal' => $record->id]))
                    ->visible(fn (): bool => IntegracaoRepasseResource::canCreate()),
            ])
            ->headerActions([
                Action::make('repasses')
                    ->label('Repasses dos apps')
                    ->icon(Heroicon::OutlinedArrowsRightLeft)
                    ->color('gray')
                    ->url(IntegracaoRepasseResource::getUrl('index')),
            ]);
    }

    private static function descricaoAtraso(?LinhaAReceberCanal $linha): ?string
    {
        if ($linha === null || $linha->pedidosAtrasados === 0) {
            return null;
        }

        $pedidos = $linha->pedidosAtrasados === 1 ? '1 pedido' : "{$linha->pedidosAtrasados} pedidos";
        $dias = $linha->diasAtrasoMaximo === 1 ? '1 dia' : "{$linha->diasAtrasoMaximo} dias";

        return "{$pedidos}, até {$dias} de atraso";
    }
}

<?php

namespace App\Filament\Widgets;

use App\Services\RelatorioTaxaServicoService;
use BezhanSalleh\FilamentShield\Traits\HasWidgetShield;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\TableWidget as BaseWidget;

/**
 * Total da taxa de serviço de cada garçom, com a divisão do líquido entre
 * o garçom e a cozinha. Dados calculados em PHP (rateio
 * por rodada), então a tabela usa records() em vez de uma query Eloquent.
 */
class TaxaServicoPorGarcomWidget extends BaseWidget
{
    use HasWidgetShield;
    use InteractsWithPageFilters;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->heading('Por garçom')
            ->records(fn (): array => (new RelatorioTaxaServicoService($this->pageFilters ?? []))
                ->porGarcom()
                ->keyBy('key')
                ->all())
            ->paginated(false)
            ->emptyStateHeading('Nenhuma taxa de serviço no período')
            ->columns([
                TextColumn::make('garcom')
                    ->label('Garçom'),
                TextColumn::make('mesas')
                    ->label('Mesas')
                    ->numeric(),
                TextColumn::make('vendas')
                    ->label('Vendas')
                    ->numeric(),
                TextColumn::make('consumo')
                    ->label('Consumo')
                    ->money('BRL'),
                TextColumn::make('taxa')
                    ->label('Taxa bruta')
                    ->money('BRL'),
                TextColumn::make('desconto_maquininha')
                    ->label('Maquininha')
                    ->money('BRL')
                    ->color('danger'),
                TextColumn::make('desconto_imposto')
                    ->label('Imposto NFC-e')
                    ->money('BRL')
                    ->color('danger'),
                TextColumn::make('taxa_liquida')
                    ->label('Líquido total')
                    ->money('BRL'),
                TextColumn::make('parte_garcom')
                    ->label('Garçom')
                    ->money('BRL')
                    ->weight('bold'),
                TextColumn::make('parte_cozinha')
                    ->label('Cozinha')
                    ->money('BRL')
                    ->weight('bold'),
            ]);
    }
}

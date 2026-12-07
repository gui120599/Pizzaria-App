<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\InteractsComPeriodo;
use App\Services\RelatorioTaxaServicoService;
use BezhanSalleh\FilamentShield\Traits\HasWidgetShield;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class TaxaServicoStatsOverview extends BaseWidget
{
    use HasWidgetShield;
    use InteractsComPeriodo;
    use InteractsWithPageFilters;

    protected ?string $heading = 'Taxa de serviço no período';

    protected function getColumns(): int
    {
        return 3;
    }

    protected function getStats(): array
    {
        $service = new RelatorioTaxaServicoService($this->pageFilters ?? []);
        $totais = $service->totais();
        $semTaxa = $service->semTaxa();
        $desde = $service->divisaoCozinhaDesde();
        $regraCozinha = $desde !== null
            ? number_format($service->percentualCozinha(), 0, ',', '.')."% do líquido desde {$desde->format('d/m/Y')}"
            : 'Divisão desativada';

        return [
            Stat::make('Taxa de serviço (bruta)', $this->brl($totais['taxa']))
                ->description("Sobre {$this->brl($totais['consumo'])} de consumo")
                ->descriptionIcon('heroicon-m-receipt-percent')
                ->color('primary'),

            Stat::make('Taxa líquida', $this->brl($totais['taxa_liquida']))
                ->description("Maquininha {$this->brl($totais['desconto_maquininha'])} · Imposto {$this->brl($totais['desconto_imposto'])}")
                ->descriptionIcon('heroicon-m-banknotes')
                ->color('success'),

            Stat::make('Salão (garçons)', $this->brl($totais['parte_garcom']))
                ->description('Parte dos garçons no líquido')
                ->descriptionIcon('heroicon-m-user')
                ->color('success'),

            Stat::make('Cozinha', $this->brl($totais['parte_cozinha']))
                ->description($regraCozinha)
                ->descriptionIcon('heroicon-m-fire')
                ->color('warning'),

            Stat::make('Mesas atendidas', (string) $totais['mesas'])
                ->description("{$totais['garcons']} garçom(ns)")
                ->descriptionIcon('heroicon-m-user-group')
                ->color('gray'),

            Stat::make('Mesas sem taxa', (string) $semTaxa['mesas'])
                ->description("{$this->brl($semTaxa['valor'])} não cobrados")
                ->descriptionIcon('heroicon-m-exclamation-triangle')
                ->color($semTaxa['mesas'] > 0 ? 'warning' : 'gray'),
        ];
    }
}

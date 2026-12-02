<?php

namespace App\Filament\Resources\HaverClientes\Widgets;

use App\Enums\TipoMovimentoHaverEnum;
use App\Models\ClienteHaverMovimento;
use App\Services\HaverClienteService;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** Quanto a casa deve em crédito pré-pago e quantos clientes têm saldo. */
class HaverClientesStats extends StatsOverviewWidget
{
    protected function getStats(): array
    {
        $clientesComSaldo = ClienteHaverMovimento::query()
            ->selectRaw('chm_cliente_id')
            ->groupBy('chm_cliente_id')
            ->havingRaw('SUM(chm_valor) > 0.005')
            ->get()
            ->count();

        $consumidoNoMes = -1 * (float) ClienteHaverMovimento::query()
            ->whereIn('chm_tipo', [TipoMovimentoHaverEnum::CONSUMO->value, TipoMovimentoHaverEnum::ESTORNO_CONSUMO->value])
            ->where('created_at', '>=', now()->startOfMonth())
            ->sum('chm_valor');

        return [
            Stat::make('Total mantido em haver', 'R$ '.number_format(app(HaverClienteService::class)->totalEmHaver(), 2, ',', '.'))
                ->description('Crédito dos clientes ainda não usado'),
            Stat::make('Clientes com saldo', (string) $clientesComSaldo),
            Stat::make('Consumido no mês', 'R$ '.number_format($consumidoNoMes, 2, ',', '.')),
        ];
    }
}

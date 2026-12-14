<?php

namespace App\Filament\Resources\SessoesCaixa\Support;

use App\Models\SessaoCaixa;
use App\Models\Venda;
use App\Services\SessaoCaixaService;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Versão Filament de App\Livewire\VendasSemSessaoCaixa: vendas FINALIZADA que
 * nasceram sem sessão (recebidas pela maquininha Stone quando havia 0 ou 2+
 * sessões ABERTA — ver StoneVendaAutomaticaService::resolverOuCriarVenda) e
 * que qualquer sessão ABERTA pode reivindicar via
 * SessaoCaixaService::vincularVendasOrfas().
 *
 * Abre sozinha logo após a abertura da sessão (CreateSessaoCaixa::getRedirectUrl)
 * e fica disponível na lista e na edição enquanto a sessão estiver ABERTA.
 */
class VincularVendasSemSessaoAction
{
    public const NAME = 'vincularVendasSemSessao';

    public static function make(string $name = self::NAME): Action
    {
        return Action::make($name)
            ->label(fn (): string => 'Vendas sem sessão ('.self::queryVendasOrfas()->count().')')
            ->icon('heroicon-o-receipt-percent')
            ->color('warning')
            ->visible(fn (SessaoCaixa $record): bool => self::deveExibir($record))
            ->modalHeading('Vendas recebidas antes da abertura deste caixa')
            ->modalDescription(fn (): string => 'Há '.self::queryVendasOrfas()->count().' venda(s) que foram recebidas pela '
                .'maquininha e finalizadas antes de alguém abrir este caixa (nenhuma ou mais de uma sessão estava aberta '
                .'no momento do pagamento). Confira quais pertencem a este turno.')
            ->modalSubmitActionLabel('Vincular selecionadas a este caixa')
            ->modalCancelActionLabel('Deixar pra depois')
            ->modalWidth('2xl')
            // No caso comum todas pertencem ao turno que está abrindo agora — o
            // operador só desmarca as que não forem.
            ->fillForm(fn (): array => ['vendas' => self::vendasOrfas()->pluck('id')->map(fn ($id): string => (string) $id)->all()])
            ->schema([
                CheckboxList::make('vendas')
                    ->hiddenLabel()
                    ->options(fn (): array => self::vendasOrfas()
                        ->mapWithKeys(fn (Venda $venda): array => [
                            $venda->id => "#{$venda->id} — ".($venda->cliente?->cliente_nome ?? 'Sem cliente')
                                .' — '.self::formatarMoeda((float) $venda->venda_valor_pago),
                        ])
                        ->all())
                    ->descriptions(fn (): array => self::vendasOrfas()
                        ->mapWithKeys(fn (Venda $venda): array => [
                            $venda->id => 'Finalizada em '.($venda->venda_datahora_finalizada?->format('d/m/Y H:i') ?? '—'),
                        ])
                        ->all())
                    ->bulkToggleable()
                    ->live(),
                TextEntry::make('resumo_selecao')
                    ->hiddenLabel()
                    ->state(function (Get $get): string {
                        $ids = self::idsSelecionados($get('vendas'));
                        $total = $ids === [] ? 0.0 : (float) Venda::whereIn('id', $ids)->sum('venda_valor_pago');

                        return 'Selecionadas: '.count($ids).' — total '.self::formatarMoeda($total);
                    })
                    ->weight('bold'),
            ])
            ->action(function (SessaoCaixa $record, array $data, SessaoCaixaService $sessaoCaixaService, Action $action): void {
                $ids = self::idsSelecionados($data['vendas'] ?? []);
                $totalVinculado = $ids === [] ? 0.0 : (float) Venda::whereIn('id', $ids)->sum('venda_valor_pago');

                try {
                    $quantidade = $sessaoCaixaService->vincularVendasOrfas($record, $ids);
                } catch (ValidationException $e) {
                    Notification::make()
                        ->title('Não foi possível vincular as vendas')
                        ->body(collect($e->errors())->flatten()->first())
                        ->danger()
                        ->send();

                    $action->halt();

                    return;
                }

                if ($quantidade === 0) {
                    Notification::make()->title('Nenhuma venda foi vinculada.')->warning()->send();

                    return;
                }

                Notification::make()
                    ->title("{$quantidade} venda(s) vinculada(s) a este caixa (".self::formatarMoeda($totalVinculado).').')
                    ->success()
                    ->send();
            });
    }

    /** Sessão ABERTA, usuário autorizado e ao menos uma venda órfã. */
    public static function deveExibir(SessaoCaixa $sessao): bool
    {
        return self::podeVincular($sessao) && self::queryVendasOrfas()->exists();
    }

    private static function podeVincular(SessaoCaixa $sessao): bool
    {
        $user = auth()->user();

        return $sessao->sessaocaixa_status === 'ABERTA'
            && $user !== null
            && ($user->can('sangrar', $sessao) || $user->can('update', $sessao));
    }

    /** @return Builder<Venda> */
    private static function queryVendasOrfas(): Builder
    {
        return Venda::query()
            ->whereNull('venda_sessao_caixa_id')
            ->where('venda_status', 'FINALIZADA');
    }

    /** @return Collection<int, Venda> */
    private static function vendasOrfas(): Collection
    {
        return self::queryVendasOrfas()
            ->with('cliente')
            ->oldest('venda_datahora_finalizada')
            ->get();
    }

    /**
     * @param  mixed  $selecionadas
     * @return array<int, int>
     */
    private static function idsSelecionados($selecionadas): array
    {
        return collect(is_array($selecionadas) ? $selecionadas : [])
            ->map(fn ($id): int => (int) $id)
            ->filter()
            ->values()
            ->all();
    }

    private static function formatarMoeda(float $valor): string
    {
        return 'R$ '.number_format($valor, 2, ',', '.');
    }
}

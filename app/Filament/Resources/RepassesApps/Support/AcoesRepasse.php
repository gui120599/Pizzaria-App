<?php

namespace App\Filament\Resources\RepassesApps\Support;

use App\Enums\StatusRepasseApp;
use App\Exceptions\FinanceiroException;
use App\Exceptions\RepasseAppException;
use App\Filament\Resources\CanaisIntegracao\Schemas\CanalIntegracaoForm;
use App\Filament\Resources\RepassesApps\Schemas\IntegracaoRepasseForm;
use App\Models\IntegracaoRepasse;
use App\Models\User;
use App\Services\Integracao\Repasses\ConfirmacaoRepasse;
use App\Services\Integracao\Repasses\MontadorRepasse;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Ações da página do repasse (D58 a D60). As do rascunho exigem `update`
 * (Refazer conferência, Alterar crédito) ou `confirmar`; Estornar exige
 * `estornar`. Todas escondidas pelo status, porque o Admin passa pela
 * policy em tudo (Gate::before). Depois de mudar o repasse, o evento
 * EVENTO atualiza a tabela de linhas (ItensRelationManager).
 */
class AcoesRepasse
{
    public const EVENTO = 'repasse-atualizado';

    public static function refazerConferencia(): Action
    {
        return Action::make('refazerConferencia')
            ->label('Refazer conferência')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('gray')
            ->authorize('update')
            ->visible(fn (IntegracaoRepasse $record): bool => $record->ehRascunho())
            ->modalHeading('Refazer a conferência')
            ->modalDescription('Carrega de novo os pedidos do período e confere com os totais ou com a planilha. Os tratamentos já feitos nas linhas se perdem.')
            ->modalSubmitActionLabel('Conferir')
            ->fillForm(fn (IntegracaoRepasse $record): array => IntegracaoRepasseForm::estadoDoExtrato($record))
            ->schema(fn (IntegracaoRepasse $record): array => IntegracaoRepasseForm::camposExtrato($record))
            ->action(function (IntegracaoRepasse $record, array $data, Action $action): void {
                try {
                    $resultado = ExtratoDoRepasse::montarEAplicar($record->canal, $record->periodo_inicio, $record->periodo_fim, $data, $record);
                } catch (RepasseAppException $erro) {
                    Notification::make()->danger()->title('Não foi possível conferir')->body($erro->getMessage())->persistent()->send();
                    $action->halt();
                }

                ExtratoDoRepasse::notificar($resultado, 'Conferência refeita');
                self::atualizar($action, $record);
            });
    }

    public static function alterarCredito(): Action
    {
        return Action::make('alterarCredito')
            ->label('Alterar crédito')
            ->icon(Heroicon::OutlinedCalendarDays)
            ->color('gray')
            ->authorize('update')
            ->visible(fn (IntegracaoRepasse $record): bool => $record->ehRascunho())
            ->modalHeading('Data do crédito e conta de destino')
            ->modalSubmitActionLabel('Salvar')
            ->fillForm(fn (IntegracaoRepasse $record): array => [
                'data_credito' => $record->data_credito?->toDateString(),
                'conta_destino_id' => $record->conta_destino_id,
            ])
            ->schema([
                DatePicker::make('data_credito')->label('Data do crédito')->required(),
                Select::make('conta_destino_id')
                    ->label('Conta de destino')
                    ->options(fn (): array => CanalIntegracaoForm::contasDeDestino())
                    ->searchable()
                    ->required(),
            ])
            ->action(function (IntegracaoRepasse $record, array $data, Action $action): void {
                try {
                    app(MontadorRepasse::class)->informarCredito($record, $data['data_credito'], (int) $data['conta_destino_id']);
                } catch (RepasseAppException $erro) {
                    Notification::make()->danger()->title('Não foi possível alterar')->body($erro->getMessage())->send();
                    $action->halt();
                }

                Notification::make()->success()->title('Crédito atualizado')->send();
                self::atualizar($action, $record);
            });
    }

    /**
     * Confirmar (D60): o modal lista o que vai ser lançado e, se houver, as
     * pendências. Confirmar com pendência não lança nada: a
     * RepasseAppException vira notificação com a lista.
     */
    public static function confirmar(): Action
    {
        return Action::make('confirmar')
            ->label('Confirmar repasse')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->authorize('confirmar')
            ->visible(fn (IntegracaoRepasse $record): bool => $record->ehRascunho())
            ->modalHeading('Confirmar o repasse?')
            ->modalDescription('Depois de confirmado, o repasse não se edita: para corrigir, estorne e monte de novo.')
            ->modalIcon(Heroicon::OutlinedCheckCircle)
            ->modalSubmitActionLabel('Confirmar e lançar')
            ->schema(fn (IntegracaoRepasse $record): array => [
                TextEntry::make('lancado')
                    ->label('Vai ser lançado')
                    ->state(self::oQueVaiSerLancado($record))
                    ->listWithLineBreaks()
                    ->bulleted(),
                TextEntry::make('avisos')
                    ->label('Avisos')
                    ->state(app(ConfirmacaoRepasse::class)->avisos($record))
                    ->listWithLineBreaks()
                    ->bulleted()
                    ->color('warning')
                    ->placeholder('Nenhum.')
                    ->helperText('Os avisos não impedem a confirmação: confira antes de lançar.'),
                TextEntry::make('pendencias')
                    ->label('Pendências')
                    ->state(app(ConfirmacaoRepasse::class)->pendencias($record))
                    ->listWithLineBreaks()
                    ->bulleted()
                    ->color('danger')
                    ->placeholder('Nenhuma.')
                    ->helperText('Com pendências, a confirmação é recusada.'),
            ])
            ->action(function (IntegracaoRepasse $record, Action $action): void {
                /** @var User $usuario */
                $usuario = Auth::user();

                try {
                    $resultado = app(ConfirmacaoRepasse::class)->confirmar($record, $usuario);
                } catch (RepasseAppException $erro) {
                    Notification::make()
                        ->danger()
                        ->title('O repasse não foi confirmado')
                        ->body($erro->pendencias !== [] ? ExtratoDoRepasse::lista($erro->pendencias) : $erro->getMessage())
                        ->persistent()
                        ->send();
                    $action->halt();
                } catch (FinanceiroException $erro) {
                    Notification::make()->danger()->title('O repasse não foi confirmado')->body($erro->getMessage())->persistent()->send();
                    $action->halt();
                }

                $saldo = $resultado->saldo;
                $diferenca = $saldo->diferenca === null || abs($saldo->diferenca) < 0.005
                    ? 'O saldo da conta a receber confere com os pedidos ainda não repassados.'
                    : 'O saldo da conta a receber difere dos pedidos ainda não repassados em R$ '.number_format($saldo->diferenca, 2, ',', '.').'.';

                Notification::make()
                    ->success()
                    ->title('Repasse confirmado')
                    ->body(count($resultado->lancamentos).' título(s) lançado(s) e o líquido transferido. '.$diferenca)
                    ->send();
                self::atualizar($action, $record);
            });
    }

    public static function estornar(): Action
    {
        return Action::make('estornar')
            ->label('Estornar')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('danger')
            ->authorize('estornar')
            ->visible(fn (IntegracaoRepasse $record): bool => $record->status === StatusRepasseApp::CONFIRMADO)
            ->modalHeading('Estornar o repasse?')
            ->modalDescription('Reverte a transferência, cancela os títulos de comissão e ajustes e solta os pedidos para outro repasse. O repasse estornado fica como registro.')
            ->modalSubmitActionLabel('Estornar')
            ->schema([
                Textarea::make('motivo')
                    ->label('Motivo')
                    ->required()
                    ->minLength(5)
                    ->maxLength(500)
                    ->rows(3),
            ])
            ->action(function (IntegracaoRepasse $record, array $data, Action $action): void {
                /** @var User $usuario */
                $usuario = Auth::user();

                try {
                    app(ConfirmacaoRepasse::class)->estornar($record, $usuario, (string) $data['motivo']);
                } catch (RepasseAppException|FinanceiroException $erro) {
                    Notification::make()->danger()->title('O repasse não foi estornado')->body($erro->getMessage())->persistent()->send();
                    $action->halt();
                }

                Notification::make()->success()->title('Repasse estornado')->send();
                self::atualizar($action, $record);
            });
    }

    public static function baixarPlanilha(): Action
    {
        return Action::make('baixarPlanilha')
            ->label('Baixar planilha')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->color('gray')
            ->authorize('view')
            ->visible(fn (IntegracaoRepasse $record): bool => filled($record->arquivo))
            ->action(fn (IntegracaoRepasse $record): StreamedResponse => Storage::disk(ExtratoDoRepasse::DISCO)->download(
                $record->arquivo,
                "repasse-{$record->id}.".pathinfo((string) $record->arquivo, PATHINFO_EXTENSION),
            ));
    }

    /**
     * Resumo dos lançamentos da confirmação (D60), a partir dos valores do
     * rascunho.
     *
     * @return list<string>
     */
    public static function oQueVaiSerLancado(IntegracaoRepasse $repasse): array
    {
        $repasse->loadMissing(['itens', 'canal.formaPagamento.contaFinanceira', 'contaDestino']);
        $contaAReceber = $repasse->canal->formaPagamento?->contaFinanceira?->nome ?? 'a conta a receber do app';
        $data = $repasse->data_credito?->format('d/m/Y') ?? '(sem data)';
        $comissao = round((float) $repasse->valor_comissao + (float) $repasse->valor_taxas, 2);
        $aFavor = 0;
        $contra = 0;

        foreach ($repasse->itens->filter->estaNoRepasse() as $item) {
            $ajuste = $item->ajusteEmCentavos();

            if ($ajuste > 0) {
                $aFavor += $ajuste;
            } else {
                $contra -= $ajuste;
            }
        }

        $linhas = [];

        if ($comissao > 0) {
            $linhas[] = 'Comissão e taxas: R$ '.self::moeda($comissao).", despesa já paga, saindo de {$contaAReceber}.";
        }

        if ($aFavor > 0) {
            $linhas[] = 'Ajuste a favor: R$ '.self::moeda($aFavor / 100).", receita já recebida em {$contaAReceber}.";
        }

        if ($contra > 0) {
            $linhas[] = 'Ajuste contra: R$ '.self::moeda($contra / 100).", despesa já paga, saindo de {$contaAReceber}.";
        }

        $linhas[] = 'Transferência do líquido: R$ '.self::moeda((float) $repasse->valor_liquido)." de {$contaAReceber} para ".($repasse->contaDestino?->nome ?? '(sem conta de destino)')." em {$data}.";
        $quantos = $repasse->itens->filter->marcaPedido()->count();
        $linhas[] = $quantos === 1 ? '1 pedido marcado como repassado.' : "{$quantos} pedidos marcados como repassados.";

        return $linhas;
    }

    /** Recarrega a página e a tabela de linhas depois de uma ação que muda o repasse. */
    private static function atualizar(Action $action, IntegracaoRepasse $record): void
    {
        $record->refresh();
        $action->getLivewire()->dispatch(self::EVENTO);
    }

    private static function moeda(float $valor): string
    {
        return number_format($valor, 2, ',', '.');
    }
}

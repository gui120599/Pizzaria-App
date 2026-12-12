<?php

namespace App\Filament\Resources\CanaisIntegracao\RelationManagers;

use App\Enums\MotivoCancelamentoEnum;
use App\Exceptions\SimulacaoPedidoTesteException;
use App\Filament\Resources\MensagensIntegracao\Schemas\IntegracaoMensagemInfolist;
use App\Filament\Support\PedidoStatusActions;
use App\Models\CanalIntegracao;
use App\Models\PedidoExterno;
use App\Services\Integracao\Pedidos\SimuladorPedidoTeste;
use App\Services\Integracao\Pedidos\StatusExternoPedido;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Simulador dos pedidos de teste na página do canal (Fase 4, D46): a lista
 * dos pedidos recebidos em modo teste e as ações que a equipe faria no Painel
 * de Pedidos (aceitar, preparo, pronto, retirado, recusar, cancelar), pelo
 * SimuladorPedidoTeste. Cada ação só aparece quando a transição vale para o
 * status atual e exige poder editar o canal.
 *
 * No cabeçalho: "Apagar pedidos de teste" (só os de teste deste canal; as
 * mensagens de integração ficam) e a chave da simulação automática (D47).
 *
 * Aparece com o canal em modo teste ou quando ele ainda tem pedidos de teste
 * (D49: desligar o modo teste não os transforma em reais).
 */
class PedidosTesteRelationManager extends RelationManager
{
    protected static string $relationship = 'pedidosExternos';

    protected static ?string $title = 'Pedidos de teste';

    protected static ?string $modelLabel = 'pedido de teste';

    protected static ?string $pluralModelLabel = 'pedidos de teste';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        if (! $ownerRecord instanceof CanalIntegracao || ! Gate::allows('update', $ownerRecord)) {
            return false;
        }

        return $ownerRecord->modo_teste || $ownerRecord->pedidosExternos()->teste()->exists();
    }

    private function canal(): CanalIntegracao
    {
        /** @var CanalIntegracao */
        return $this->getOwnerRecord();
    }

    /** As ações mudam o pedido e avisam o app: exigem poder editar o canal (ações custom não passam pela policy sozinhas). */
    private function podeEditarCanal(): bool
    {
        return ! $this->canal()->trashed() && Gate::allows('update', $this->canal());
    }

    public function table(Table $table): Table
    {
        return $table
            ->inverseRelationship('canal')
            ->recordTitleAttribute('id_externo')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('teste', true))
            ->defaultSort('id', 'desc')
            ->poll('15s')
            ->emptyStateHeading('Nenhum pedido de teste')
            ->emptyStateDescription('Os pedidos que o app enviar com o canal em modo teste aparecem aqui. Eles não vão para o painel, a cozinha, o estoque nem o caixa.')
            ->emptyStateIcon('heroicon-o-beaker')
            ->columns([
                TextColumn::make('id_externo')
                    ->label('Id no app')
                    ->searchable()
                    ->weight('bold'),

                TextColumn::make('cliente_nome')
                    ->label('Cliente')
                    ->searchable(),

                TextColumn::make('valor_pago_online')
                    ->label('Total pago')
                    ->money('BRL'),

                TextColumn::make('status_externo')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => StatusExternoPedido::rotulo($state))
                    ->color(fn (string $state): string => self::corDoStatus($state)),

                TextColumn::make('alertas')
                    ->label('Alertas')
                    ->state(fn (PedidoExterno $record): int => count($record->alertas ?? []))
                    ->formatStateUsing(fn (int $state): string => (string) $state)
                    ->icon(fn (int $state): ?Heroicon => $state > 0 ? Heroicon::OutlinedExclamationTriangle : null)
                    ->color(fn (int $state): string => $state > 0 ? 'warning' : 'gray')
                    ->tooltip(fn (PedidoExterno $record): ?string => collect($record->alertas ?? [])->pluck('mensagem')->filter()->implode("\n") ?: null),

                TextColumn::make('created_at')
                    ->label('Recebido em')
                    ->dateTime('d/m/Y H:i:s'),

                TextColumn::make('status_atualizado_em')
                    ->label('Atualizado em')
                    ->dateTime('d/m/Y H:i:s')
                    ->placeholder('—'),
            ])
            ->headerActions([
                $this->acaoSimulacaoAutomatica(),
                $this->acaoApagarPedidosTeste(),
            ])
            ->recordActions([
                $this->acaoVer(),

                $this->acaoDoSimulador(SimuladorPedidoTeste::ACEITAR, 'Aceitar', Heroicon::OutlinedCheck, 'success')
                    ->modalHeading(fn (PedidoExterno $record): string => "Aceitar o pedido {$record->id_externo}")
                    ->modalDescription('O app recebe pedido.aceito com o tempo estimado abaixo.')
                    ->modalSubmitActionLabel('Aceitar')
                    ->modalWidth('md')
                    ->fillForm(['tempo_estimado' => SimuladorPedidoTeste::MINUTOS_PADRAO])
                    ->schema([
                        TextInput::make('tempo_estimado')
                            ->label('Tempo estimado (minutos)')
                            ->integer()
                            ->minValue(SimuladorPedidoTeste::MINUTOS_MINIMO)
                            ->maxValue(SimuladorPedidoTeste::MINUTOS_MAXIMO)
                            ->required()
                            ->suffix('min'),
                    ])
                    ->action(fn (PedidoExterno $record, array $data): mixed => $this->simular(
                        fn (SimuladorPedidoTeste $simulador): PedidoExterno => $simulador->aceitar($record, (int) $data['tempo_estimado']),
                        "Pedido {$record->id_externo} aceito",
                    )),

                $this->acaoDoSimulador(SimuladorPedidoTeste::INICIAR_PREPARO, 'Iniciar preparo', Heroicon::OutlinedPlay, 'info')
                    ->action(fn (PedidoExterno $record): mixed => $this->simular(
                        fn (SimuladorPedidoTeste $simulador): PedidoExterno => $simulador->iniciarPreparo($record),
                        "Pedido {$record->id_externo} em preparo",
                    )),

                $this->acaoDoSimulador(SimuladorPedidoTeste::PRONTO, 'Pronto', Heroicon::OutlinedCheckCircle, 'success')
                    ->action(fn (PedidoExterno $record): mixed => $this->simular(
                        fn (SimuladorPedidoTeste $simulador): PedidoExterno => $simulador->pronto($record),
                        "Pedido {$record->id_externo} pronto",
                    )),

                $this->acaoDoSimulador(SimuladorPedidoTeste::RETIRADO, 'Retirado', Heroicon::OutlinedTruck, 'success')
                    ->action(fn (PedidoExterno $record): mixed => $this->simular(
                        fn (SimuladorPedidoTeste $simulador): PedidoExterno => $simulador->retirado($record),
                        "Pedido {$record->id_externo} retirado",
                    )),

                $this->acaoDoSimulador(SimuladorPedidoTeste::RECUSAR, 'Recusar', Heroicon::OutlinedXMark, 'danger')
                    ->modalHeading(fn (PedidoExterno $record): string => "Recusar o pedido {$record->id_externo}")
                    ->modalDescription('O app recebe pedido.recusado com o motivo escolhido.')
                    ->modalSubmitActionLabel('Recusar pedido')
                    ->schema(PedidoStatusActions::camposMotivo())
                    ->action(fn (PedidoExterno $record, array $data): mixed => $this->simular(
                        fn (SimuladorPedidoTeste $simulador): PedidoExterno => $simulador->recusar($record, self::motivo($data)),
                        "Pedido {$record->id_externo} recusado",
                    )),

                $this->acaoDoSimulador(SimuladorPedidoTeste::CANCELAR, 'Cancelar', Heroicon::OutlinedXCircle, 'danger')
                    ->modalHeading(fn (PedidoExterno $record): string => "Cancelar o pedido {$record->id_externo}")
                    ->modalDescription('Cancelamento feito pela loja: o app recebe pedido.cancelado com o motivo escolhido.')
                    ->modalSubmitActionLabel('Cancelar pedido')
                    ->schema(PedidoStatusActions::camposMotivo())
                    ->action(fn (PedidoExterno $record, array $data): mixed => $this->simular(
                        fn (SimuladorPedidoTeste $simulador): PedidoExterno => $simulador->cancelar($record, self::motivo($data)),
                        "Pedido {$record->id_externo} cancelado",
                    )),
            ]);
    }

    /**
     * Ação de transição do simulador: visível só quando a transição vale
     * para o status atual; sem formulário, pede confirmação.
     */
    private function acaoDoSimulador(string $acao, string $rotulo, Heroicon $icone, string $cor): Action
    {
        return Action::make($acao)
            ->label($rotulo)
            ->icon($icone)
            ->color($cor)
            ->authorize(fn (): bool => $this->podeEditarCanal())
            ->visible(fn (PedidoExterno $record): bool => SimuladorPedidoTeste::podeAplicar($acao, $record->status_externo))
            ->requiresConfirmation()
            ->modalHeading(fn (PedidoExterno $record): string => "{$rotulo}: pedido {$record->id_externo}")
            ->modalDescription('O app recebe o evento do novo status, como num pedido real.')
            ->modalSubmitActionLabel($rotulo);
    }

    /**
     * Roda a transição e notifica o resultado; a transição recusada (outra
     * pessoa ou o avanço automático mudou o pedido antes) vira aviso.
     *
     * @param  Closure(SimuladorPedidoTeste): PedidoExterno  $transicao
     */
    private function simular(Closure $transicao, string $sucesso): void
    {
        try {
            $transicao(app(SimuladorPedidoTeste::class));
        } catch (SimulacaoPedidoTesteException $erro) {
            Notification::make()->danger()->title('Não foi possível mudar o pedido')->body($erro->getMessage())->send();

            return;
        }

        Notification::make()
            ->success()
            ->title($sucesso)
            ->body(filled($this->canal()->webhook_url) ? 'O evento foi para a fila do webhook.' : 'O canal não tem webhook: o app vê o novo status pelo GET do pedido.')
            ->send();
    }

    /**
     * Motivo no formato do pedido real ("Rótulo (observação)"), que é o que o
     * `motivo` do contrato mostra.
     *
     * @param  array<string, mixed>  $data
     */
    private static function motivo(array $data): string
    {
        $rotulo = MotivoCancelamentoEnum::from((string) $data['motivo'])->label();
        $observacao = trim((string) ($data['observacao'] ?? ''));

        return $observacao !== '' ? "{$rotulo} ({$observacao})" : $rotulo;
    }

    private static function corDoStatus(string $status): string
    {
        return match ($status) {
            StatusExternoPedido::AGUARDANDO_ACEITE => 'warning',
            StatusExternoPedido::ACEITO, StatusExternoPedido::EM_PREPARO => 'info',
            StatusExternoPedido::PRONTO, StatusExternoPedido::RETIRADO, StatusExternoPedido::CONCLUIDO => 'success',
            StatusExternoPedido::RECUSADO, StatusExternoPedido::CANCELADO => 'danger',
            default => 'gray',
        };
    }

    /** Resumo dos itens traduzidos, os alertas e o payload que o app mandou. */
    private function acaoVer(): Action
    {
        return Action::make('ver')
            ->label('Ver')
            ->icon(Heroicon::OutlinedEye)
            ->color('gray')
            ->authorize(fn (): bool => Gate::allows('update', $this->canal()))
            ->modalHeading(fn (PedidoExterno $record): string => "Pedido de teste {$record->id_externo}")
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Fechar')
            ->modalWidth('3xl')
            ->schema(fn (PedidoExterno $record): array => [
                Section::make('Itens')
                    ->description('Como o ERP traduziu os itens do pedido.')
                    ->schema([
                        TextEntry::make('ver_itens')
                            ->hiddenLabel()
                            ->state(array_map(self::linhaDoResumo(...), $record->itens_resumo ?? []))
                            ->listWithLineBreaks()
                            ->bulleted()
                            ->placeholder('Sem itens.'),
                    ]),
                Section::make('Alertas')
                    ->schema([
                        TextEntry::make('ver_alertas')
                            ->hiddenLabel()
                            ->state(collect($record->alertas ?? [])->pluck('mensagem')->filter()->values()->all())
                            ->listWithLineBreaks()
                            ->bulleted()
                            ->color('warning')
                            ->placeholder('Nenhum alerta.'),
                    ]),
                Section::make('Payload enviado pelo app')
                    ->collapsible()
                    ->collapsed()
                    ->schema([
                        TextEntry::make('ver_payload')
                            ->hiddenLabel()
                            ->state(IntegracaoMensagemInfolist::json($record->payload_original))
                            ->placeholder('Sem corpo.'),
                    ]),
            ]);
    }

    /**
     * "2× Pizza Grande: Calabresa, Portuguesa + Borda catupiry — R$ 100,00 (obs.: sem cebola)".
     *
     * @param  array<string, mixed>  $linha  linha de `itens_resumo` (PedidoExterno LinhaResumo)
     */
    public static function linhaDoResumo(array $linha): string
    {
        $quantidade = (float) ($linha['quantidade'] ?? 1);
        $texto = rtrim(rtrim(number_format($quantidade, 3, ',', ''), '0'), ',').'× '.($linha['produto'] ?? '');

        if (filled($linha['sabores'] ?? null)) {
            $texto .= ': '.implode(', ', (array) $linha['sabores']);
        }

        if (filled($linha['opcoes'] ?? null)) {
            $texto .= ' + '.implode(', ', (array) $linha['opcoes']);
        }

        $texto .= ' — R$ '.number_format((float) ($linha['valor'] ?? 0), 2, ',', '.');

        if (filled($linha['observacao'] ?? null)) {
            $texto .= " (obs.: {$linha['observacao']})";
        }

        return $texto;
    }

    private function acaoSimulacaoAutomatica(): Action
    {
        return Action::make('simulacaoAutomatica')
            ->label(fn (): string => $this->canal()->simulacaoAutomaticaLigada() ? 'Simulação automática: ligada' : 'Simulação automática: desligada')
            ->icon(fn (): Heroicon => $this->canal()->simulacaoAutomaticaLigada() ? Heroicon::OutlinedPlayCircle : Heroicon::OutlinedPauseCircle)
            ->color(fn (): string => $this->canal()->simulacaoAutomaticaLigada() ? 'success' : 'gray')
            ->tooltip('Ligada, a cada minuto cada pedido de teste avança um passo sozinho (aceito em 30 min, em preparo, pronto, retirado, concluído). Com #recusar na observação, o pedido é recusado.')
            ->authorize(fn (): bool => $this->podeEditarCanal())
            ->requiresConfirmation()
            ->modalHeading(fn (): string => $this->canal()->simulacaoAutomaticaLigada() ? 'Desligar a simulação automática?' : 'Ligar a simulação automática?')
            ->modalDescription(fn (): string => $this->canal()->simulacaoAutomaticaLigada()
                ? 'Os pedidos de teste só mudam de status pelas ações desta lista.'
                : 'A cada minuto, cada pedido de teste avança um passo sozinho, e o parceiro homologa o ciclo sem alguém clicar.')
            ->modalSubmitActionLabel(fn (): string => $this->canal()->simulacaoAutomaticaLigada() ? 'Desligar' : 'Ligar')
            ->action(function (): void {
                $ligar = $this->alternarSimulacaoAutomatica();

                Notification::make()
                    ->success()
                    ->title($ligar ? 'Simulação automática ligada' : 'Simulação automática desligada')
                    ->send();
            });
    }

    /**
     * Liga ou desliga a simulação automática a partir do `configuracoes` atual
     * do banco (canal travado), e não do carregado na página: outra tela pode
     * ter mudado outra chave nesse meio tempo.
     *
     * @return bool se ficou ligada
     */
    private function alternarSimulacaoAutomatica(): bool
    {
        $ligar = DB::transaction(function (): bool {
            $canal = CanalIntegracao::withTrashed()->lockForUpdate()->findOrFail($this->canal()->getKey());
            $ligar = ! $canal->simulacaoAutomaticaLigada();

            $canal->configuracoes = [...($canal->configuracoes ?? []), CanalIntegracao::CONFIG_SIMULACAO_AUTOMATICA => $ligar];
            $canal->save();

            return $ligar;
        });

        $this->canal()->refresh();

        return $ligar;
    }

    private function acaoApagarPedidosTeste(): Action
    {
        return Action::make('apagarPedidosTeste')
            ->label('Apagar pedidos de teste')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->authorize(fn (): bool => $this->podeEditarCanal())
            ->requiresConfirmation()
            ->modalHeading('Apagar os pedidos de teste deste canal?')
            ->modalDescription('Apaga todos os pedidos de teste deste canal e os avisos deles que ainda não saíram. Os pedidos reais e as demais mensagens de integração (para o checklist e a depuração) ficam. O app passa a receber 404 ao consultar os pedidos apagados.')
            ->modalSubmitActionLabel('Apagar')
            ->action(function (): void {
                $apagados = $this->canal()->apagarPedidosTeste();

                Notification::make()->success()->title("{$apagados} pedido(s) de teste apagado(s)")->send();
            });
    }
}

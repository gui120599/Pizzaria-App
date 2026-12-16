<?php

namespace App\Filament\Resources\Vendas\Tables;

use App\Exceptions\AlteracaoVendaException;
use App\Exceptions\NfeIoException;
use App\Filament\Pages\OperarVenda;
use App\Filament\Resources\Vendas\Tables\Actions\AtualizarStatusNfeEmLoteBulkAction;
use App\Filament\Resources\Vendas\Tables\Actions\CancelarCobrancasStoneEmLoteBulkAction;
use App\Filament\Resources\Vendas\Tables\Actions\CancelarVendasEmLoteBulkAction;
use App\Filament\Resources\Vendas\Tables\Actions\EnviarNfeEmLoteBulkAction;
use App\Filament\Resources\Vendas\Tables\Actions\ExportarVendasCsvBulkAction;
use App\Models\NfEmissao;
use App\Models\StonePedido;
use App\Models\Venda;
use App\Services\AlteracaoVendaService;
use App\Services\Nfe\CompradorNfceService;
use App\Services\Nfe\NfNumeracaoService;
use App\Services\Nfe\ReenvioNfeService;
use App\Services\NfeIoService;
use App\Services\Stone\StoneRecebimentoService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

class VendasTable
{
    /** Status da NFC-e (NFe.io e tentativas locais) em português para o selo da coluna. */
    private const ROTULOS_NFE = [
        'Issued' => 'Autorizada',
        'Processing' => 'Em processamento',
        'Created' => 'Criada',
        'Error' => 'Erro',
        'Failed' => 'Erro',
        'IssueFailed' => 'Erro na emissão',
        'IssueDenied' => 'Negada',
        NfEmissao::STATUS_NUMERO_DUPLICADO => 'Número duplicado',
        NfEmissao::STATUS_FALHA_ENVIO => 'Falha no envio',
        NfEmissao::STATUS_RESERVADO => 'Número reservado',
        'Cancelled' => 'Cancelada',
        'CancelamentoSolicitado' => 'Cancelamento solicitado',
        'CancelFailed' => 'Cancelamento recusado',
    ];

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with([
                'cliente',
                'nfEmissaoAtual',
                'stonePedidos',
                'sessaoCaixa.user',
                'sessaoCaixa.caixa',
                'pagamentos.opcaoPagamento' => fn ($opcao) => $opcao->withTrashed(),
            ]))
            ->groups([self::grupoSessaoCaixa()])
            ->defaultGroup('venda_sessao_caixa_id')
            ->columns([
                TextColumn::make('id')
                    ->label('#')
                    ->numeric()
                    ->sortable(),

                TextColumn::make('sessaoCaixa.caixa.caixa_nome')
                    ->label('Caixa')
                    ->sortable()
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('cliente.cliente_nome')
                    ->label('Cliente')
                    ->sortable()
                    ->searchable()
                    ->default('—'),

                TextColumn::make('venda_valor_itens')
                    ->label('Itens')
                    ->money('BRL')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->summarize(Sum::make('sum')->money('BRL')->label('Itens')),

                TextColumn::make('venda_valor_desconto')
                    ->label('Desconto')
                    ->money('BRL')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->summarize(Sum::make('sum')->money('BRL')->label('Desconto')),

                TextColumn::make('venda_valor_total')
                    ->label('Total')
                    ->money('BRL')
                    ->sortable()
                    ->weight('bold')
                    ->summarize(Sum::make('sum')->money('BRL')->label('Total')),

                TextColumn::make('venda_valor_pago')
                    ->label('Pago')
                    ->money('BRL')
                    ->sortable()
                    ->summarize(Sum::make('sum')->money('BRL')->label('Pago')),

                TextColumn::make('operador')
                    ->label('Operador')
                    ->state(fn (Venda $record): ?string => $record->sessaoCaixa?->user?->name)
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('pagamentos')
                    ->label('Pagamentos')
                    ->state(fn (Venda $record): array => $record->pagamentos->map(function ($pagamento): string {
                        $linha = ($pagamento->opcaoPagamento?->opcaopag_nome ?? 'Forma não identificada').' — R$ '.number_format((float) $pagamento->pg_venda_valor_pagamento, 2, ',', '.');

                        return (float) $pagamento->pg_venda_valor_troco > 0
                            ? $linha.' · troco R$ '.number_format((float) $pagamento->pg_venda_valor_troco, 2, ',', '.')
                            : $linha;
                    })->all())
                    ->listWithLineBreaks()
                    ->limitList(1)
                    ->expandableLimitedList()
                    ->placeholder('—'),

                TextColumn::make('venda_status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'FINALIZADA' => 'success',
                        'CANCELADA' => 'danger',
                        default => 'warning',
                    }),

                TextColumn::make('venda_datahora_iniciada')
                    ->label('Iniciada')
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('venda_datahora_finalizada')
                    ->label('Finalizada')
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('venda_status_nfe')
                    ->label('NFC-e')
                    ->badge()
                    ->state(fn (Venda $record): string => $record->statusNfeExibicao() ?? '—')
                    ->formatStateUsing(fn (string $state): string => self::ROTULOS_NFE[$state] ?? $state)
                    ->tooltip(fn (Venda $record): ?string => self::detalheDaNota($record))
                    ->description(fn (Venda $record): ?string => filled($motivo = $record->nfEmissaoAtual?->motivo_rejeicao ?? $record->nfEmissaoAtual?->erro_envio)
                        ? Str::limit($motivo, 70)
                        : null)
                    ->wrap()
                    ->color(fn (?string $state): string => match ($state) {
                        'Issued' => 'success',
                        'Error', 'Failed', 'IssueFailed', 'IssueDenied', NfEmissao::STATUS_FALHA_ENVIO, NfEmissao::STATUS_NUMERO_DUPLICADO => 'danger',
                        'Cancelled' => 'gray',
                        'CancelamentoSolicitado' => 'warning',
                        '—' => 'gray',
                        default => 'info',
                    }),

                ViewColumn::make('itens_fiscais')
                    ->label('Itens fiscais')
                    ->view('filament.resources.vendas.itens-fiscais-coluna')
                    ->visible(fn (): bool => self::podeEmitirNfe()),

                TextColumn::make('created_at')
                    ->label('Criado em')
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('id', 'desc')
            ->filters(VendasFiltros::filtros(), layout: FiltersLayout::AboveContentCollapsible)
            ->filtersFormSchema(VendasFiltros::secoes(...))
            ->deferFilters(false)
            ->persistFiltersInSession()
            ->persistSortInSession()
            ->persistSearchInSession()
            // Antes das células: com tantas colunas, o menu de ações ficaria fora da tela à direita.
            ->recordActionsPosition(RecordActionsPosition::BeforeCells)
            ->recordActions([
                ActionGroup::make([
                    Action::make('operar')
                        ->label('Operar')
                        ->icon('heroicon-o-shopping-cart')
                        ->url(fn (Venda $record) => OperarVenda::getUrl(['venda' => $record]))
                        ->visible(fn (Venda $record) => $record->venda_status === 'INICIADA'),

                    Action::make('imprimir')
                        ->label('Comprovante de venda')
                        ->icon('heroicon-o-printer')
                        ->url(fn (Venda $record): string => route('venda.imprimir', ['id' => $record->id]))
                        ->openUrlInNewTab()
                        ->visible(fn (): bool => auth()->user()?->can('view:venda') ?? false),

                    Action::make('conferenciaFiscal')
                        ->label('Conferência fiscal')
                        ->icon('heroicon-o-clipboard-document-check')
                        ->url(fn (Venda $record): string => route('venda.conferencia_fiscal', ['id' => $record->id]))
                        ->openUrlInNewTab()
                        ->visible(fn (): bool => self::podeEmitirNfe()),

                    Action::make('imprimirDanfe')
                        ->label('DANFE')
                        ->icon('heroicon-o-printer')
                        ->url(fn (Venda $record) => route('venda.imprimir_NFE', ['id_nfe' => $record->venda_id_nfe]))
                        ->openUrlInNewTab()
                        ->visible(fn (Venda $record) => filled($record->venda_id_nfe)),

                    Action::make('enviarNfe')
                        ->label(fn (Venda $record): string => $record->nfEmissaoAtual ? 'Reenviar NFC-e' : 'Enviar NFC-e')
                        ->icon('heroicon-o-paper-airplane')
                        ->color('primary')
                        ->authorize(fn (): bool => self::podeEmitirNfe())
                        ->visible(fn (Venda $record, ReenvioNfeService $reenvio): bool => self::podeEmitirNfe() && $record->venda_status === 'FINALIZADA' && $reenvio->motivoBloqueio($record) === null)
                        ->requiresConfirmation()
                        ->modalDescription(fn (Venda $record): string => self::descricaoDoEnvio($record))
                        ->action(function (Venda $record, ReenvioNfeService $reenvio): void {
                            try {
                                $status = $reenvio->reenviar($record);
                            } catch (NfeIoException $e) {
                                Notification::make()->title('Não foi possível enviar a NFC-e')->body($e->getMessage())->danger()->send();

                                return;
                            }

                            Notification::make()->title('NFC-e enviada')->body("Status atual: {$status}. A autorização chega pela NFe.io.")->success()->send();
                        }),

                    Action::make('atualizarStatusNfe')
                        ->label('Atualizar status NFC-e')
                        ->icon('heroicon-o-arrow-path')
                        ->color('gray')
                        ->authorize(fn (): bool => self::podeEmitirNfe())
                        ->visible(fn (Venda $record, ReenvioNfeService $reenvio): bool => self::podeEmitirNfe() && $reenvio->podeAtualizarStatus($record))
                        ->action(function (Venda $record, ReenvioNfeService $reenvio): void {
                            try {
                                $status = $reenvio->atualizarStatus($record);
                            } catch (NfeIoException $e) {
                                Notification::make()->title('Não foi possível consultar a NFe.io')->body($e->getMessage())->danger()->send();

                                return;
                            }

                            $motivo = $record->fresh('nfEmissaoAtual')->nfEmissaoAtual?->motivo_rejeicao;

                            Notification::make()
                                ->title('Status da NFC-e: '.(self::ROTULOS_NFE[$status] ?? $status))
                                ->body($motivo)
                                ->when(filled($motivo), fn (Notification $n) => $n->danger()->persistent(), fn (Notification $n) => $n->success())
                                ->send();
                        }),

                    self::acaoVincularNotaAutorizada(),
                    self::acaoReemitirComNovoNumero(),

                    self::acaoAlterarVenda(),

                    Action::make('cancelarCobrancaStone')
                        ->label('Cancelar cobrança na maquininha')
                        ->icon('heroicon-o-device-phone-mobile')
                        ->color('danger')
                        ->authorize(fn (): bool => auth()->user()?->can('operar:venda') ?? false)
                        ->visible(fn (Venda $record, StoneRecebimentoService $recebimento): bool => $record->stonePedidos->contains(fn (StonePedido $cobranca): bool => $recebimento->podeCancelarNaStone($cobranca)))
                        ->requiresConfirmation()
                        ->modalDescription('Retira da lista da maquininha a cobrança aberta desta venda. A venda não é alterada.')
                        ->action(function (Venda $record, StoneRecebimentoService $recebimento): void {
                            $resultado = $recebimento->cancelarCobrancasNaStone($record->stonePedidos);

                            Notification::make()
                                ->title("{$resultado['cancelados']} cobrança(s) cancelada(s) na maquininha.")
                                ->body($resultado['recusados'] === [] ? null : implode("\n", $resultado['recusados']))
                                ->color($resultado['recusados'] === [] ? 'success' : 'warning')
                                ->send();
                        }),

                    Action::make('cancelarNfe')
                        ->label('Cancelar NFC-e')
                        ->icon('heroicon-o-x-circle')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->modalDescription('O cancelamento é enviado à NFe.io e processado de forma assíncrona — o status só reflete a confirmação real quando o webhook chegar.')
                        ->action(function (Venda $record, NfeIoService $service): void {
                            try {
                                $service->cancelar($record->venda_id_nfe);
                                $record->update(['venda_status_nfe' => 'CancelamentoSolicitado']);
                                NfEmissao::espelharStatus($record->venda_id_nfe, 'CancelamentoSolicitado');

                                Notification::make()
                                    ->title('Cancelamento solicitado')
                                    ->success()
                                    ->send();
                            } catch (NfeIoException $e) {
                                Notification::make()
                                    ->title('Não foi possível cancelar a NFC-e')
                                    ->body($e->getMessage())
                                    ->danger()
                                    ->send();
                            }
                        })
                        ->visible(fn (Venda $record) => $record->venda_status_nfe === 'Issued'),
                ])
                    ->label('Ações')
                    ->icon(Heroicon::EllipsisVertical)
                    ->tooltip('Ações da venda')
                    ->color('gray'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    EnviarNfeEmLoteBulkAction::make(),
                    AtualizarStatusNfeEmLoteBulkAction::make(),
                    ExportarVendasCsvBulkAction::make(),
                    CancelarVendasEmLoteBulkAction::make(),
                    CancelarCobrancasStoneEmLoteBulkAction::make(),
                ]),
            ]);
    }

    /** Vendas agrupadas pela sessão de caixa em que foram feitas, com subtotais pelos Sum das colunas. */
    private static function grupoSessaoCaixa(): Group
    {
        return Group::make('venda_sessao_caixa_id')
            ->label('Sessão de caixa')
            ->titlePrefixedWithLabel(false)
            ->getKeyFromRecordUsing(fn (Venda $record): string => (string) ($record->venda_sessao_caixa_id ?? ''))
            ->getTitleFromRecordUsing(fn (Venda $record): string => $record->sessaoCaixa
                ? "Sessão #{$record->sessaoCaixa->id} — ".($record->sessaoCaixa->caixa?->caixa_nome ?? 'Caixa').' — '.($record->sessaoCaixa->user?->name ?? 'Operador')
                : 'Sem sessão de caixa')
            ->getDescriptionFromRecordUsing(fn (Venda $record): ?string => $record->sessaoCaixa
                ? 'Aberta em '.$record->sessaoCaixa->sessaocaixa_data_hora_abertura?->format('d/m/Y H:i').' · '.$record->sessaoCaixa->sessaocaixa_status
                : null)
            ->orderQueryUsing(fn (Builder $query, string $direction): Builder => $query->orderBy('venda_sessao_caixa_id', $direction === 'asc' ? 'asc' : 'desc'))
            ->scopeQueryByKeyUsing(fn (Builder $query, ?string $key): Builder => blank($key)
                ? $query->whereNull('venda_sessao_caixa_id')
                : $query->where('venda_sessao_caixa_id', (int) $key))
            ->collapsible();
    }

    private static function podeEmitirNfe(): bool
    {
        return auth()->user()?->can('emitir:nfe') ?? false;
    }

    /** Último erro de envio e/ou aviso de comprador não identificado, para o tooltip da coluna. */
    private static function detalheDaNota(Venda $venda): ?string
    {
        $emissao = $venda->nfEmissaoAtual;

        return collect([
            $emissao?->motivo_rejeicao ? 'Retorno da SEFAZ: '.$emissao->motivo_rejeicao : null,
            $emissao?->erro_envio,
            $emissao?->comprador_motivo_omissao ? 'Emitida sem identificar o cliente: '.$emissao->comprador_motivo_omissao : null,
        ])->filter()->implode(' — ') ?: null;
    }

    private static function descricaoDoEnvio(Venda $venda): string
    {
        $emissao = $venda->nfEmissaoAtual;
        $linhas = [];

        if ($emissao?->motivo_rejeicao) {
            $linhas[] = 'Retorno da SEFAZ: '.$emissao->motivo_rejeicao;
        }

        if ($emissao?->erro_envio) {
            $linhas[] = 'Último erro: '.$emissao->erro_envio;
        }

        if ($venda->venda_status_nfe === 'Cancelled') {
            $linhas[] = 'A nota anterior foi cancelada: será emitida uma nova, com outro número.';
        }

        if ($venda->cliente && ($motivo = app(CompradorNfceService::class)->motivoSemIdentificacao($venda->cliente))) {
            $linhas[] = "O cadastro do cliente não está completo ({$motivo}): a nota sairá sem identificar o cliente.";
        }

        return $linhas === [] ? 'Envia a NFC-e desta venda para a NFe.io.' : implode("\n", $linhas);
    }

    /**
     * Rejeição de duplicidade: o número já está em outra nota na SEFAZ. Marca o
     * número como ocupado e reenvia a venda com o próximo número livre (ver
     * ReenvioNfeService::reemitirComNovoNumero).
     */
    private static function acaoReemitirComNovoNumero(): Action
    {
        return Action::make('reemitirComNovoNumero')
            ->label('Reemitir com novo número')
            ->icon('heroicon-o-arrow-uturn-right')
            ->color('danger')
            ->authorize(fn (): bool => self::podeEmitirNfe())
            ->visible(fn (Venda $record): bool => self::podeEmitirNfe() && (bool) $record->nfEmissaoAtual?->rejeitadaPorDuplicidade())
            ->modalHeading('Número da NFC-e já usado em outra nota')
            ->modalDescription(fn (Venda $record): HtmlString => new HtmlString(nl2br(e(self::descricaoDaDuplicidade($record)))))
            ->modalSubmitActionLabel('Reemitir com novo número')
            ->schema([
                TextInput::make('novo_ultimo_numero')
                    ->label('Avançar a numeração (opcional)')
                    ->helperText(fn (NfNumeracaoService $numeracao): string => 'Último número usado hoje: '.($numeracao->proximoNumero() - 1).'. Preencha só se os próximos números também já foram usados (numeração antiga ou outro sistema): a nota sai com este número + 1.')
                    ->integer()
                    ->minValue(1),
            ])
            ->action(function (Venda $record, array $data, ReenvioNfeService $reenvio): void {
                try {
                    $status = $reenvio->reemitirComNovoNumero($record, filled($data['novo_ultimo_numero'] ?? null) ? (int) $data['novo_ultimo_numero'] : null);
                } catch (NfeIoException $e) {
                    Notification::make()->title('Não foi possível reemitir a NFC-e')->body($e->getMessage())->danger()->send();

                    return;
                }

                $emissao = $record->fresh('nfEmissaoAtual')->nfEmissaoAtual;

                Notification::make()
                    ->title("NFC-e reenviada com o número {$emissao?->numero}")
                    ->body('Status atual: '.(self::ROTULOS_NFE[$status] ?? $status).'. A autorização chega pela NFe.io.')
                    ->success()
                    ->send();
            });
    }

    /**
     * O que os webhooks da NFe.io dizem da nota que ocupa o número: se for
     * desta própria venda, reemitir geraria uma segunda NFC-e para ela.
     *
     * @return list<string>
     */
    private static function linhasDaNotaQueOcupaONumero(Venda $venda): array
    {
        $nota = app(ReenvioNfeService::class)->notaQueOcupaONumero($venda);

        if ($nota === null) {
            return ['Essa nota não aparece nos retornos da NFe.io recebidos aqui. Antes de reemitir, consulte a chave na consulta pública de NFC-e da SEFAZ: se o valor e a data forem desta venda, ela já tem nota e não deve ser reemitida.'];
        }

        $valor = $nota['valor'] !== null ? ', valor '.self::moeda($nota['valor']) : '';
        $linhas = ["Achei a nota nos retornos da NFe.io: id {$nota['invoice_id']}, status {$nota['status']}{$valor}, recebida em {$nota['recebido_em']?->format('d/m/Y H:i')}."];

        $linhas[] = match (true) {
            $nota['venda_id'] === $venda->id => 'Ela é desta própria venda (a 1ª tentativa foi autorizada). Use "Vincular nota já autorizada" e não reemita.',
            $nota['venda_id'] !== null => "Ela é da venda #{$nota['venda_id']}: o número é de outra venda, então pode reemitir esta com novo número.",
            default => 'Ela não está ligada a nenhuma venda: provavelmente é a 1ª tentativa desta. Se o valor for '.self::moeda((float) $venda->venda_valor_total).', use "Vincular nota já autorizada" e não reemita.',
        };

        return $linhas;
    }

    /**
     * A SEFAZ recusou por duplicidade, mas a nota que ocupa o número é desta
     * venda: liga a venda a ela em vez de emitir outra.
     */
    private static function acaoVincularNotaAutorizada(): Action
    {
        return Action::make('vincularNotaAutorizada')
            ->label('Vincular nota já autorizada')
            ->icon('heroicon-o-link')
            ->color('success')
            ->authorize(fn (): bool => self::podeEmitirNfe())
            ->visible(fn (Venda $record): bool => self::podeEmitirNfe() && app(ReenvioNfeService::class)->notaQueOcupaONumero($record) !== null)
            ->requiresConfirmation()
            ->modalHeading('Usar a NFC-e já autorizada com este número')
            ->modalDescription(fn (Venda $record): HtmlString => new HtmlString(nl2br(e(implode("\n", [
                ...self::linhasDaNotaQueOcupaONumero($record),
                'Ao confirmar, a venda passa a apontar para essa nota (autorizada) e nenhuma nota nova é emitida. Use só se a nota for desta venda.',
            ])))))
            ->modalSubmitActionLabel('Vincular nota')
            ->action(function (Venda $record, ReenvioNfeService $reenvio): void {
                $nota = $reenvio->notaQueOcupaONumero($record);

                try {
                    if ($nota === null) {
                        throw new NfeIoException('A nota que ocupa o número não foi encontrada.');
                    }

                    $reenvio->vincularNotaAutorizada($record, $nota['invoice_id']);
                } catch (NfeIoException $e) {
                    Notification::make()->title('Não foi possível vincular a nota')->body($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title('Venda ligada à NFC-e autorizada')->success()->send();
            });
    }

    private static function moeda(float $valor): string
    {
        return 'R$ '.number_format($valor, 2, ',', '.');
    }

    private static function descricaoDaDuplicidade(Venda $venda): string
    {
        $emissao = $venda->nfEmissaoAtual;
        $linhas = ["A SEFAZ recusou a NFC-e nº {$emissao?->numero} (série {$emissao?->serie}) porque já existe outra nota com esse número."];

        if ($chave = $emissao?->chaveDaDuplicidade()) {
            $linhas[] = "Chave da nota que já ocupa o número: {$chave}.";
        }

        // Antes da numeração própria, o número da NFC-e era o id da venda.
        $vendaDaNumeracaoAntiga = $emissao
            ? Venda::query()->whereKey($emissao->numero)->whereKeyNot($venda->id)->where('venda_status_nfe', NfEmissao::STATUS_AUTORIZADA)->first()
            : null;

        if ($vendaDaNumeracaoAntiga) {
            $linhas[] = "Provável origem: a venda #{$vendaDaNumeracaoAntiga->id} teve NFC-e autorizada com esse número na numeração antiga (número = id da venda).";
        }

        $linhas = [...$linhas, ...self::linhasDaNotaQueOcupaONumero($venda)];
        $linhas[] = 'Ao confirmar, o número fica marcado como ocupado e a venda é reenviada com o próximo número livre.';

        return implode("\n", $linhas);
    }

    private static function podeAlterarVenda(): bool
    {
        return auth()->user()?->can('alterar_finalizada:venda') ?? false;
    }

    /**
     * Reabre a venda finalizada no PDV (OperarVenda) para alterar tudo: itens,
     * cliente e pagamentos. Venda já em alteração só continua de onde parou.
     */
    private static function acaoAlterarVenda(): Action
    {
        return Action::make('alterarVenda')
            ->label(fn (Venda $record): string => $record->alteracaoAberta ? 'Continuar alteração' : 'Alterar venda')
            ->icon('heroicon-o-pencil-square')
            ->color('warning')
            ->visible(fn (Venda $record): bool => self::podeAlterarVenda() && ($record->venda_status === 'FINALIZADA' || (bool) $record->alteracaoAberta))
            ->authorize(fn (): bool => self::podeAlterarVenda())
            ->disabled(fn (Venda $record): bool => ! $record->alteracaoAberta && app(AlteracaoVendaService::class)->motivoBloqueio($record) !== null)
            ->tooltip(fn (Venda $record): ?string => $record->alteracaoAberta ? null : app(AlteracaoVendaService::class)->motivoBloqueio($record))
            ->url(fn (Venda $record): ?string => $record->alteracaoAberta ? OperarVenda::getUrl(['venda' => $record]) : null)
            ->modalHeading(fn (Venda $record): string => "Alterar venda #{$record->id}")
            ->modalDescription('A venda volta para a Nova Venda: o caixa, o estoque e o título a receber desta venda são desfeitos até você finalizar de novo. Se desistir, "Descartar alterações" restaura tudo como estava (exceto itens divididos durante a alteração).')
            ->modalSubmitActionLabel('Reabrir e alterar')
            ->schema([
                Textarea::make('motivo')
                    ->label('Motivo da alteração')
                    ->placeholder('Ex.: item lançado errado, cliente trocado, forma de pagamento incorreta')
                    ->required()
                    ->minLength(5)
                    ->rows(2),
            ])
            ->action(function (Venda $record, array $data, AlteracaoVendaService $alteracao, $livewire): void {
                try {
                    $alteracao->reabrir($record, $data['motivo']);
                } catch (AlteracaoVendaException $e) {
                    Notification::make()->title('Não foi possível reabrir a venda')->body($e->getMessage())->danger()->send();

                    return;
                }

                $livewire->redirect(OperarVenda::getUrl(['venda' => $record]));
            });
    }
}

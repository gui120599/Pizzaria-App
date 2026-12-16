<?php

namespace App\Filament\Resources\NotasFiscais\Tables;

use App\Exceptions\NfeIoException;
use App\Filament\Resources\Vendas\Tables\Actions\ConferirNfceNaSefazAction;
use App\Filament\Resources\Vendas\Tables\VendasTable;
use App\Models\NfEmissao;
use App\Services\Nfe\ReenvioNfeService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class NotasFiscaisTable
{
    /** Situações do filtro, cada uma com os status de nf_emissoes que reúne. */
    public const SITUACOES = [
        'autorizada' => ['rotulo' => 'Autorizada', 'status' => [NfEmissao::STATUS_AUTORIZADA]],
        'rejeitada' => ['rotulo' => 'Rejeitada / erro', 'status' => NfEmissao::STATUS_COM_ERRO],
        'processando' => ['rotulo' => 'Em processamento', 'status' => ['Processing', 'Created', 'None', NfEmissao::STATUS_RESERVADO]],
        'falha_envio' => ['rotulo' => 'Falha no envio', 'status' => [NfEmissao::STATUS_FALHA_ENVIO]],
        'cancelada' => ['rotulo' => 'Cancelada', 'status' => ['Cancelled', 'CancelamentoSolicitado', 'CancelFailed']],
        'duplicado' => ['rotulo' => 'Número duplicado', 'status' => [NfEmissao::STATUS_NUMERO_DUPLICADO]],
    ];

    public static function configure(Table $table): Table
    {
        return $table
            ->query(NfEmissao::query()->with('venda'))
            ->description(fn (): string => self::resumoDasLacunas())
            ->columns([
                TextColumn::make('numero')
                    ->label('Nº')
                    ->sortable()
                    ->searchable()
                    ->weight('bold'),

                TextColumn::make('serie')
                    ->label('Série')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('status')
                    ->label('Situação')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => VendasTable::ROTULOS_NFE[$state] ?? $state)
                    ->color(fn (string $state): string => match (true) {
                        $state === NfEmissao::STATUS_AUTORIZADA => 'success',
                        in_array($state, [...NfEmissao::STATUS_COM_ERRO, NfEmissao::STATUS_FALHA_ENVIO], true) => 'danger',
                        in_array($state, ['Cancelled', NfEmissao::STATUS_NUMERO_DUPLICADO], true) => 'gray',
                        default => 'warning',
                    })
                    ->description(fn (NfEmissao $record): ?string => filled($motivo = $record->motivo_rejeicao ?? $record->erro_envio)
                        ? Str::limit($motivo, 90)
                        : null)
                    ->tooltip(fn (NfEmissao $record): ?string => $record->motivo_rejeicao ?? $record->erro_envio)
                    ->wrap(),

                TextColumn::make('venda_id')
                    ->label('Venda')
                    ->formatStateUsing(fn (int $state): string => "#{$state}")
                    ->searchable()
                    ->sortable(),

                TextColumn::make('venda.venda_datahora_finalizada')
                    ->label('Venda finalizada')
                    ->dateTime('d/m/Y H:i'),

                TextColumn::make('venda.venda_valor_total')
                    ->label('Valor')
                    ->money('BRL')
                    ->alignEnd(),

                TextColumn::make('enviada_em')
                    ->label('Enviada em')
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('autorizada_em')
                    ->label('Autorizada em')
                    ->dateTime('d/m/Y H:i')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('chave_acesso')
                    ->label('Chave de acesso')
                    ->fontFamily('mono')
                    ->copyable()
                    ->searchable()
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('decisao_envio')
                    ->label('Envio')
                    ->formatStateUsing(fn (string $state): string => $state === NfEmissao::DECISAO_MANUAL ? 'Manual' : 'Automático')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('numero', 'desc')
            ->filters([
                SelectFilter::make('situacao')
                    ->label('Situação')
                    ->multiple()
                    ->options(array_map(fn (array $situacao): string => $situacao['rotulo'], self::SITUACOES))
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        filled($data['values'] ?? null),
                        fn (Builder $query): Builder => $query->whereIn('status', collect($data['values'])->flatMap(fn (string $chave): array => self::SITUACOES[$chave]['status'] ?? [])->all()),
                    )),

                Filter::make('numero_aberto')
                    ->label('Só números sem nota autorizada (lacunas)')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereNotIn('status', NfEmissao::STATUS_NUMERO_CONSUMIDO)),

                Filter::make('periodo')
                    ->schema([
                        DatePicker::make('de')->label('Venda de'),
                        DatePicker::make('ate')->label('até'),
                    ])
                    ->columns(2)
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['de'] ?? null, fn (Builder $query, string $data): Builder => $query->whereDate('created_at', '>=', $data))
                        ->when($data['ate'] ?? null, fn (Builder $query, string $data): Builder => $query->whereDate('created_at', '<=', $data)))
                    ->indicateUsing(fn (array $data): ?string => filled($data['de'] ?? null) || filled($data['ate'] ?? null)
                        ? 'Período: '.($data['de'] ?? '…').' a '.($data['ate'] ?? '…')
                        : null),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('atualizarStatus')
                        ->label('Atualizar status (NFe.io)')
                        ->icon('heroicon-o-arrow-path')
                        ->visible(fn (NfEmissao $record): bool => self::ehNotaAtualDaVenda($record) && app(ReenvioNfeService::class)->podeAtualizarStatus($record->venda))
                        ->action(function (NfEmissao $record, ReenvioNfeService $reenvio): void {
                            try {
                                $status = $reenvio->atualizarStatus($record->venda);
                            } catch (NfeIoException $e) {
                                Notification::make()->title('Não foi possível consultar a NFe.io')->body($e->getMessage())->danger()->send();

                                return;
                            }

                            $motivo = $record->fresh()?->motivo_rejeicao;

                            Notification::make()
                                ->title('Situação na NFe.io: '.(VendasTable::ROTULOS_NFE[$status] ?? $status))
                                ->body($motivo)
                                ->{$motivo ? 'danger' : 'success'}()
                                ->send();
                        }),

                    ConferirNfceNaSefazAction::make(fn (NfEmissao $record): ?NfEmissao => self::ehNotaAtualDaVenda($record) ? $record : null),

                    Action::make('danfe')
                        ->label('DANFE (NFe.io)')
                        ->icon('heroicon-o-document-arrow-down')
                        ->url(fn (NfEmissao $record): string => route('venda.imprimir_NFE', ['id_nfe' => $record->nfeio_id]))
                        ->openUrlInNewTab()
                        ->visible(fn (NfEmissao $record): bool => $record->status === NfEmissao::STATUS_AUTORIZADA && filled($record->nfeio_id)),

                    Action::make('conferenciaFiscal')
                        ->label('Conferência fiscal')
                        ->icon('heroicon-o-clipboard-document-check')
                        ->url(fn (NfEmissao $record): string => route('venda.conferencia_fiscal', ['id' => $record->venda_id]))
                        ->openUrlInNewTab(),

                    Action::make('comprovante')
                        ->label('Comprovante de venda')
                        ->icon('heroicon-o-printer')
                        ->url(fn (NfEmissao $record): string => route('venda.imprimir', ['id' => $record->venda_id]))
                        ->openUrlInNewTab()
                        ->visible(fn (): bool => auth()->user()?->can('view:venda') ?? false),
                ]),
            ]);
    }

    /** Só a emissão mais recente da venda é a nota "viva": as anteriores ficaram para trás (ex.: número duplicado). */
    private static function ehNotaAtualDaVenda(NfEmissao $emissao): bool
    {
        return $emissao->venda !== null
            && ! NfEmissao::where('venda_id', $emissao->venda_id)->whereKeyNot($emissao->id)->where('id', '>', $emissao->id)->exists();
    }

    private static function resumoDasLacunas(): string
    {
        $abertos = NfEmissao::query()->whereNotIn('status', NfEmissao::STATUS_NUMERO_CONSUMIDO)->count();
        $ultimo = NfEmissao::query()->max('numero');

        if ($abertos === 0) {
            return "Todos os números até o {$ultimo} têm nota autorizada ou cancelada.";
        }

        return "{$abertos} número(s) sem nota autorizada: cada um aparece como salto na numeração da SEFAZ até a venda ser corrigida e reenviada (mesmo número). Use o filtro \"Só números sem nota autorizada\".";
    }
}

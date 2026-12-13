<?php

namespace App\Filament\Resources\RepassesApps\RelationManagers;

use App\Enums\SituacaoItemRepasse;
use App\Enums\TratamentoItemRepasse;
use App\Exceptions\RepasseAppException;
use App\Filament\Resources\RepassesApps\Support\AcoesRepasse;
use App\Models\IntegracaoRepasse;
use App\Models\IntegracaoRepasseItem;
use App\Services\Integracao\Repasses\MontadorRepasse;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\On;

/**
 * Linhas do repasse (D59): o pedido como o app informou ao lado da venda no
 * ERP, com a situação e o tratamento. No rascunho, cada divergência se trata
 * aqui: "Aceitar como ajuste", "Tirar do repasse" ou "Desfazer"
 * (MontadorRepasse). Exige `update` no repasse.
 */
class ItensRelationManager extends RelationManager
{
    protected static string $relationship = 'itens';

    protected static ?string $title = 'Linhas do repasse';

    protected static ?string $modelLabel = 'linha';

    protected static ?string $pluralModelLabel = 'linhas';

    /**
     * Carregado junto com a página: as ações do cabeçalho disparam
     * AcoesRepasse::EVENTO, e um relation manager ainda não carregado (lazy)
     * respondia 500 por acessar a tabela antes de ela existir.
     */
    protected static bool $isLazy = false;

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return Gate::allows('view', $ownerRecord);
    }

    /** As ações de tratamento ficam na página de visualização do repasse. */
    public function isReadOnly(): bool
    {
        return false;
    }

    #[On(AcoesRepasse::EVENTO)]
    public function atualizarLinhas(): void
    {
        $this->getOwnerRecord()->refresh();
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('pedidoExterno'))
            ->defaultSort('id')
            ->paginated([25, 50, 100, 'all'])
            ->columns([
                TextColumn::make('situacao')
                    ->label('Situação')
                    ->badge()
                    ->color(fn (SituacaoItemRepasse $state): string => $state->cor())
                    ->formatStateUsing(fn (IntegracaoRepasseItem $record): string => $record->rotuloSituacao())
                    ->description(fn (IntegracaoRepasseItem $record): ?string => $record->justificativa),

                TextColumn::make('id_externo')
                    ->label('Pedido no app')
                    ->searchable(),

                TextColumn::make('pedidoExterno.pedido_id')
                    ->label('Pedido no ERP')
                    ->formatStateUsing(fn (int|string $state): string => "#{$state}")
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('valor_venda')
                    ->label('Venda no ERP')
                    ->money('BRL')
                    ->placeholder('—')
                    ->alignEnd(),

                TextColumn::make('valor_bruto')
                    ->label('Bruto do app')
                    ->money('BRL')
                    ->placeholder('—')
                    ->alignEnd(),

                TextColumn::make('valor_comissao')
                    ->label('Comissão')
                    ->money('BRL')
                    ->placeholder('—')
                    ->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('comissao_prevista')
                    ->label('Comissão prevista')
                    ->money('BRL')
                    ->placeholder('—')
                    ->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('valor_liquido')
                    ->label('Líquido')
                    ->money('BRL')
                    ->placeholder('—')
                    ->alignEnd(),

                TextColumn::make('tratamento')
                    ->label('Tratamento')
                    ->badge()
                    ->state(fn (IntegracaoRepasseItem $record): ?string => $record->tratamento?->label() ?? ($record->ehArredondamento() ? 'Arredondamento automático' : null))
                    ->color(fn (IntegracaoRepasseItem $record): string => $record->tratamento === TratamentoItemRepasse::REMOVIDO ? 'gray' : 'info')
                    ->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('situacao')
                    ->label('Situação')
                    ->options(collect(SituacaoItemRepasse::cases())
                        ->mapWithKeys(fn (SituacaoItemRepasse $situacao): array => [$situacao->value => $situacao->label()])
                        ->all()),
            ])
            ->headerActions([])
            ->recordActions([
                ActionGroup::make([
                    $this->acaoDeTratamento('aceitarAjuste', 'Aceitar como ajuste', Heroicon::OutlinedCheck, 'info')
                        ->visible(fn (IntegracaoRepasseItem $record): bool => $this->repasseEmRascunho() && $record->divergenteSemTratamento())
                        ->modalDescription(fn (IntegracaoRepasseItem $record): string => self::descricaoAjuste($record))
                        ->schema(fn (IntegracaoRepasseItem $record): array => $record->situacao === SituacaoItemRepasse::JA_REPASSADO ? [
                            Textarea::make('justificativa')
                                ->label('Justificativa')
                                ->helperText('Por que aceitar de novo um pedido já repassado (por exemplo, "o app pagou de novo").')
                                ->required()
                                ->minLength(MontadorRepasse::JUSTIFICATIVA_MINIMA)
                                ->maxLength(500)
                                ->rows(2),
                        ] : [])
                        ->action($this->tratar(fn (MontadorRepasse $montador, IntegracaoRepasseItem $item, array $data) => $montador->tratar($item, TratamentoItemRepasse::AJUSTE, $data['justificativa'] ?? null), 'Diferença aceita como ajuste')),

                    $this->acaoDeTratamento('tirarDoRepasse', 'Tirar do repasse', Heroicon::OutlinedMinusCircle, 'warning')
                        ->visible(fn (IntegracaoRepasseItem $record): bool => $this->repasseEmRascunho() && $record->tratamento === null && ! $record->ehDiferencaDeTotal())
                        ->modalDescription('A linha deixa de contar nos totais e o pedido fica pendente para o próximo repasse.')
                        ->action($this->tratar(fn (MontadorRepasse $montador, IntegracaoRepasseItem $item) => $montador->tratar($item, 'remover'), 'Linha tirada do repasse')),

                    $this->acaoDeTratamento('desfazerTratamento', 'Desfazer', Heroicon::OutlinedArrowUturnLeft, 'gray')
                        ->visible(fn (IntegracaoRepasseItem $record): bool => $this->repasseEmRascunho() && $record->tratamento !== null)
                        ->modalDescription('A linha volta à situação da conferência.')
                        ->action($this->tratar(fn (MontadorRepasse $montador, IntegracaoRepasseItem $item) => $montador->desfazerTratamento($item), 'Tratamento desfeito')),
                ])
                    ->label('Tratar')
                    ->icon(Heroicon::OutlinedEllipsisVertical)
                    ->tooltip('Tratar a linha'),
            ]);
    }

    private function acaoDeTratamento(string $nome, string $rotulo, Heroicon $icone, string $cor): Action
    {
        return Action::make($nome)
            ->label($rotulo)
            ->icon($icone)
            ->color($cor)
            ->authorize(fn (): bool => Gate::allows('update', $this->getOwnerRecord()))
            ->requiresConfirmation()
            ->modalHeading(fn (IntegracaoRepasseItem $record): string => "{$rotulo}: {$record->id_externo}");
    }

    /**
     * @param  Closure(MontadorRepasse, IntegracaoRepasseItem, array<string, mixed>): mixed  $operacao
     */
    private function tratar(Closure $operacao, string $titulo): Closure
    {
        return function (IntegracaoRepasseItem $record, Action $action, array $data) use ($operacao, $titulo): void {
            try {
                $operacao(app(MontadorRepasse::class), $record, $data);
            } catch (RepasseAppException $erro) {
                Notification::make()->danger()->title('Não foi possível tratar a linha')->body($erro->getMessage())->send();
                $action->halt();
            }

            Notification::make()->success()->title($titulo)->send();
            $this->dispatch(AcoesRepasse::EVENTO);
        };
    }

    private function repasseEmRascunho(): bool
    {
        /** @var IntegracaoRepasse $repasse */
        $repasse = $this->getOwnerRecord();

        return $repasse->ehRascunho();
    }

    /** O que entra como ajuste: bruto do app − venda do ERP (ou o bruto inteiro, sem venda). */
    private static function descricaoAjuste(IntegracaoRepasseItem $item): string
    {
        $diferenca = $item->valor_bruto === null ? 0.0 : round((float) $item->valor_bruto - (float) $item->valor_venda, 2);
        $valor = 'R$ '.number_format(abs($diferenca), 2, ',', '.');

        if ($item->situacao === SituacaoItemRepasse::JA_REPASSADO) {
            return "Este pedido já entrou no repasse #{$item->repasse_anterior_id}. O normal é tirá-lo do repasse: aceite só se o app pagou de novo, e escreva o motivo. "
                .($diferenca >= 0 ? "{$valor} entram como receita (ajuste de repasse) na confirmação." : "{$valor} saem como despesa (ajuste de repasse) na confirmação.");
        }

        return $diferenca >= 0
            ? "A diferença de {$valor} a favor da loja entra como receita (ajuste de repasse) na confirmação."
            : "A diferença de {$valor} contra a loja entra como despesa (ajuste de repasse) na confirmação.";
    }
}

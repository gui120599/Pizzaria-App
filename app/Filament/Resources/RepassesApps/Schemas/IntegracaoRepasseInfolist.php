<?php

namespace App\Filament\Resources\RepassesApps\Schemas;

use App\Enums\Financeiro\TipoMovimentacao;
use App\Enums\ModoRepasseApp;
use App\Enums\StatusRepasseApp;
use App\Filament\Resources\Lancamentos\LancamentoResource;
use App\Filament\Resources\RepassesApps\Tables\IntegracaoRepassesTable;
use App\Models\IntegracaoRepasse;
use App\Models\Lancamento;
use App\Models\MovimentacaoFinanceira;
use App\Models\PedidoExterno;
use App\Services\Integracao\Repasses\ConfirmacaoRepasse;
use App\Services\Integracao\Repasses\MontadorRepasse;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/**
 * Página do repasse: dados e valores do extrato; no rascunho, a conferência
 * (divergências, soma, avisos e pendências da confirmação); no confirmado,
 * a transferência, o saldo da conta "A receber" e os títulos gerados; no
 * estornado, o motivo, quem estornou e quando.
 */
class IntegracaoRepasseInfolist
{
    /** Quantos ids de pedido pendente mostrar no card da conferência. */
    private const IDS_PENDENTES = 10;

    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Repasse')
                ->icon('heroicon-o-arrows-right-left')
                ->columns(4)
                ->columnSpanFull()
                ->schema([
                    TextEntry::make('canal.nome')->label('Canal'),
                    TextEntry::make('periodo')
                        ->label('Período dos pedidos')
                        ->state(fn (IntegracaoRepasse $record): string => IntegracaoRepassesTable::periodo($record)),
                    TextEntry::make('modo')
                        ->label('Modo')
                        ->formatStateUsing(fn (ModoRepasseApp $state): string => $state->label()),
                    TextEntry::make('status')
                        ->label('Status')
                        ->badge()
                        ->color(fn (StatusRepasseApp $state): string => $state->cor())
                        ->formatStateUsing(fn (StatusRepasseApp $state): string => $state->label()),
                    TextEntry::make('data_credito')->label('Data do crédito')->date('d/m/Y')->placeholder('—'),
                    TextEntry::make('contaDestino.nome')->label('Conta de destino')->placeholder('—'),
                    TextEntry::make('arquivo')
                        ->label('Planilha')
                        ->state(fn (IntegracaoRepasse $record): ?string => filled($record->arquivo) ? 'Anexada (botão "Baixar planilha")' : null)
                        ->placeholder('—'),
                ]),

            Section::make('Valores do extrato')
                ->icon('heroicon-o-banknotes')
                ->columns(6)
                ->columnSpanFull()
                ->schema([
                    TextEntry::make('valor_bruto_informado')->label('Bruto do app')->money('BRL')->placeholder('—'),
                    TextEntry::make('valor_ajustes')->label('Ajustes aceitos')->money('BRL')
                        ->helperText('Positivo = a favor da loja.'),
                    TextEntry::make('valor_bruto')->label('Bruto conferido')->money('BRL')
                        ->helperText('Bruto do app − ajustes.'),
                    TextEntry::make('valor_comissao')->label('Comissão')->money('BRL'),
                    TextEntry::make('valor_taxas')->label('Outras taxas')->money('BRL'),
                    TextEntry::make('valor_liquido')->label('Líquido')->money('BRL')->weight('bold'),
                ]),

            Section::make('Conferência')
                ->icon('heroicon-o-clipboard-document-check')
                ->description('Trate cada divergência na tabela de linhas abaixo: aceite como ajuste ou tire do repasse.')
                ->columns(3)
                ->columnSpanFull()
                ->visible(fn (IntegracaoRepasse $record): bool => $record->ehRascunho())
                ->schema([
                    TextEntry::make('divergencias')
                        ->label('Divergências sem tratamento')
                        ->state(fn (IntegracaoRepasse $record): int => $record->itens()->get()->filter->divergenteSemTratamento()->count())
                        ->badge()
                        ->color(fn (int $state): string => $state > 0 ? 'danger' : 'success'),
                    TextEntry::make('pedidos_pendentes')
                        ->label('Pedidos do período que ficam para o próximo repasse')
                        ->state(fn (IntegracaoRepasse $record): string => self::resumoDosPendentes(self::pedidosForaDoRepasse($record))),
                    TextEntry::make('soma')
                        ->label('Soma')
                        ->state(fn (IntegracaoRepasse $record): string => self::soma($record)),
                    TextEntry::make('avisos')
                        ->label('Avisos')
                        ->state(fn (IntegracaoRepasse $record): array => app(MontadorRepasse::class)->avisos($record->loadMissing('itens')))
                        ->listWithLineBreaks()
                        ->bulleted()
                        ->color('warning')
                        ->placeholder('Nenhum.')
                        ->columnSpanFull(),
                    TextEntry::make('pendencias')
                        ->label('Pendências para confirmar')
                        ->state(fn (IntegracaoRepasse $record): array => app(ConfirmacaoRepasse::class)->pendencias($record))
                        ->listWithLineBreaks()
                        ->bulleted()
                        ->color('danger')
                        ->placeholder('Nenhuma: o repasse pode ser confirmado.')
                        ->columnSpanFull(),
                ]),

            Section::make('Confirmação')
                ->icon('heroicon-o-check-badge')
                ->columns(3)
                ->columnSpanFull()
                ->visible(fn (IntegracaoRepasse $record): bool => ! $record->ehRascunho())
                ->schema([
                    TextEntry::make('confirmadoPor.name_first')->label('Confirmado por')->placeholder('—'),
                    TextEntry::make('confirmado_em')->label('Em')->dateTime('d/m/Y H:i')->placeholder('—'),
                    TextEntry::make('transferencia')
                        ->label('Transferência do líquido')
                        ->state(fn (IntegracaoRepasse $record): string => self::transferencia($record)),
                    TextEntry::make('saldo_a_receber')
                        ->label('Conta "A receber" depois do repasse')
                        ->state(fn (IntegracaoRepasse $record): string => self::saldo($record))
                        ->visible(fn (IntegracaoRepasse $record): bool => $record->status === StatusRepasseApp::CONFIRMADO)
                        ->columnSpanFull(),
                ]),

            Section::make('Estorno')
                ->icon('heroicon-o-arrow-uturn-left')
                ->columns(3)
                ->columnSpanFull()
                ->visible(fn (IntegracaoRepasse $record): bool => $record->status === StatusRepasseApp::ESTORNADO)
                ->schema([
                    TextEntry::make('motivo_estorno')->label('Motivo')->columnSpanFull(),
                    TextEntry::make('estornadoPor.name_first')->label('Estornado por')->placeholder('—'),
                    TextEntry::make('estornado_em')->label('Em')->dateTime('d/m/Y H:i')->placeholder('—'),
                ]),

            Section::make('Lançamentos gerados')
                ->icon('heroicon-o-document-text')
                ->description('Títulos já pagos na conta "A receber" do app, na data do crédito. No estorno, ficam cancelados.')
                ->columnSpanFull()
                ->visible(fn (IntegracaoRepasse $record): bool => ! $record->ehRascunho())
                ->schema([
                    RepeatableEntry::make('lancamentos')
                        ->hiddenLabel()
                        ->columns(4)
                        ->placeholder('Nenhum título (sem comissão, taxas ou ajustes).')
                        ->schema([
                            TextEntry::make('descricao')
                                ->label('Título')
                                ->url(fn (Lancamento $record): ?string => LancamentoResource::canViewAny()
                                    ? LancamentoResource::getUrl('index', ['search' => "repasse #{$record->integracao_repasse_id} ("])
                                    : null)
                                ->columnSpan(2),
                            TextEntry::make('valor')->label('Valor')->money('BRL'),
                            TextEntry::make('status')->label('Status')->badge(),
                        ]),
                ]),
        ]);
    }

    /**
     * Ids do app dos pedidos do período, sem repasse, que nenhuma linha deste
     * rascunho marca (ficam para o próximo repasse).
     *
     * @return list<string>
     */
    public static function pedidosForaDoRepasse(IntegracaoRepasse $repasse): array
    {
        $marcados = $repasse->itens()->get()->filter->marcaPedido()->pluck('pedido_externo_id')->all();

        return app(MontadorRepasse::class)
            ->pedidosDoPeriodo($repasse->canal, $repasse->periodo_inicio, $repasse->periodo_fim)
            ->reject(fn (PedidoExterno $pedidoExterno): bool => in_array($pedidoExterno->id, $marcados, true))
            ->map(fn (PedidoExterno $pedidoExterno): string => (string) $pedidoExterno->id_externo)
            ->values()
            ->all();
    }

    /**
     * Quantidade e os ids do app (até IDS_PENDENTES, depois "e mais N").
     *
     * @param  list<string>  $ids
     */
    public static function resumoDosPendentes(array $ids): string
    {
        if ($ids === []) {
            return 'Nenhum.';
        }

        $resto = count($ids) - self::IDS_PENDENTES;
        $lista = implode(', ', array_slice($ids, 0, self::IDS_PENDENTES));

        return count($ids).': '.($resto > 0 ? "{$lista} e mais {$resto}" : $lista).'.';
    }

    /** A conta da D60 com os valores do repasse: bruto − comissão − taxas + ajustes × líquido. */
    public static function soma(IntegracaoRepasse $repasse): string
    {
        $soma = self::centavos($repasse->valor_bruto) - self::centavos($repasse->valor_comissao) - self::centavos($repasse->valor_taxas) + self::centavos($repasse->valor_ajustes);
        $liquido = self::centavos($repasse->valor_liquido);

        return sprintf(
            'Bruto − comissão − taxas ± ajustes = R$ %s; líquido R$ %s (%s).',
            self::moeda($soma / 100),
            self::moeda($liquido / 100),
            $soma === $liquido ? 'fecha' : 'não fecha',
        );
    }

    private static function centavos(mixed $valor): int
    {
        return (int) round((float) $valor * 100);
    }

    /** A transferência da "A receber" para a conta de destino, e se foi estornada. */
    public static function transferencia(IntegracaoRepasse $repasse): string
    {
        if ($repasse->transferencia_uuid === null) {
            return '—';
        }

        $movimentos = MovimentacaoFinanceira::query()
            ->where('transferencia_uuid', $repasse->transferencia_uuid)
            ->whereNull('estorno_de_id')
            ->with('conta')
            ->get();
        $saida = $movimentos->firstWhere('tipo', TipoMovimentacao::Saida);
        $entrada = $movimentos->firstWhere('tipo', TipoMovimentacao::Entrada);

        if ($saida === null) {
            return '—';
        }

        $texto = sprintf(
            'R$ %s de %s para %s em %s',
            self::moeda((float) $saida->valor),
            $saida->conta?->nome ?? '—',
            $entrada?->conta?->nome ?? '—',
            $saida->data_movimento?->format('d/m/Y') ?? '—',
        );

        return $saida->estorno()->exists() ? $texto.' (estornada).' : $texto.'.';
    }

    /** Saldo da conta "A receber" × bruto dos pedidos ainda não repassados (D60). */
    public static function saldo(IntegracaoRepasse $repasse): string
    {
        $saldo = app(ConfirmacaoRepasse::class)->saldoAReceber($repasse->canal);

        if ($saldo->saldo === null) {
            return 'A forma do canal não tem conta financeira.';
        }

        $texto = sprintf(
            'Saldo R$ %s; pedidos ainda não repassados: %d, R$ %s.',
            self::moeda($saldo->saldo),
            $saldo->pedidosPendentes,
            self::moeda($saldo->brutoPendente),
        );

        return abs((float) $saldo->diferenca) < 0.005
            ? $texto.' Confere.'
            : $texto.' Diferença de R$ '.self::moeda((float) $saldo->diferenca).': confira as sessões ainda não contabilizadas e os lançamentos manuais na conta.';
    }

    private static function moeda(float $valor): string
    {
        return number_format($valor, 2, ',', '.');
    }
}

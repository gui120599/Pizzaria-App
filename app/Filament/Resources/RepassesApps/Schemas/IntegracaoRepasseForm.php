<?php

namespace App\Filament\Resources\RepassesApps\Schemas;

use App\Enums\ModoRepasseApp;
use App\Filament\Resources\CanaisIntegracao\Schemas\CanalIntegracaoForm;
use App\Filament\Resources\RepassesApps\IntegracaoRepasseResource;
use App\Filament\Resources\RepassesApps\Support\ExtratoDoRepasse;
use App\Models\CanalIntegracao;
use App\Models\IntegracaoRepasse;
use App\Services\Integracao\Repasses\MontadorRepasse;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\Wizard\Step;
use Leandrocfe\FilamentPtbrFormFields\Money;
use Throwable;

/**
 * Campos do novo repasse (Wizard da CreateIntegracaoRepasse) e da etapa
 * "Extrato", reaproveitada pelo "Refazer conferência" da página do repasse.
 */
class IntegracaoRepasseForm
{
    /** Tipos aceitos na planilha do app (o CSV às vezes chega como texto ou Excel antigo). */
    public const TIPOS_PLANILHA = [
        'text/csv',
        'text/plain',
        'application/csv',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];

    /** @return list<Step> */
    public static function etapas(): array
    {
        return [
            Step::make('Canal e período')
                ->description('Os pedidos do app concluídos no período')
                ->schema([
                    Select::make('canal_id')
                        ->label('Canal')
                        ->options(fn (): array => CanalIntegracao::query()->deProducao()->orderBy('nome')->pluck('nome', 'id')->all())
                        ->default(fn (): ?int => self::canalDaUrl())
                        ->required()
                        ->live()
                        ->afterStateUpdated(function (Set $set, mixed $state): void {
                            $sugestao = ExtratoDoRepasse::sugestao(blank($state) ? null : (int) $state);
                            $set('periodo_inicio', $sugestao['periodo_inicio']);
                            $set('periodo_fim', $sugestao['periodo_fim']);
                            $set('conta_destino_id', $sugestao['conta_destino_id']);
                        })
                        ->helperText('Só canais fora do modo teste.'),

                    Grid::make(2)->schema([
                        DatePicker::make('periodo_inicio')
                            ->label('Pedidos de')
                            ->default(fn (): ?string => ExtratoDoRepasse::sugestao(self::canalDaUrl())['periodo_inicio'])
                            ->required()
                            ->live(),

                        DatePicker::make('periodo_fim')
                            ->label('Até')
                            ->default(fn (): string => ExtratoDoRepasse::sugestao(self::canalDaUrl())['periodo_fim'])
                            ->afterOrEqual('periodo_inicio')
                            ->required()
                            ->live()
                            ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                                $motivo = self::motivoParaNaoMontar($get('canal_id'), $get('periodo_inicio'), $value);

                                if ($motivo !== null) {
                                    $fail($motivo);
                                }
                            }),
                    ]),

                    TextEntry::make('previa')
                        ->label('Pedidos sem repasse no período')
                        ->state(fn (Get $get): string => self::previa($get('canal_id'), $get('periodo_inicio'), $get('periodo_fim'))),

                    TextEntry::make('rascunho_existente')
                        ->label('Rascunho deste período')
                        ->state(fn (Get $get): ?string => ($rascunho = self::rascunhoExistente($get('canal_id'), $get('periodo_inicio'), $get('periodo_fim'))) === null
                            ? null
                            : "Já existe o rascunho #{$rascunho->id} deste canal e período: abra-o para continuar a conferência.")
                        ->url(fn (Get $get): ?string => ($rascunho = self::rascunhoExistente($get('canal_id'), $get('periodo_inicio'), $get('periodo_fim'))) === null
                            ? null
                            : IntegracaoRepasseResource::getUrl('view', ['record' => $rascunho]))
                        ->color('warning')
                        ->icon('heroicon-o-exclamation-triangle')
                        ->visible(fn (Get $get): bool => self::rascunhoExistente($get('canal_id'), $get('periodo_inicio'), $get('periodo_fim')) !== null),
                ]),

            Step::make('Extrato')
                ->description('Os valores que o app informou')
                ->schema(self::camposExtrato()),
        ];
    }

    /**
     * Modo do extrato e os campos de cada modo, mais a data do crédito e a
     * conta de destino (nos dois). Com um repasse por planilha já anexada, a
     * planilha nova é opcional (em branco, confere de novo a mesma).
     *
     * @return list<mixed>
     */
    public static function camposExtrato(?IntegracaoRepasse $repasse = null): array
    {
        $temPlanilha = $repasse !== null && filled($repasse->arquivo);

        return [
            ToggleButtons::make('modo')
                ->label('Como conferir')
                ->options([
                    ModoRepasseApp::TOTAIS->value => ModoRepasseApp::TOTAIS->label(),
                    ModoRepasseApp::PLANILHA->value => ModoRepasseApp::PLANILHA->label(),
                ])
                ->icons([
                    ModoRepasseApp::TOTAIS->value => 'heroicon-o-calculator',
                    ModoRepasseApp::PLANILHA->value => 'heroicon-o-table-cells',
                ])
                ->default(ModoRepasseApp::TOTAIS->value)
                ->inline()
                ->required()
                ->live()
                ->helperText('Por totais: digite os totais do extrato. Por planilha: envie o arquivo do app, conferido pedido a pedido.'),

            Grid::make(4)
                ->visible(fn (Get $get): bool => self::modoEscolhido($get) === ModoRepasseApp::TOTAIS)
                ->schema([
                    Money::make('bruto')->label('Bruto')->required()->minValue(0)
                        ->helperText('Total das vendas no extrato.'),
                    Money::make('comissao')->label('Comissão')->required()->minValue(0),
                    Money::make('taxas')->label('Outras taxas')->required()->minValue(0)
                        ->helperText('Taxas por pedido, mensalidade etc.'),
                    Money::make('liquido')->label('Líquido')->required()->minValue(0)
                        ->helperText('O que o app deposita.'),
                ])
                ->columnSpanFull(),

            FileUpload::make('planilha')
                ->label('Planilha do app (CSV ou XLSX)')
                ->visible(fn (Get $get): bool => self::modoEscolhido($get) === ModoRepasseApp::PLANILHA)
                ->required(! $temPlanilha)
                ->acceptedFileTypes(self::TIPOS_PLANILHA)
                ->maxSize(5120)
                // Lida pelo ExtratoDoRepasse antes de ir para o disco privado.
                ->storeFiles(false)
                ->helperText(fn (Get $get): string => self::ajudaPlanilha($get('canal_id') ?? $repasse?->canal_id, $temPlanilha))
                ->columnSpanFull(),

            Grid::make(2)->schema([
                DatePicker::make('data_credito')
                    ->label('Data do crédito')
                    ->default(fn (): string => today()->toDateString())
                    ->required()
                    ->helperText('Quando o dinheiro caiu na conta. O repasse só se confirma no dia do crédito ou depois.'),

                Select::make('conta_destino_id')
                    ->label('Conta de destino')
                    ->options(fn (): array => CanalIntegracaoForm::contasDeDestino())
                    ->default(fn (): ?int => ExtratoDoRepasse::sugestao(self::canalDaUrl())['conta_destino_id'])
                    ->searchable()
                    ->required(),
            ])->columnSpanFull(),
        ];
    }

    /**
     * Estado do formulário "Extrato" a partir do rascunho (Refazer conferência).
     *
     * @return array<string, mixed>
     */
    public static function estadoDoExtrato(IntegracaoRepasse $repasse): array
    {
        return [
            'modo' => $repasse->modo->value,
            'bruto' => ExtratoDoRepasse::dinheiro($repasse->modo === ModoRepasseApp::TOTAIS ? ($repasse->valor_bruto_informado ?? 0) : 0),
            'comissao' => ExtratoDoRepasse::dinheiro($repasse->modo === ModoRepasseApp::TOTAIS ? $repasse->valor_comissao : 0),
            'taxas' => ExtratoDoRepasse::dinheiro($repasse->modo === ModoRepasseApp::TOTAIS ? $repasse->valor_taxas : 0),
            'liquido' => ExtratoDoRepasse::dinheiro($repasse->modo === ModoRepasseApp::TOTAIS ? $repasse->valor_liquido : 0),
            'data_credito' => $repasse->data_credito?->toDateString() ?? today()->toDateString(),
            'conta_destino_id' => $repasse->conta_destino_id,
        ];
    }

    /**
     * Por que o período não pode virar repasse (a etapa 1 não avança): já
     * existe o rascunho do canal e período (abre-se o existente), ou não há
     * pedido concluído sem repasse no período.
     */
    public static function motivoParaNaoMontar(mixed $canalId, mixed $inicio, mixed $fim): ?string
    {
        $periodo = self::periodoValido($canalId, $inicio, $fim);

        if ($periodo === null) {
            return null;
        }

        [$canal, $inicio, $fim] = $periodo;
        $montador = app(MontadorRepasse::class);
        $rascunho = $montador->rascunhoDoPeriodo($canal, $inicio, $fim);

        if ($rascunho !== null) {
            return "Já existe o rascunho #{$rascunho->id} deste canal e período: abra-o pelo link abaixo em vez de criar outro.";
        }

        return $montador->pedidosDoPeriodo($canal, $inicio, $fim)->isEmpty()
            ? 'Nenhum pedido concluído sem repasse no período: não há o que repassar. Escolha outro período.'
            : null;
    }

    /** O rascunho que já existe para o canal e o período escolhidos. */
    public static function rascunhoExistente(mixed $canalId, mixed $inicio, mixed $fim): ?IntegracaoRepasse
    {
        $periodo = self::periodoValido($canalId, $inicio, $fim);

        return $periodo === null ? null : app(MontadorRepasse::class)->rascunhoDoPeriodo(...$periodo);
    }

    /**
     * Canal e período escolhidos, quando completos e válidos.
     *
     * @return array{CanalIntegracao, CarbonImmutable, CarbonImmutable}|null
     */
    private static function periodoValido(mixed $canalId, mixed $inicio, mixed $fim): ?array
    {
        $canal = blank($canalId) ? null : CanalIntegracao::find($canalId);

        if ($canal === null || blank($inicio) || blank($fim)) {
            return null;
        }

        try {
            $inicio = CarbonImmutable::parse($inicio);
            $fim = CarbonImmutable::parse($fim);
        } catch (Throwable) {
            return null;
        }

        return $fim->lt($inicio) ? null : [$canal, $inicio, $fim];
    }

    /** Resumo da pré-carga, sem gravar: quantos pedidos, venda, comissão e líquido previstos. */
    public static function previa(mixed $canalId, mixed $inicio, mixed $fim): string
    {
        $canal = blank($canalId) ? null : CanalIntegracao::find($canalId);

        if ($canal === null || blank($inicio) || blank($fim)) {
            return 'Escolha o canal e o período.';
        }

        try {
            $inicio = CarbonImmutable::parse($inicio);
            $fim = CarbonImmutable::parse($fim);
        } catch (Throwable) {
            return 'Período inválido.';
        }

        if ($fim->lt($inicio)) {
            return 'O fim do período não pode ser antes do início.';
        }

        $totais = app(MontadorRepasse::class)->previa($canal, $inicio, $fim);

        if ($totais->quantidade === 0) {
            return 'Nenhum pedido concluído sem repasse no período.';
        }

        return sprintf(
            '%d %s: venda R$ %s, comissão e taxas previstas R$ %s, líquido previsto R$ %s.',
            $totais->quantidade,
            $totais->quantidade === 1 ? 'pedido' : 'pedidos',
            self::moeda($totais->valorVenda),
            self::moeda($totais->comissao + $totais->taxaFixa),
            self::moeda($totais->liquido),
        );
    }

    private static function ajudaPlanilha(mixed $canalId, bool $temPlanilha): string
    {
        $canal = blank($canalId) ? null : CanalIntegracao::find($canalId);
        $colunas = $canal?->repasseColunas() ?? CanalIntegracao::REPASSE_COLUNAS_PADRAO;
        $texto = "Colunas: \"{$colunas['id_externo']}\", \"{$colunas['bruto']}\", \"{$colunas['comissao']}\" e \"{$colunas['liquido']}\" (os nomes se ajustam na seção Repasse do canal).";

        return $temPlanilha ? $texto.' Em branco, confere de novo a planilha já anexada.' : $texto;
    }

    private static function modoEscolhido(Get $get): ModoRepasseApp
    {
        $modo = $get('modo');

        return $modo instanceof ModoRepasseApp ? $modo : (ModoRepasseApp::tryFrom((string) $modo) ?? ModoRepasseApp::TOTAIS);
    }

    /** Canal vindo do quadro "A receber dos apps" (?canal=ID). */
    private static function canalDaUrl(): ?int
    {
        $canal = request()->integer('canal');

        return $canal > 0 ? $canal : null;
    }

    private static function moeda(float $valor): string
    {
        return number_format($valor, 2, ',', '.');
    }
}

<?php

namespace App\Services\Ponto;

use App\Enums\Ponto\OrigemAjuste;
use App\Enums\Ponto\SituacaoDia;
use App\Enums\Ponto\StatusAjuste;
use App\Filament\Resources\Escalas\Schemas\EscalaForm;
use App\Models\Colaborador;
use App\Models\EscalaDia;
use App\Models\PontoAjuste;
use App\Models\PontoDia;
use App\Models\PontoMarcacao;
use App\Models\PontoPeriodo;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Dados do espelho de ponto: grade colaborador × dia do período com os
 * totais, e o detalhe de um dia (marcações efetivas, originais
 * desconsideradas e correções). Usado pela página do admin, pela
 * impressão/CSV e pelo "Meu espelho" do colaborador.
 */
class EspelhoPontoService
{
    public function __construct(private readonly MarcacoesDoDia $marcacoes) {}

    /**
     * @param  Collection<int, Colaborador>  $colaboradores
     * @return array{dias: list<CarbonImmutable>, linhas: list<array{colaborador: Colaborador, celulas: array<string, PontoDia|null>, corrigidos: array<string, true>, totais: array<string, int>}>}
     */
    public function grade(PontoPeriodo $periodo, Collection $colaboradores): array
    {
        $dias = [];

        for ($dia = CarbonImmutable::instance($periodo->data_inicio); $dia->lte($periodo->data_fim); $dia = $dia->addDay()) {
            $dias[] = $dia;
        }

        $ids = $colaboradores->modelKeys();
        $apurados = PontoDia::query()
            ->whereIn('colaborador_id', $ids)
            ->whereDate('data_referencia', '>=', $periodo->data_inicio->toDateString())
            ->whereDate('data_referencia', '<=', $periodo->data_fim->toDateString())
            ->get()
            ->groupBy('colaborador_id');
        $corrigidos = PontoAjuste::query()
            ->whereIn('colaborador_id', $ids)
            ->whereIn('status', [StatusAjuste::Aprovado, StatusAjuste::Desfeito])
            ->whereDate('data_referencia', '>=', $periodo->data_inicio->toDateString())
            ->whereDate('data_referencia', '<=', $periodo->data_fim->toDateString())
            ->get(['colaborador_id', 'data_referencia'])
            ->groupBy('colaborador_id');

        $linhas = $colaboradores->map(function (Colaborador $colaborador) use ($dias, $apurados, $corrigidos): array {
            $doColaborador = ($apurados[$colaborador->id] ?? collect())->keyBy(fn (PontoDia $dia): string => $dia->data_referencia->toDateString());

            return [
                'colaborador' => $colaborador,
                'celulas' => collect($dias)->mapWithKeys(fn (CarbonImmutable $dia): array => [$dia->toDateString() => $doColaborador[$dia->toDateString()] ?? null])->all(),
                'corrigidos' => ($corrigidos[$colaborador->id] ?? collect())
                    ->mapWithKeys(fn (PontoAjuste $ajuste): array => [$ajuste->data_referencia->toDateString() => true])
                    ->all(),
                'totais' => $this->totais($doColaborador->values()),
            ];
        })->values()->all();

        return ['dias' => $dias, 'linhas' => $linhas];
    }

    /**
     * @param  Collection<int, PontoDia>  $dias
     * @return array{trabalhado: int, extra_50: int, extra_100: int, noturno: int, atraso: int, abonado: int, faltas: int, inconsistentes: int}
     */
    public function totais(Collection $dias): array
    {
        return [
            'trabalhado' => (int) $dias->sum('minutos_trabalhados'),
            'extra_50' => (int) $dias->sum('minutos_extra_50'),
            'extra_100' => (int) $dias->sum('minutos_extra_100'),
            'noturno' => (int) $dias->sum('minutos_noturnos'),
            'atraso' => (int) $dias->sum('minutos_atraso'),
            'abonado' => (int) $dias->sum('minutos_abonados'),
            'faltas' => $dias->where('situacao', SituacaoDia::Falta)->count(),
            'inconsistentes' => $dias->whereIn('situacao', [SituacaoDia::Incompleto, SituacaoDia::Inconsistente])->count(),
        ];
    }

    /**
     * Linhas da folha de ponto individual (modelo da folha manual): os
     * horários efetivos do dia em entrada / intervalo / saída e as horas
     * extras. Dia sem marcação mostra o que ele foi (descanso, feriado…).
     * Horário que veio de correção do gestor sai com "*".
     *
     * @param  array<string, PontoDia|null>  $celulas  dias do período (Y-m-d) → apuração
     * @return list<array{data: CarbonImmutable, entrada: ?string, intervalo: list<string>, saida: ?string, extra: int, rotulo: ?string}>
     */
    public function folhaIndividual(Colaborador $colaborador, array $celulas): array
    {
        $linhas = [];

        foreach ($celulas as $data => $apurado) {
            $dia = CarbonImmutable::parse($data);
            $horarios = $this->marcacoes->efetivas($colaborador, $dia)
                ->map(fn (MarcacaoEfetiva $efetiva): string => $efetiva->momento->format('H:i').($efetiva->corrigida() ? '*' : ''))
                ->values();

            $linhas[] = [
                'data' => $dia,
                'entrada' => $horarios->first(),
                'intervalo' => $horarios->count() > 2 ? $horarios->slice(1, -1)->values()->all() : [],
                'saida' => $horarios->count() > 1 ? $horarios->last() : null,
                'extra' => $apurado === null ? 0 : $apurado->minutos_extra_50 + $apurado->minutos_extra_100,
                'rotulo' => $horarios->isEmpty() ? self::rotuloDiaSemMarcacao($colaborador, $dia, $apurado) : null,
            ];
        }

        return $linhas;
    }

    /**
     * Jornada do cabeçalho da folha: o horário mais comum da escala vigente
     * no fim do período, o intervalo e os dias de descanso.
     *
     * @return array{entrada: ?string, saida: ?string, intervalo: ?string, descanso: ?string}
     */
    public function jornadaDaEscala(Colaborador $colaborador, PontoPeriodo $periodo): array
    {
        $escala = $colaborador->escalaVigente($periodo->data_fim) ?? $colaborador->escalaVigente($periodo->data_inicio);
        $dias = $escala?->dias ?? collect();
        $trabalhados = $dias->filter(fn (EscalaDia $dia): bool => $dia->trabalha());
        $maisComum = $trabalhados
            ->groupBy(fn (EscalaDia $dia): string => "{$dia->entrada}|{$dia->saida}|{$dia->intervalo_minutos}")
            ->sortByDesc(fn (Collection $grupo): int => $grupo->count())
            ->first()?->first();

        return [
            'entrada' => $maisComum ? substr((string) $maisComum->entrada, 0, 5) : null,
            'saida' => $maisComum ? substr((string) $maisComum->saida, 0, 5) : null,
            'intervalo' => $maisComum && $maisComum->intervalo_minutos > 0 ? self::horas($maisComum->intervalo_minutos) : null,
            'descanso' => $dias->reject(fn (EscalaDia $dia): bool => $dia->trabalha())
                ->map(fn (EscalaDia $dia): string => EscalaForm::DIAS_SEMANA[$dia->dia_semana] ?? '')
                ->filter()
                ->implode(' e ') ?: null,
        ];
    }

    private static function rotuloDiaSemMarcacao(Colaborador $colaborador, CarbonImmutable $dia, ?PontoDia $apurado): ?string
    {
        if (! $colaborador->estaAtivoEm($dia)) {
            return $dia->lt($colaborador->data_admissao) ? 'ANTES DA ADMISSÃO' : 'DESLIGADO';
        }

        return match ($apurado?->situacao) {
            SituacaoDia::Folga => 'DESCANSO REMUNERADO',
            SituacaoDia::Feriado => 'FERIADO',
            SituacaoDia::Ferias => 'FÉRIAS',
            SituacaoDia::Falta => 'FALTA',
            SituacaoDia::Abonado => 'ABONO',
            default => null,
        };
    }

    /**
     * @return array{apurado: PontoDia|null, escala: EscalaDia|null, efetivas: Collection<int, MarcacaoEfetiva>, desconsideradas: Collection<int, PontoMarcacao>, correcoes: Collection<string, Collection<int, PontoAjuste>>}
     */
    public function detalheDoDia(Colaborador $colaborador, CarbonInterface $dia): array
    {
        $dia = CarbonImmutable::instance($dia)->startOfDay();

        return [
            'apurado' => PontoDia::query()->where('colaborador_id', $colaborador->id)->whereDate('data_referencia', $dia->toDateString())->first(),
            'escala' => $colaborador->escalaVigente($dia)?->diaDe($dia),
            'efetivas' => $this->marcacoes->efetivas($colaborador, $dia),
            'desconsideradas' => $this->marcacoes->desconsideradas($colaborador, $dia),
            'correcoes' => PontoAjuste::query()
                ->with(['aprovadoPor', 'desfeitoPor', 'marcacao'])
                ->where('colaborador_id', $colaborador->id)
                ->whereDate('data_referencia', $dia->toDateString())
                ->whereIn('status', [StatusAjuste::Aprovado, StatusAjuste::Desfeito])
                ->orderBy('id')
                ->get()
                ->groupBy(fn (PontoAjuste $ajuste): string => $ajuste->lote_uuid ?? "ajuste-{$ajuste->id}"),
        ];
    }

    /** Rótulo curto da célula: horas trabalhadas, ou a sigla da situação. */
    public static function rotuloCelula(?PontoDia $dia): string
    {
        if ($dia === null) {
            return '';
        }

        return match ($dia->situacao) {
            SituacaoDia::Folga => 'Folga',
            SituacaoDia::Feriado => $dia->minutos_trabalhados > 0 ? self::horas($dia->minutos_trabalhados) : 'Feriado',
            SituacaoDia::Falta => 'Falta',
            SituacaoDia::Abonado => 'Abono',
            SituacaoDia::Ferias => 'Férias',
            default => self::horas($dia->minutos_trabalhados),
        };
    }

    public static function horas(int $minutos): string
    {
        return sprintf('%s%d:%02d', $minutos < 0 ? '-' : '', intdiv(abs($minutos), 60), abs($minutos) % 60);
    }

    /** Correção do gestor (não pedido do colaborador). */
    public static function ehCorrecaoDoGestor(PontoAjuste $ajuste): bool
    {
        return $ajuste->origem === OrigemAjuste::Gestor;
    }
}

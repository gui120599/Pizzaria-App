<?php

namespace App\Services\Ponto;

use App\Enums\Ponto\MotivoAjuste;
use App\Enums\Ponto\TipoAjuste;
use App\Exceptions\PontoException;
use App\Models\Colaborador;
use App\Models\EscalaDia;
use App\Models\Feriado;
use App\Models\User;
use App\Notifications\Ponto\PontoCorrigidoEmLoteNotification;
use App\Support\DiaOperacional;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Ponto retroativo de quem ainda não batia ponto no sistema: para cada dia de
 * trabalho da escala vigente, lança a entrada e a saída previstas pelo mesmo
 * caminho do "Lançar dia completo" (ajustes do gestor, com justificativa e
 * auditoria). Nunca mexe em dia que já tem batida ou correção, e avisa o
 * colaborador uma vez só no fim, em vez de um aviso por dia.
 */
class LancamentoPelaEscalaService
{
    public const PULO_FORA_DO_CONTRATO = 'fora do período de contrato';

    public const PULO_SEM_ESCALA = 'sem escala vigente';

    public const PULO_FOLGA = 'folga na escala';

    public const PULO_FERIADO = 'feriado';

    public const PULO_JA_LANCADO = 'já tem batida ou correção';

    public const PULO_FERIAS = 'férias';

    public function __construct(
        private readonly CorrecaoPontoService $correcao,
        private readonly ApuracaoService $apuracao,
        private readonly MarcacoesDoDia $marcacoes,
        private readonly PermissoesPonto $permissoes,
    ) {}

    /**
     * Vai só até ontem (dia operacional): o turno de hoje ainda pode não ter acabado.
     *
     * @return array{lancados: list<string>, pulados: array<string, string>, recusados: array<string, string>} datas Y-m-d
     *
     * @throws PontoException quando o gestor não pode corrigir o ponto deste colaborador
     */
    public function lancar(Colaborador $colaborador, CarbonInterface $de, CarbonInterface $ate, MotivoAjuste $motivo, string $justificativa, User $gestor, bool $incluirFeriados = false): array
    {
        $this->permissoes->garantirCorrecao($gestor, $colaborador);

        $de = CarbonImmutable::instance($de)->startOfDay();
        $ate = CarbonImmutable::instance($ate)->startOfDay()->min(DiaOperacional::de(now())->subDay());
        $resultado = ['lancados' => [], 'pulados' => [], 'recusados' => []];

        for ($dia = $de; $dia->lte($ate); $dia = $dia->addDay()) {
            $data = $dia->toDateString();
            $escalaDia = $colaborador->escalaVigente($dia)?->diaDe($dia);
            $pulo = $this->motivoParaPular($colaborador, $dia, $escalaDia, $incluirFeriados);

            if ($pulo !== null) {
                $resultado['pulados'][$data] = $pulo;
                // Folga e feriado aparecem na grade como tal, sem ficar em branco.
                $this->apuracao->apurarDia($colaborador, $dia);

                continue;
            }

            try {
                $this->correcao->lancarDia($colaborador, $dia, $this->horarios($escalaDia, $dia), $motivo, $justificativa, $gestor, notificar: false);
                $resultado['lancados'][] = $data;
            } catch (PontoException $e) {
                $resultado['recusados'][$data] = $e->getMessage();
            }
        }

        if ($resultado['lancados'] !== []) {
            $colaborador->user?->notify(new PontoCorrigidoEmLoteNotification($colaborador, $resultado['lancados'], $gestor, 'lançou pelos horários da escala'));
        }

        return $resultado;
    }

    /**
     * Entrada e saída da escala; com intervalo cadastrado no dia, a pausa fica
     * no meio do turno (a escala não diz em que hora ela acontece).
     *
     * @return list<string> horários "H:i"
     */
    public function horarios(EscalaDia $escalaDia, CarbonInterface $dia): array
    {
        $entrada = $escalaDia->entradaEm($dia);
        $saida = $escalaDia->saidaEm($dia);

        if ($escalaDia->intervalo_minutos <= 0) {
            return [$entrada->format('H:i'), $saida->format('H:i')];
        }

        $trabalhado = (int) $entrada->diffInMinutes($saida) - $escalaDia->intervalo_minutos;
        $pausa = $entrada->addMinutes(intdiv($trabalhado, 2));
        $volta = $pausa->addMinutes($escalaDia->intervalo_minutos);

        return [$entrada->format('H:i'), $pausa->format('H:i'), $volta->format('H:i'), $saida->format('H:i')];
    }

    private function motivoParaPular(Colaborador $colaborador, CarbonImmutable $dia, ?EscalaDia $escalaDia, bool $incluirFeriados): ?string
    {
        $ajustes = $this->marcacoes->ajustesAprovados($colaborador, $dia);

        return match (true) {
            ! $colaborador->estaAtivoEm($dia) => self::PULO_FORA_DO_CONTRATO,
            $ajustes->contains('tipo', TipoAjuste::Ferias) => self::PULO_FERIAS,
            $escalaDia === null => self::PULO_SEM_ESCALA,
            ! $escalaDia->trabalha() => self::PULO_FOLGA,
            ! $incluirFeriados && Feriado::ehFeriado($dia) => self::PULO_FERIADO,
            $this->marcacoes->efetivas($colaborador, $dia)->isNotEmpty(),
            $ajustes->isNotEmpty() => self::PULO_JA_LANCADO,
            default => null,
        };
    }
}

<?php

namespace App\Services\Integracao;

use App\Models\CanalIntegracao;
use App\Models\HorarioFuncionamento;

/**
 * Situação da loja vista por um canal de integração (GET /api/parceiros/v1/loja).
 * A loja só está aberta para o canal se ele estiver ativo e o horário de
 * funcionamento permitir. O conector da Fase 3 reaproveita este service para
 * os eventos `loja.*`, por isso o canal ativo é conferido aqui também.
 */
class SituacaoLojaService
{
    /**
     * @return array{
     *     aberta: bool,
     *     tempo_estimado_minutos: int,
     *     proxima_abertura: ?string,
     *     horarios: list<array{dia_semana: int, abre: string, fecha: string}>
     * }
     */
    public function para(CanalIntegracao $canal): array
    {
        $aberta = $canal->ativo && HorarioFuncionamento::estaAberto();

        return [
            'aberta' => $aberta,
            'tempo_estimado_minutos' => (int) $canal->tempo_preparo_minutos,
            'proxima_abertura' => $aberta ? null : HorarioFuncionamento::proximoHorario(),
            'horarios' => $this->horarios(),
        ];
    }

    /**
     * Horários ativos ordenados por dia da semana (0 = domingo) e abertura.
     *
     * @return list<array{dia_semana: int, abre: string, fecha: string}>
     */
    private function horarios(): array
    {
        return HorarioFuncionamento::query()
            ->where('horario_ativo', true)
            ->orderBy('horario_dia_semana')
            ->orderBy('horario_abertura')
            ->get()
            ->map(fn (HorarioFuncionamento $horario): array => [
                'dia_semana' => (int) $horario->horario_dia_semana,
                'abre' => substr((string) $horario->horario_abertura, 0, 5),
                'fecha' => substr((string) $horario->horario_fechamento, 0, 5),
            ])
            ->values()
            ->all();
    }
}

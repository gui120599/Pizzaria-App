<?php

namespace App\Services\Integracao;

use App\Models\CanalIntegracao;
use App\Models\HorarioFuncionamento;

/**
 * Situação da loja vista por um canal de integração (GET /api/parceiros/v1/loja).
 * A loja só está aberta para o canal se ele estiver ativo, não estiver pausado
 * à mão (`fechado_ate` no futuro, D39: ação "Pausar apps") e o horário de
 * funcionamento permitir. O POST /pedidos (409 loja_fechada) e os eventos
 * `loja.*` (VigiaDoCanal) usam este mesmo service.
 */
class SituacaoLojaService
{
    /**
     * `fechada_ate` é o fim da pausa à mão (ISO-8601), ou null sem pausa.
     *
     * @return array{
     *     aberta: bool,
     *     tempo_estimado_minutos: int,
     *     proxima_abertura: ?string,
     *     fechada_ate: ?string,
     *     horarios: list<array{dia_semana: int, abre: string, fecha: string}>
     * }
     */
    public function para(CanalIntegracao $canal): array
    {
        $pausado = $canal->estaPausado();
        $aberta = $canal->ativo && ! $pausado && HorarioFuncionamento::estaAberto();

        return [
            'aberta' => $aberta,
            'tempo_estimado_minutos' => (int) $canal->tempo_preparo_minutos,
            'proxima_abertura' => $aberta ? null : $this->proximaAbertura($canal, $pausado),
            'fechada_ate' => $pausado ? $canal->fechado_ate->toIso8601String() : null,
            'horarios' => $this->horarios(),
        ];
    }

    /**
     * Sem pausa, o próximo horário a partir de agora. Com pausa, o mais simples
     * que não promete abertura antes da hora: se o horário de funcionamento
     * continua aberto logo depois do fim da pausa, a loja abre nele ("hoje às
     * 20:30"); senão, no próximo horário depois dele. "Logo depois" (um
     * segundo) porque a pausa até o fim do expediente termina no minuto exato
     * do fechamento, que o horário ainda conta como aberto.
     */
    private function proximaAbertura(CanalIntegracao $canal, bool $pausado): ?string
    {
        if (! $pausado) {
            return HorarioFuncionamento::proximoHorario();
        }

        $fimDaPausa = $canal->fechado_ate;

        if (HorarioFuncionamento::estaAberto($fimDaPausa->copy()->addSecond())) {
            return HorarioFuncionamento::rotuloDoDia($fimDaPausa).' às '.$fimDaPausa->format('H:i');
        }

        return HorarioFuncionamento::proximoHorario($fimDaPausa);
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

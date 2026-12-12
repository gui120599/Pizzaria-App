<?php

namespace App\Models;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

class HorarioFuncionamento extends Model
{
    protected $table = 'horarios_funcionamento';

    protected $fillable = [
        'horario_dia_semana',
        'horario_abertura',
        'horario_fechamento',
        'horario_ativo',
    ];

    protected $casts = [
        'horario_ativo' => 'boolean',
    ];

    /** Se algum horário ativo cobre o momento (agora, por padrão). */
    public static function estaAberto(?CarbonInterface $momento = null): bool
    {
        $now = $momento !== null ? Carbon::instance($momento) : Carbon::now();
        $dia = $now->dayOfWeek;
        $horaAtual = $now->format('H:i:s');

        return static::where('horario_dia_semana', $dia)
            ->where('horario_ativo', true)
            ->where('horario_abertura', '<=', $horaAtual)
            ->where('horario_fechamento', '>=', $horaAtual)
            ->exists();
    }

    /**
     * Próxima abertura depois de `$aPartirDe` (agora, por padrão), em texto:
     * "hoje às 18:00", "amanhã às 18:00", "na Sexta-feira às 18:00". O dia é
     * sempre dito em relação a hoje, mesmo quando a busca parte de outro
     * momento (o fim de uma pausa dos apps, em SituacaoLojaService).
     */
    public static function proximoHorario(?CarbonInterface $aPartirDe = null): ?string
    {
        $inicio = $aPartirDe !== null ? Carbon::instance($aPartirDe) : Carbon::now();

        // O dia do início ainda tem abertura futura?
        $mesmoDia = static::where('horario_dia_semana', $inicio->dayOfWeek)
            ->where('horario_ativo', true)
            ->where('horario_abertura', '>', $inicio->format('H:i:s'))
            ->orderBy('horario_abertura')
            ->first();

        if ($mesmoDia) {
            return self::rotuloDoDia($inicio).' às '.substr($mesmoDia->horario_abertura, 0, 5);
        }

        // Próximos 7 dias
        for ($i = 1; $i <= 7; $i++) {
            $data = $inicio->copy()->addDays($i);
            $proximo = static::where('horario_dia_semana', $data->dayOfWeek)
                ->where('horario_ativo', true)
                ->orderBy('horario_abertura')
                ->first();

            if ($proximo) {
                return self::rotuloDoDia($data).' às '.substr($proximo->horario_abertura, 0, 5);
            }
        }

        return null;
    }

    /** "hoje", "amanhã", "na Sexta-feira", "no Sábado" ou "no Domingo", em relação a hoje. */
    public static function rotuloDoDia(CarbonInterface $data): string
    {
        $dias = ['Domingo', 'Segunda', 'Terça', 'Quarta', 'Quinta', 'Sexta', 'Sábado'];
        $distancia = (int) round(Carbon::now()->startOfDay()->diffInDays($data->copy()->startOfDay()));

        return match (true) {
            $distancia === 0 => 'hoje',
            $distancia === 1 => 'amanhã',
            $data->dayOfWeek === 0 => 'no Domingo',
            $data->dayOfWeek === 6 => 'no Sábado',
            default => 'na '.$dias[$data->dayOfWeek].'-feira',
        };
    }
}

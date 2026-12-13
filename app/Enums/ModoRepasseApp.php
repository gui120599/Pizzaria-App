<?php

namespace App\Enums;

/**
 * Como o repasse de app foi montado (integracao_repasses.modo, D58): pelos
 * totais digitados do extrato ou pela planilha importada do app.
 */
enum ModoRepasseApp: string
{
    case TOTAIS = 'totais';
    case PLANILHA = 'planilha';

    public function label(): string
    {
        return match ($this) {
            self::TOTAIS => 'Por totais',
            self::PLANILHA => 'Por planilha',
        };
    }
}

<?php

namespace App\Enums;

use App\Services\Integracao\Conectores\ConectorApiPropria;
use App\Services\Integracao\Conectores\ConectorCanal;
use LogicException;

/**
 * Formato de API que o canal de integração fala com o app de delivery
 * (canais_integracao.conector). Na Fase 1 só a API própria é implementada.
 */
enum ConectorCanalEnum: string
{
    case API_PROPRIA = 'api_propria';
    case OPEN_DELIVERY = 'open_delivery';

    public function label(): string
    {
        return match ($this) {
            self::API_PROPRIA => 'API própria',
            self::OPEN_DELIVERY => 'Open Delivery',
        };
    }

    /**
     * Implementação que traduz o formato neutro do ERP para o formato do canal.
     *
     * @throws LogicException quando o conector ainda não foi implementado.
     */
    public function conector(): ConectorCanal
    {
        return match ($this) {
            self::API_PROPRIA => app(ConectorApiPropria::class),
            self::OPEN_DELIVERY => throw new LogicException('Conector ainda não implementado'),
        };
    }
}

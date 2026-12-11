<?php

namespace App\Enums;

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
}

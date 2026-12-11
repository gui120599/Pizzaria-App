<?php

namespace App\Enums;

enum PedidoOrigemEnum: string
{
    case CARDAPIO = 'cardapio';
    case ATENDENTE = 'atendente';
    case MESA = 'mesa';
    /** Retirada lançada pelo garçom no Painel do Garçom, fora de sessão de mesa. */
    case GARCOM = 'garcom';
    /** Pedido feito pelo próprio cliente no QR da mesa, dentro da sessão da mesa. */
    case MESA_QR = 'mesa_qr';
    /** Pedido recebido de um app de delivery parceiro (o nome do app está em pedidos_externos.canal). */
    case APP_PARCEIRO = 'app_parceiro';

    public function label(): string
    {
        return match ($this) {
            self::CARDAPIO => 'Cardápio Online',
            self::ATENDENTE => 'Atendente',
            self::MESA => 'Mesa',
            self::GARCOM => 'Garçom (retirada)',
            self::MESA_QR => 'Mesa (QR do cliente)',
            self::APP_PARCEIRO => 'App de delivery',
        };
    }

    /**
     * Origens cujo pedido chega INICIADO e espera a loja aceitar (fila "Novos").
     * Devolve os valores gravados em pedidos.pedido_origem, e não os cases,
     * para servir direto em whereIn() e em comparações com
     * $pedido->pedido_origem?->value.
     *
     * @return list<string>
     */
    public static function aguardamConfirmacao(): array
    {
        return [self::CARDAPIO->value, self::APP_PARCEIRO->value];
    }
}

<?php

namespace App\Enums;

use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasLabel;

/**
 * Onde a promoção "Desconto no Pedido" vale. Escolha do cadastro. Pedido de
 * app de delivery não tem canal: o valor precisa bater com o que o app cobrou.
 */
enum CanalPromocaoDescontoEnum: string implements HasDescription, HasLabel
{
    case CARDAPIO = 'CARDAPIO';
    case MESA_QR = 'MESA_QR';
    case ATENDENTE = 'ATENDENTE';
    case GARCOM = 'GARCOM';
    case MESA = 'MESA';
    case PDV = 'PDV';

    public function getLabel(): string
    {
        return match ($this) {
            self::CARDAPIO => 'Cardápio web',
            self::MESA_QR => 'Mesa (QR do cliente)',
            self::ATENDENTE => 'Atender Pedido',
            self::GARCOM => 'Garçom (retirada e entrega)',
            self::MESA => 'Garçom (mesa)',
            self::PDV => 'PDV (venda direta no caixa)',
        };
    }

    public function getDescription(): string
    {
        return match ($this) {
            self::CARDAPIO => 'Delivery e retirada feitos pelo cliente no cardápio online.',
            self::MESA_QR => 'Pedidos do cliente pelo QR da mesa.',
            self::ATENDENTE => 'Pedidos lançados pelo atendente (balcão/telefone).',
            self::GARCOM => 'Retirada ou entrega lançada no Painel do Garçom.',
            self::MESA => 'Rodadas da mesa lançadas pelo garçom. Mínimo e teto valem por rodada.',
            self::PDV => 'Produtos lançados direto no caixa (linhas sem pedido).',
        };
    }

    /** Canal do pedido pela origem; null = não recebe (app de delivery). */
    public static function deOrigem(?PedidoOrigemEnum $origem): ?self
    {
        return match ($origem) {
            PedidoOrigemEnum::CARDAPIO => self::CARDAPIO,
            PedidoOrigemEnum::MESA_QR => self::MESA_QR,
            PedidoOrigemEnum::ATENDENTE => self::ATENDENTE,
            PedidoOrigemEnum::GARCOM => self::GARCOM,
            PedidoOrigemEnum::MESA => self::MESA,
            default => null,
        };
    }
}

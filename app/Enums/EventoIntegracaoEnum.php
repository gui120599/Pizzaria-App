<?php

namespace App\Enums;

use App\Services\Integracao\Pedidos\StatusExternoPedido;

/**
 * Evento avisado ao app de delivery por webhook (contrato da Fase 3, §3). O
 * valor vai no campo `evento` do corpo, no cabeçalho `X-Evento` e em
 * integracao_mensagens.tipo das mensagens de saída.
 */
enum EventoIntegracaoEnum: string
{
    case PEDIDO_ACEITO = 'pedido.aceito';
    case PEDIDO_EM_PREPARO = 'pedido.em_preparo';
    case PEDIDO_PRONTO = 'pedido.pronto';
    case PEDIDO_RETIRADO = 'pedido.retirado';
    case PEDIDO_RECUSADO = 'pedido.recusado';
    case PEDIDO_CANCELADO = 'pedido.cancelado';
    case CATALOGO_ATUALIZADO = 'catalogo.atualizado';
    case LOJA_ABERTA = 'loja.aberta';
    case LOJA_FECHADA = 'loja.fechada';
    case TESTE_PING = 'teste.ping';

    public function label(): string
    {
        return match ($this) {
            self::PEDIDO_ACEITO => 'Pedido aceito',
            self::PEDIDO_EM_PREPARO => 'Pedido em preparo',
            self::PEDIDO_PRONTO => 'Pedido pronto',
            self::PEDIDO_RETIRADO => 'Pedido retirado',
            self::PEDIDO_RECUSADO => 'Pedido recusado',
            self::PEDIDO_CANCELADO => 'Pedido cancelado',
            self::CATALOGO_ATUALIZADO => 'Catálogo atualizado',
            self::LOJA_ABERTA => 'Loja aberta',
            self::LOJA_FECHADA => 'Loja fechada',
            self::TESTE_PING => 'Evento de teste',
        };
    }

    /**
     * Evento do status do contrato (D34). `aguardando_aceite` não tem evento
     * (é o próprio envio do app) e `concluido` também não (é interno: a venda
     * foi fechada).
     */
    public static function deStatusExterno(string $status): ?self
    {
        return match ($status) {
            StatusExternoPedido::ACEITO => self::PEDIDO_ACEITO,
            StatusExternoPedido::EM_PREPARO => self::PEDIDO_EM_PREPARO,
            StatusExternoPedido::PRONTO => self::PEDIDO_PRONTO,
            StatusExternoPedido::RETIRADO => self::PEDIDO_RETIRADO,
            StatusExternoPedido::RECUSADO => self::PEDIDO_RECUSADO,
            StatusExternoPedido::CANCELADO => self::PEDIDO_CANCELADO,
            default => null,
        };
    }
}

<?php

namespace Tests\Feature\Integracao;

use App\Enums\EventoIntegracaoEnum;
use App\Services\Integracao\Pedidos\StatusExternoPedido;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class EventoIntegracaoEnumTest extends TestCase
{
    /**
     * @return array<string, array{string, ?EventoIntegracaoEnum}>
     */
    public static function statusExternos(): array
    {
        return [
            'aguardando_aceite' => [StatusExternoPedido::AGUARDANDO_ACEITE, null],
            'aceito' => [StatusExternoPedido::ACEITO, EventoIntegracaoEnum::PEDIDO_ACEITO],
            'em_preparo' => [StatusExternoPedido::EM_PREPARO, EventoIntegracaoEnum::PEDIDO_EM_PREPARO],
            'pronto' => [StatusExternoPedido::PRONTO, EventoIntegracaoEnum::PEDIDO_PRONTO],
            'retirado' => [StatusExternoPedido::RETIRADO, EventoIntegracaoEnum::PEDIDO_RETIRADO],
            'concluido' => [StatusExternoPedido::CONCLUIDO, null],
            'recusado' => [StatusExternoPedido::RECUSADO, EventoIntegracaoEnum::PEDIDO_RECUSADO],
            'cancelado' => [StatusExternoPedido::CANCELADO, EventoIntegracaoEnum::PEDIDO_CANCELADO],
            'desconhecido' => ['qualquer_coisa', null],
        ];
    }

    #[DataProvider('statusExternos')]
    public function test_evento_do_status_externo(string $status, ?EventoIntegracaoEnum $esperado): void
    {
        $this->assertSame($esperado, EventoIntegracaoEnum::deStatusExterno($status));
    }
}

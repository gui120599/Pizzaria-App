<?php

namespace App\Services\Integracao\Saida;

use App\Models\IntegracaoMensagem;

/**
 * Envia ao app a mensagem de saída gravada pelo PublicadorDeEventos: reserva
 * a linha (D31), respeita a ordem por pedido (D36) e o canal inativo (D37),
 * assina o corpo (D33) e aplica as retentativas e os limites (D32).
 */
class EnviadorDeWebhook
{
    /**
     * Implementado na Tarefa 3 da Fase 3 (docs/planos/integracao-apps-delivery-fase3.md).
     * Até lá não envia nada e a mensagem continua pendente.
     */
    public function enviar(IntegracaoMensagem $mensagem): void {}
}

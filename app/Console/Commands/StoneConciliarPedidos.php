<?php

namespace App\Console\Commands;

use App\Enums\StonePedidoModo;
use App\Enums\StonePedidoOrigem;
use App\Enums\StonePedidoStatus;
use App\Exceptions\NfeIoException;
use App\Models\StonePedido;
use App\Models\Venda;
use App\Services\Nfe\EmissaoNfeAutomaticaService;
use App\Services\Stone\StoneConnectService;
use App\Services\Stone\StoneRecebimentoService;
use App\Services\Stone\StoneVendaAutomaticaService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Rede de segurança do fluxo de recebimento em maquininha Stone. No caminho
 * feliz o pedido é fechado síncrono no handler do webhook charge.paid; este
 * comando cobre as falhas:
 *   1. pedidos PAGOS que não conseguiram ser fechados na Stone (PATCH falhou);
 *   2. pedidos AGUARDANDO antigos cujo webhook charge.paid pode ter se perdido
 *      — consulta a Stone e reprocessa;
 *   3. pedidos AGUARDANDO muito antigos (> 2h) COM order_id viram FALHA;
 *   4. pedidos de origem Pedido/SessaoMesa PAGOS sem Venda (a ambiguidade de
 *      sessão de caixa que gerou stp_erro pode ter se resolvido sozinha —
 *      ver StoneVendaAutomaticaService::recuperarVendaEPagamento());
 *   5. pedidos de RESULTADO DESCONHECIDO (timeout/5xx no POST) e AGUARDANDO
 *      sem order_id: procura na Stone pelo code rf-{id}, SEM reenviar (ver
 *      StoneRecebimentoService::reconsultar()). Nunca viram Falha sozinhos: o
 *      pedido pode existir na maquininha. A procura vale por 24 h; depois é
 *      manual ("Informar Order ID" ou "Liberar cobrança");
 *   6. vendas FINALIZADAS pelo webhook (origem Pedido/SessaoMesa) que ficaram
 *      sem NFC-e automática: emite direto, sem fila (ver emitirNfcesPendentes());
 *   7. ordens Listado fora do saldo (paga em parte ainda aberta no POS, ou
 *      maior que o que a venda deve): refaz o ajuste que falhou depois do
 *      webhook ou do pagamento manual (ver ajustarCobrancasListadoAoSaldo()).
 * O passo 2 também consulta as PAGAS EM PARTE: um segundo charge.paid perdido
 * deixaria o saldo exibido maior que o real.
 */
class StoneConciliarPedidos extends Command
{
    protected $signature = 'stone:conciliar-pedidos
        {--minutos-perdido=10 : Idade mínima (min) de um pedido AGUARDANDO para consultar a Stone}
        {--minutos-sem-order=2 : Idade mínima (min) de um pedido AGUARDANDO sem order_id para ser procurado na Stone}
        {--horas-expira=2 : Idade (h) para marcar um pedido AGUARDANDO como FALHA}';

    protected $description = 'Fecha pedidos Stone pendentes e recupera webhooks charge.paid perdidos';

    public function handle(StoneConnectService $connect, StoneRecebimentoService $recebimento, StoneVendaAutomaticaService $vendaAutomatica, EmissaoNfeAutomaticaService $emissaoNfe): int
    {
        if (blank(config('services.stone.secret_key'))) {
            $this->warn('Integração Stone não configurada — nada a fazer.');

            return self::SUCCESS;
        }

        $fechados = $this->fecharPendentes($connect);
        $recuperados = $this->recuperarPerdidos($connect, $recebimento);
        $vendasGeradas = $this->reprocessarPagosSemVenda($vendaAutomatica);
        $resolvidos = $this->resolverIndeterminados($recebimento);
        $expirados = $this->expirarAntigos();
        $nfces = $this->emitirNfcesPendentes($emissaoNfe);
        $ajustados = $this->ajustarListadosAoSaldo($recebimento);

        $this->table(
            ['Fechados', 'Recuperados', 'Vendas geradas', 'Indeterminados resolvidos', 'Expirados', 'NFC-e emitidas', 'Listados ajustados'],
            [[$fechados, $recuperados, $vendasGeradas, $resolvidos, $expirados, $nfces, $ajustados]],
        );

        return self::SUCCESS;
    }

    private function fecharPendentes(StoneConnectService $connect): int
    {
        $pedidos = StonePedido::where('stp_status', StonePedidoStatus::Pago->value)
            ->whereNull('stp_fechado_em')
            ->whereNotNull('stp_order_id')
            ->get();

        $ok = 0;
        foreach ($pedidos as $pedido) {
            try {
                $connect->fecharPedido($pedido->stp_order_id, 'paid');
                $pedido->update(['stp_fechado_em' => now()]);
                $ok++;
            } catch (\Throwable $e) {
                Log::channel('stone')->error('Conciliação: falha ao fechar pedido', [
                    'stone_pedido_id' => $pedido->id, 'erro' => $e->getMessage(),
                ]);
            }
        }

        return $ok;
    }

    private function recuperarPerdidos(StoneConnectService $connect, StoneRecebimentoService $recebimento): int
    {
        $limite = now()->subMinutes((int) $this->option('minutos-perdido'));

        $pedidos = StonePedido::whereIn('stp_status', [StonePedidoStatus::Aguardando->value, StonePedidoStatus::PagoParcial->value])
            ->whereNotNull('stp_order_id')
            ->whereNull('stp_fechado_em')
            ->where('created_at', '<', $limite)
            ->get();

        $recuperados = 0;
        foreach ($pedidos as $pedido) {
            try {
                $order = $connect->consultarPedido($pedido->stp_order_id);
            } catch (\Throwable $e) {
                Log::channel('stone')->warning('Conciliação: falha ao consultar pedido', [
                    'stone_pedido_id' => $pedido->id, 'erro' => $e->getMessage(),
                ]);

                continue;
            }

            $recuperados += $recebimento->aplicarPedidoDaStone($pedido, $order);
        }

        return $recuperados;
    }

    /**
     * Vendas abertas com ordem Listado pendente há mais de um minuto: o ajuste
     * é idempotente (sem parcial nem excesso, não chama a Stone).
     */
    private function ajustarListadosAoSaldo(StoneRecebimentoService $recebimento): int
    {
        if (! config('services.stone.listado_renovar_saldo')) {
            return 0;
        }

        $vendaIds = StonePedido::where('stp_modo', StonePedidoModo::Listado->value)
            ->whereIn('stp_status', [StonePedidoStatus::Aguardando->value, StonePedidoStatus::PagoParcial->value])
            ->whereNotNull('stp_venda_id')
            ->whereNotNull('stp_order_id')
            ->whereNull('stp_fechado_em')
            ->where('updated_at', '<', now()->subMinute())
            ->whereHas('venda', fn ($query) => $query->where('venda_status', 'INICIADA'))
            ->distinct()
            ->pluck('stp_venda_id');

        $ajustados = 0;
        foreach (Venda::whereIn('id', $vendaIds)->get() as $venda) {
            try {
                if ($recebimento->ajustarCobrancasListadoAoSaldo($venda)) {
                    $ajustados++;
                }
            } catch (\Throwable $e) {
                Log::channel('stone')->error('Conciliação: falha ao ajustar Listado ao saldo', [
                    'venda_id' => $venda->id, 'erro' => $e->getMessage(),
                ]);
            }
        }

        return $ajustados;
    }

    /**
     * Pedidos de origem Pedido/SessaoMesa pagos que ficaram sem Venda por
     * ambiguidade de sessão de caixa (stp_erro preenchido) — tenta de novo
     * agora que o caixa pode ter sido aberto/fechado nesse meio tempo.
     */
    private function reprocessarPagosSemVenda(StoneVendaAutomaticaService $vendaAutomatica): int
    {
        $pedidos = StonePedido::whereIn('stp_status', [StonePedidoStatus::Pago->value, StonePedidoStatus::PagoParcial->value])
            ->whereNull('stp_venda_id')
            ->where('stp_origem', '!=', StonePedidoOrigem::Venda->value)
            ->get();

        $gerados = 0;
        foreach ($pedidos as $pedido) {
            try {
                if ($vendaAutomatica->recuperarVendaEPagamento($pedido)) {
                    $gerados++;
                }
            } catch (\Throwable $e) {
                Log::channel('stone')->error('Conciliação: falha ao reprocessar pedido pago sem venda', [
                    'stone_pedido_id' => $pedido->id, 'erro' => $e->getMessage(),
                ]);
            }
        }

        return $gerados;
    }

    /**
     * Resultado desconhecido e AGUARDANDO sem order_id (o POST pode ter chegado
     * à Stone sem que a resposta fosse gravada): só consulta, nunca reenvia.
     * Quando a Stone não devolve o pedido, o registro segue como está.
     */
    private function resolverIndeterminados(StoneRecebimentoService $recebimento): int
    {
        $limite = now()->subMinutes((int) $this->option('minutos-sem-order'));

        $pedidos = StonePedido::query()
            ->where(fn ($query) => $query
                ->where('stp_status', StonePedidoStatus::Indeterminado->value)
                ->orWhere(fn ($semOrder) => $semOrder
                    ->where('stp_status', StonePedidoStatus::Aguardando->value)
                    ->whereNull('stp_order_id')
                    ->where('created_at', '<', $limite)))
            ->where(fn ($query) => $query->whereNotNull('stp_order_id')->orWhere('created_at', '>=', now()->subDay()))
            ->get();

        $resolvidos = 0;
        foreach ($pedidos as $pedido) {
            try {
                $atual = $recebimento->reconsultar($pedido);

                if ($atual->stp_status !== StonePedidoStatus::Indeterminado) {
                    $resolvidos++;
                }
            } catch (\Throwable $e) {
                Log::channel('stone')->warning('Conciliação: cobrança de resultado desconhecido segue sem resolução', [
                    'stone_pedido_id' => $pedido->id, 'erro' => $e->getMessage(),
                ]);
            }
        }

        return $resolvidos;
    }

    /** Só expira o que tem order_id: sem ele a cobrança pode existir na Stone, e vira Indeterminado (não Falha) em reconsultar(). */
    private function expirarAntigos(): int
    {
        $limite = now()->subHours((int) $this->option('horas-expira'));

        return StonePedido::where('stp_status', StonePedidoStatus::Aguardando->value)
            ->whereNotNull('stp_order_id')
            ->where('created_at', '<', $limite)
            ->update(['stp_status' => StonePedidoStatus::Falha->value]);
    }

    /**
     * Rede de segurança da NFC-e automática: venda finalizada pela Stone há
     * mais de 5 min e menos de 24 h (prazo de autorização da NFC-e) que seguiu
     * sem nota. A rechecagem de venda_id_nfe e a exclusão mútua com o job ficam
     * em EmissaoNfeAutomaticaService::emitir(). Falha na NFe.io só é logada.
     */
    private function emitirNfcesPendentes(EmissaoNfeAutomaticaService $emissaoNfe): int
    {
        $vendas = Venda::query()
            ->where('venda_status', 'FINALIZADA')
            ->where(fn ($query) => $query->whereNull('venda_id_nfe')->orWhere('venda_id_nfe', ''))
            ->whereBetween('venda_datahora_finalizada', [now()->subHours(24), now()->subMinutes(5)])
            ->whereIn('id', StonePedido::query()
                ->select('stp_venda_id')
                ->whereNotNull('stp_venda_id')
                ->whereIn('stp_origem', [StonePedidoOrigem::Pedido->value, StonePedidoOrigem::SessaoMesa->value]))
            ->get();

        $emitidas = 0;
        foreach ($vendas as $venda) {
            if (! $emissaoNfe->deveEmitir($venda)) {
                continue;
            }

            try {
                if ($emissaoNfe->emitir($venda)) {
                    $emitidas++;
                }
            } catch (NfeIoException $e) {
                Log::channel('stone')->error('Conciliação: NFC-e automática da venda finalizada pela Stone falhou', [
                    'venda_id' => $venda->id, 'erro' => $e->getMessage(),
                ]);
            }
        }

        return $emitidas;
    }
}

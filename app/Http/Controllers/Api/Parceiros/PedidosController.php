<?php

namespace App\Http\Controllers\Api\Parceiros;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AutenticaCanalIntegracao;
use App\Http\Middleware\RegistraMensagemIntegracao;
use App\Http\Requests\Parceiros\ArmazenarPedidoParceiroRequest;
use App\Models\CanalIntegracao;
use App\Models\PedidoExterno;
use App\Services\Integracao\Pedidos\CancelamentoPedidoExterno;
use App\Services\Integracao\Pedidos\CriadorDePedidoExterno;
use App\Services\Integracao\Pedidos\SituacaoPedidoExterno;
use App\Services\Integracao\SituacaoLojaService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pedidos dos apps parceiros (contrato da Fase 2, §3):
 * POST /pedidos (cria, idempotente por id_externo), GET /pedidos/{id_externo}
 * (situação) e POST /pedidos/{id_externo}/cancelamento (D26).
 *
 * O pedido é sempre procurado dentro do canal autenticado: id de outro canal
 * dá 404. Pedido excluído no ERP (soft delete) dá 409 pedido_indisponivel nas
 * três rotas. O POST passa ao criador só os campos validados pelo Form
 * Request (que também é o que vai para payload_original). Quando a requisição
 * é de um pedido, o id vai para o registro da mensagem
 * (RegistraMensagemIntegracao::ATRIBUTO_PEDIDO).
 *
 * Pedido de teste (canal em modo teste, D45): não tem pedido no ERP. As três
 * rotas respondem com o mesmo corpo, com `pedido_id` nulo, e a mensagem fica
 * sem pedido. O cancelamento segue a D26 sobre o próprio `status_externo`
 * (CancelamentoPedidoExterno).
 */
class PedidosController extends Controller
{
    public function store(
        ArmazenarPedidoParceiroRequest $dados,
        CriadorDePedidoExterno $criador,
        SituacaoLojaService $situacaoLoja,
    ): JsonResponse {
        $canal = $this->canal($dados);
        $resultado = $criador->existente($canal, (string) $dados->validated('id_externo'));

        if ($resultado === null) {
            $loja = $situacaoLoja->para($canal);

            if (! $loja['aberta']) {
                return $this->erro(Response::HTTP_CONFLICT, 'loja_fechada', 'A loja está fechada e não recebe pedidos agora.'
                    .($loja['proxima_abertura'] !== null ? " Próxima abertura: {$loja['proxima_abertura']}." : ''));
            }

            $resultado = $criador->criar($canal, $dados->validated());
        }

        $this->vincularMensagemAoPedido($resultado->pedido?->id);

        if ($resultado->pedido?->trashed()) {
            return $this->pedidoIndisponivel();
        }

        return $this->json([
            'pedido_id' => $resultado->pedido?->id,
            'id_externo' => $resultado->pedidoExterno->id_externo,
            'status' => $resultado->pedidoExterno->status_externo,
            'alertas' => $resultado->pedidoExterno->alertas ?? [],
        ], $resultado->criado ? Response::HTTP_CREATED : Response::HTTP_OK);
    }

    /**
     * O PedidoExternoStatusObserver mantém o status_externo em dia; a consulta
     * ainda o acerta antes de responder (idempotente), como rede de segurança
     * para algum caminho que grave o status sem disparar eventos.
     */
    public function show(Request $request, string $idExterno): JsonResponse
    {
        $pedidoExterno = $this->pedidoDoCanal($request, $idExterno);
        $this->vincularMensagemAoPedido($pedidoExterno->pedido_id);
        $pedidoExterno->sincronizarStatus();

        return $this->json(SituacaoPedidoExterno::de($pedidoExterno));
    }

    public function cancelar(Request $request, string $idExterno, CancelamentoPedidoExterno $cancelamento): JsonResponse
    {
        $pedidoExterno = $this->pedidoDoCanal($request, $idExterno);
        $this->vincularMensagemAoPedido($pedidoExterno->pedido_id);
        $motivo = $request->input('motivo');

        if (! $cancelamento->solicitar($pedidoExterno, is_string($motivo) ? $motivo : null)) {
            return $this->erro(
                Response::HTTP_CONFLICT,
                'cancelamento_nao_permitido',
                'O pedido já está em preparo e não pode mais ser cancelado pelo app. A loja foi avisada do pedido de cancelamento.',
            );
        }

        return $this->json(SituacaoPedidoExterno::de($pedidoExterno->refresh()->load('pedido')));
    }

    /**
     * @throws HttpResponseException 404 quando o id_externo não é deste canal;
     *                               409 pedido_indisponivel quando o pedido foi excluído no ERP
     */
    private function pedidoDoCanal(Request $request, string $idExterno): PedidoExterno
    {
        $pedidoExterno = PedidoExterno::query()
            ->where('canal_id', $this->canal($request)->id)
            ->where('id_externo', $idExterno)
            ->with('pedido')
            ->first();

        if ($pedidoExterno === null || (! $pedidoExterno->ehTeste() && $pedidoExterno->pedido === null)) {
            throw new HttpResponseException($this->erro(Response::HTTP_NOT_FOUND, 'nao_encontrado', "Pedido {$idExterno} não encontrado neste canal."));
        }

        if ($pedidoExterno->pedido?->trashed()) {
            throw new HttpResponseException($this->pedidoIndisponivel());
        }

        return $pedidoExterno;
    }

    /**
     * Pedido excluído (soft delete) no ERP: o id_externo continua ocupado no
     * canal, então o POST não cria outro, e nem a consulta nem o cancelamento
     * têm o que mostrar. As três rotas respondem o mesmo 409.
     */
    private function pedidoIndisponivel(): JsonResponse
    {
        return $this->erro(Response::HTTP_CONFLICT, 'pedido_indisponivel', 'Este pedido foi excluído no ERP.');
    }

    /**
     * Na requisição do container (a mesma que passa pelos middlewares), e não
     * no Form Request, que é uma cópia com atributos próprios. Pedido de
     * teste não tem pedido no ERP: a mensagem fica sem.
     */
    private function vincularMensagemAoPedido(?int $pedidoId): void
    {
        request()->attributes->set(RegistraMensagemIntegracao::ATRIBUTO_PEDIDO, $pedidoId);
    }

    private function canal(Request $request): CanalIntegracao
    {
        return $request->attributes->get(AutenticaCanalIntegracao::ATRIBUTO);
    }

    private function erro(int $status, string $erro, string $mensagem): JsonResponse
    {
        return $this->json(['erro' => $erro, 'mensagem' => $mensagem], $status);
    }

    /** @param  array<string, mixed>  $corpo */
    private function json(array $corpo, int $status = Response::HTTP_OK): JsonResponse
    {
        return response()->json($corpo, $status, options: JSON_UNESCAPED_UNICODE);
    }
}

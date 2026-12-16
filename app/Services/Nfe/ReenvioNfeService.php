<?php

namespace App\Services\Nfe;

use App\Exceptions\NfeIoException;
use App\Models\Empresa;
use App\Models\NfEmissao;
use App\Models\NfeWebhook;
use App\Models\Venda;
use App\Services\NfeIoService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Envio/reenvio manual da NFC-e de uma venda finalizada (tabela de vendas):
 * cobre a venda cujo envio no ato falhou, nunca foi tentado ou teve a nota
 * cancelada. O número reservado é reaproveitado quando a nota nunca foi
 * autorizada (NfNumeracaoService::reservarPara).
 */
class ReenvioNfeService
{
    /** Status da venda em que a nota está viva ou em andamento: não dá para enviar outra. */
    private const STATUS_QUE_BLOQUEIAM = ['Issued', 'Processing', 'Created', 'CancelamentoSolicitado', 'CancelFailed'];

    public function __construct(
        private readonly NfeIoService $nfe,
        private readonly NfNumeracaoService $numeracao,
    ) {}

    public function motivoBloqueio(Venda $venda): ?string
    {
        if ($venda->venda_status !== 'FINALIZADA') {
            return 'Só vendas finalizadas geram NFC-e.';
        }

        if ($venda->temPedidoDeAppParceiro()) {
            return Venda::MOTIVO_SEM_NFE_APP_PARCEIRO;
        }

        if (! Empresa::first()?->nfeIoConfigurado()) {
            return 'A NFe.io não está configurada.';
        }

        if (! $venda->temItemFiscal()) {
            return 'Venda só de cortesia não gera NFC-e.';
        }

        $status = $venda->venda_status_nfe;

        if (in_array($status, self::STATUS_QUE_BLOQUEIAM, true) || $venda->nfEmissaoAtual?->status === NfEmissao::STATUS_AUTORIZADA) {
            return $status === 'Issued' || $venda->nfEmissaoAtual?->status === NfEmissao::STATUS_AUTORIZADA
                ? 'A NFC-e desta venda já está autorizada.'
                : "A NFC-e está em andamento ({$status}). Use \"Atualizar status\".";
        }

        // Reenviar reaproveita o número, que a SEFAZ já recusou por estar em outra nota.
        if ($venda->nfEmissaoAtual?->rejeitadaPorDuplicidade()) {
            return 'O número desta NFC-e já está em outra nota na SEFAZ. Use "Reemitir com novo número".';
        }

        return null;
    }

    /** A venda tem nota na NFe.io cujo resultado ainda não foi confirmado aqui? */
    public function podeAtualizarStatus(Venda $venda): bool
    {
        return filled($venda->venda_id_nfe) && ! in_array($venda->venda_status_nfe, ['Issued', 'Cancelled'], true);
    }

    /**
     * Envia a NFC-e e tenta já trazer o status. Devolve o status resultante.
     *
     * @throws NfeIoException
     */
    public function reenviar(Venda $venda): string
    {
        if ($motivo = $this->motivoBloqueio($venda)) {
            throw new NfeIoException($motivo);
        }

        $this->nfe->emitir($venda, NfEmissao::DECISAO_MANUAL);

        $venda = $venda->fresh();

        // A emissão é assíncrona: a consulta imediata só adianta o resultado e não desfaz o envio se falhar.
        try {
            return $this->nfe->sincronizarStatusLocal($venda);
        } catch (NfeIoException) {
            return $venda->venda_status_nfe ?? 'Processing';
        }
    }

    /**
     * Rejeição de duplicidade (o número já pertence a outra nota na SEFAZ, com
     * outra chave de acesso): reenviar com o mesmo número falharia sempre. O
     * número fica marcado como ocupado (NumeroDuplicado, fora da inutilização),
     * a venda solta a nota recusada e é reenviada com o próximo número livre.
     * $novoUltimoNumero avança a sequência antes, quando os números seguintes
     * também já foram usados (ex.: numeração antiga ou outro sistema).
     *
     * @throws NfeIoException
     */
    public function reemitirComNovoNumero(Venda $venda, ?int $novoUltimoNumero = null): string
    {
        $emissao = $venda->nfEmissaoAtual;

        if (! $emissao?->rejeitadaPorDuplicidade()) {
            throw new NfeIoException('A NFC-e desta venda não foi recusada por duplicidade de número.');
        }

        if ($novoUltimoNumero !== null) {
            if ($novoUltimoNumero <= $emissao->numero) {
                throw new NfeIoException("Para avançar a numeração, informe um número maior que {$emissao->numero}.");
            }

            try {
                $this->numeracao->definirUltimoNumero(max($novoUltimoNumero, $this->numeracao->proximoNumero($emissao->serie) - 1), $emissao->serie);
            } catch (InvalidArgumentException $e) {
                throw new NfeIoException($e->getMessage());
            }
        }

        DB::transaction(function () use ($venda, $emissao): void {
            $emissao->update(['status' => NfEmissao::STATUS_NUMERO_DUPLICADO]);
            $venda->update(['venda_id_nfe' => null, 'venda_status_nfe' => null]);
        });

        return $this->reenviar($venda->fresh());
    }

    /**
     * Nota que já ocupa o número recusado por duplicidade, achada nos webhooks
     * da NFe.io: pela chave informada na rejeição ou por outra nota autorizada
     * com o mesmo número. O caso comum é a própria venda: a 1ª tentativa foi
     * autorizada, mas o retorno não chegou e o reenvio saiu com outra chave.
     *
     * @return array{invoice_id: string, venda_id: ?int, status: ?string, recebido_em: Carbon, valor: ?float, pela_chave: bool}|null
     */
    public function notaQueOcupaONumero(Venda $venda): ?array
    {
        $emissao = $venda->nfEmissaoAtual;

        if (! $emissao?->rejeitadaPorDuplicidade()) {
            return null;
        }

        $chave = $emissao->chaveDaDuplicidade();

        $webhook = NfeWebhook::query()
            ->whereNotNull('nfw_invoice_id')
            ->where('nfw_invoice_id', '!=', (string) $emissao->nfeio_id)
            ->where(function ($query) use ($chave, $emissao): void {
                if ($chave !== null) {
                    $query->where('nfw_payload', 'like', "%{$chave}%");
                }

                $query->orWhere(fn ($query) => $query
                    ->where('nfw_payload->number', $emissao->numero)
                    ->where('nfw_payload->status', NfEmissao::STATUS_AUTORIZADA));
            })
            ->latest('id')
            ->first();

        if (! $webhook) {
            return null;
        }

        $payload = $webhook->nfw_payload ?? [];
        $valor = data_get($payload, 'totals.icms.invoiceAmount') ?? data_get($payload, 'totalAmount') ?? data_get($payload, 'amount');

        return [
            'invoice_id' => (string) $webhook->nfw_invoice_id,
            'venda_id' => Venda::where('venda_id_nfe', $webhook->nfw_invoice_id)->value('id') ?? $webhook->nfw_venda_id,
            'status' => $payload['status'] ?? null,
            'recebido_em' => $webhook->created_at,
            'valor' => is_numeric($valor) ? (float) $valor : null,
            'pela_chave' => $chave !== null && str_contains(json_encode($payload) ?: '', $chave),
        ];
    }

    /**
     * Assume como nota desta venda a NFC-e já autorizada que ocupa o número
     * (em vez de emitir outra): confere na NFe.io que ela está autorizada com
     * o mesmo número e não pertence a outra venda.
     *
     * @throws NfeIoException
     */
    public function vincularNotaAutorizada(Venda $venda, string $invoiceId): void
    {
        $emissao = $venda->nfEmissaoAtual;

        if (! $emissao?->rejeitadaPorDuplicidade()) {
            throw new NfeIoException('A NFC-e desta venda não foi recusada por duplicidade de número.');
        }

        if ($outraVenda = Venda::where('venda_id_nfe', $invoiceId)->whereKeyNot($venda->id)->value('id')) {
            throw new NfeIoException("Essa nota já está ligada à venda #{$outraVenda}.");
        }

        $retorno = $this->nfe->consultarStatus($invoiceId);
        $status = $retorno['status'] ?? null;

        if (! in_array($status, ['Issued', 'IssuedContingency'], true)) {
            throw new NfeIoException('A nota encontrada não está autorizada na NFe.io (status: '.($status ?? 'desconhecido').').');
        }

        if (isset($retorno['number']) && (int) $retorno['number'] !== (int) $emissao->numero) {
            throw new NfeIoException("A nota encontrada tem o número {$retorno['number']}, não {$emissao->numero}.");
        }

        DB::transaction(function () use ($venda, $emissao, $invoiceId, $status): void {
            $emissao->nfeio_id = $invoiceId;
            $emissao->atualizarStatus(NfEmissao::STATUS_AUTORIZADA);
            $venda->update(['venda_id_nfe' => $invoiceId, 'venda_status_nfe' => $status]);
        });
    }

    /**
     * @throws NfeIoException
     */
    public function atualizarStatus(Venda $venda): string
    {
        return $this->nfe->sincronizarStatusLocal($venda);
    }
}

<?php

namespace App\Services\Nfe;

use App\Exceptions\NfeIoException;
use App\Models\Empresa;
use App\Models\NfEmissao;
use App\Models\Venda;
use App\Services\NfeIoService;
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

        $conferencia = app(ConferenciaSefazNfceService::class)->conferir($emissao);

        if ($conferencia['autorizada'] !== null) {
            throw new NfeIoException("A NFC-e nº {$emissao->numero} desta venda já está autorizada na SEFAZ (chave {$conferencia['autorizada']['chave']}): use \"Conferir na SEFAZ\" para registrá-la, sem emitir outra nota.");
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
     * @throws NfeIoException
     */
    public function atualizarStatus(Venda $venda): string
    {
        return $this->nfe->sincronizarStatusLocal($venda);
    }
}

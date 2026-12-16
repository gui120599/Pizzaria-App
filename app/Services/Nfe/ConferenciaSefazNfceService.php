<?php

namespace App\Services\Nfe;

use App\Exceptions\NfeIoException;
use App\Models\Empresa;
use App\Models\NfEmissao;
use App\Services\NfeIoService;
use App\Services\Sefaz\Contracts\SefazClient;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Confere na SEFAZ se o número de uma NFC-e não autorizada aqui já tem nota
 * autorizada lá. Acontece quando a SEFAZ fica fora do ar: a NFe.io reenvia o
 * lote, a SEFAZ autoriza uma das tentativas mas a resposta se perde, e a nota
 * termina como "Error" na NFe.io (704 "emissão atrasada"). O reenvio seguinte
 * volta com "Duplicidade de NF-e, com diferença na Chave de Acesso".
 *
 * As chaves vêm da rejeição, da emissão e de todas as tentativas com o mesmo
 * número na NFe.io; cada uma é consultada na SEFAZ (NfeConsultaProtocolo).
 */
class ConferenciaSefazNfceService
{
    /** cStat de nota autorizada (100 = no prazo, 150 = fora do prazo). */
    public const CSTAT_AUTORIZADA = ['100', '150'];

    public function __construct(
        private readonly NfeIoService $nfeIo,
        private readonly SefazClient $sefaz,
    ) {}

    /**
     * @return array{
     *     autorizada: ?array{chave: string, protocolo: ?string, cstat: string, motivo: string, nfeio_id: ?string, valor: ?float},
     *     consultas: list<array{chave: string, cstat: string, motivo: string, protocolo: ?string, nfeio_id: ?string, nfeio_status: ?string, valor: ?float}>,
     *     erro: ?string,
     * }
     */
    public function conferir(NfEmissao $emissao): array
    {
        $tentativas = [];
        $erro = null;

        try {
            foreach ($this->nfeIo->listarNotas("number:{$emissao->numero}")['notas'] as $nota) {
                $chave = NfEmissao::chaveDoRetorno($nota);

                if ($chave !== null && (int) ($nota['serie'] ?? $emissao->serie) === (int) $emissao->serie) {
                    $tentativas[$chave] ??= [
                        'nfeio_id' => $nota['id'] ?? null,
                        'nfeio_status' => $nota['status'] ?? null,
                        'valor' => isset($nota['totals']['icms']['invoiceAmount']) ? (float) $nota['totals']['icms']['invoiceAmount'] : null,
                    ];
                }
            }
        } catch (NfeIoException $e) {
            $erro = $e->getMessage();
        }

        $chaves = collect([$emissao->chaveDaDuplicidade(), $emissao->chave_acesso, ...array_keys($tentativas)])
            ->filter(fn (?string $chave): bool => $chave !== null && $this->chaveDaEmissao($chave, $emissao))
            ->unique()
            ->values();

        $consultas = [];
        $autorizada = null;

        foreach ($chaves as $chave) {
            try {
                $situacao = $this->sefaz->consultarSituacao($chave);
            } catch (Throwable $e) {
                $erro = 'Falha ao consultar a SEFAZ: '.$e->getMessage();

                break;
            }

            $consulta = ['chave' => $chave, ...$situacao, ...($tentativas[$chave] ?? ['nfeio_id' => null, 'nfeio_status' => null, 'valor' => null])];
            $consultas[] = $consulta;

            if (in_array($situacao['cstat'], self::CSTAT_AUTORIZADA, true)) {
                $autorizada = [
                    'chave' => $chave,
                    'protocolo' => $situacao['protocolo'],
                    'cstat' => $situacao['cstat'],
                    'motivo' => $situacao['motivo'],
                    'nfeio_id' => $consulta['nfeio_id'],
                    'valor' => $consulta['valor'],
                ];

                break;
            }
        }

        return ['autorizada' => $autorizada, 'consultas' => $consultas, 'erro' => $erro];
    }

    /**
     * Registra como autorizada a nota achada na SEFAZ: a emissão fica com a
     * chave e o protocolo, e a venda passa a apontar para a tentativa da
     * NFe.io que tem essa chave. Nenhuma nota nova é emitida.
     *
     * @param  array{chave: string, protocolo: ?string, nfeio_id: ?string}  $autorizada
     *
     * @throws NfeIoException
     */
    public function registrarAutorizada(NfEmissao $emissao, array $autorizada): void
    {
        if ($emissao->status === NfEmissao::STATUS_AUTORIZADA) {
            throw new NfeIoException("A NFC-e nº {$emissao->numero} já está autorizada aqui.");
        }

        if (! $this->chaveDaEmissao($autorizada['chave'], $emissao)) {
            throw new NfeIoException('A chave não corresponde ao número, série e CNPJ desta NFC-e.');
        }

        DB::transaction(function () use ($emissao, $autorizada): void {
            $emissao->forceFill([
                'nfeio_id' => $autorizada['nfeio_id'] ?? $emissao->nfeio_id,
                'protocolo_autorizacao' => $autorizada['protocolo'],
            ]);
            $emissao->atualizarStatus(NfEmissao::STATUS_AUTORIZADA, chaveAcesso: $autorizada['chave']);

            $emissao->venda?->update([
                'venda_id_nfe' => $autorizada['nfeio_id'] ?? $emissao->venda->venda_id_nfe,
                'venda_status_nfe' => NfEmissao::STATUS_AUTORIZADA,
            ]);
        });
    }

    /** A chave é desta emissão: modelo, série, número e CNPJ do emitente batem. */
    public function chaveDaEmissao(string $chave, NfEmissao $emissao): bool
    {
        if (! preg_match('/^\d{44}$/', $chave)) {
            return false;
        }

        $cnpj = preg_replace('/\D/', '', (string) Empresa::first()?->empresa_cnpj);

        return (int) substr($chave, 20, 2) === (int) $emissao->modelo
            && (int) substr($chave, 22, 3) === (int) $emissao->serie
            && (int) substr($chave, 25, 9) === (int) $emissao->numero
            && ($cnpj === '' || substr($chave, 6, 14) === $cnpj);
    }
}

<?php

namespace App\Services\Sefaz;

use App\Exceptions\SefazAutenticacaoException;
use App\Exceptions\SefazIndisponivelException;
use App\Exceptions\SefazManifestacaoForaDoPrazoException;
use App\Models\Empresa;
use App\Services\Sefaz\Contracts\SefazClient;
use App\Services\Sefaz\Dto\SefazDocumentoCompleto;
use App\Services\Sefaz\Dto\SefazLoteDistribuicao;
use App\Services\Sefaz\Dto\SefazResumoDocumento;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use NFePHP\Common\Certificate;
use NFePHP\Common\Exception\CertificateException;
use NFePHP\NFe\Tools;
use Throwable;

/**
 * Implementação real de SefazClient sobre a lib nfephp-org/sped-nfe (SOAP +
 * certificado). A montagem do Tools (que já abre o certificado) é preguiçosa
 * — só acontece na primeira chamada de verdade, não na construção — assim
 * resolver esta classe via container nunca falha antes da hora (o chamador
 * decide quando checar Empresa::certificadoConfigurado()/certificadoVencido()).
 */
class SefazNfephpClient implements SefazClient
{
    private ?Tools $tools = null;

    public function __construct(private Empresa $empresa, private SefazRespostaDecoder $decoder) {}

    public function consultarPorChave(string $chave): SefazResumoDocumento|SefazDocumentoCompleto
    {
        $resposta = $this->chamar(
            fn () => $this->tools()->sefazDistDFe(chave: $chave),
            "consultarPorChave({$chave})",
        );

        return $this->decoder->decodeConsultaChave($resposta);
    }

    public function consultarPorNsu(int $ultNsu): SefazLoteDistribuicao
    {
        $resposta = $this->chamar(
            fn () => $this->tools()->sefazDistDFe(ultNSU: $ultNsu),
            "consultarPorNsu({$ultNsu})",
        );

        return $this->decoder->decodeLote($resposta);
    }

    public function manifestarCiencia(string $chave): void
    {
        $resposta = $this->chamar(
            fn () => $this->tools()->sefazManifesta($chave, Tools::EVT_CIENCIA),
            "manifestarCiencia({$chave})",
        );

        $this->conferirManifestacao($resposta, $chave, Tools::EVT_CIENCIA);
    }

    public function confirmarOperacao(string $chave): void
    {
        $resposta = $this->chamar(
            fn () => $this->tools()->sefazManifesta($chave, Tools::EVT_CONFIRMACAO),
            "confirmarOperacao({$chave})",
        );

        $this->conferirManifestacao($resposta, $chave, Tools::EVT_CONFIRMACAO);
    }

    /** @throws SefazAutenticacaoException se o certificado não abrir com a senha salva */
    public function consultarSituacao(string $chave): array
    {
        $tools = $this->tools();
        $tools->model((int) substr($chave, 20, 2) === 65 ? 65 : 55);

        try {
            $resposta = $this->chamar(fn (): string => $tools->sefazConsultaChave($chave), 'consulta de situação');
        } finally {
            $tools->model(55);
        }

        // O protNFe (quando existe) traz o cStat da nota; o primeiro cStat é o do retorno da consulta.
        preg_match_all('/<cStat>(\d+)<\/cStat>\s*<xMotivo>([^<]*)<\/xMotivo>/', $resposta, $status, PREG_SET_ORDER);
        $ultimo = end($status) ?: [null, '', 'Resposta sem cStat'];

        return [
            'cstat' => (string) $ultimo[1],
            'motivo' => html_entity_decode((string) $ultimo[2]),
            'protocolo' => preg_match('/<nProt>(\d+)<\/nProt>/', $resposta, $protocolo) ? $protocolo[1] : null,
        ];
    }

    private function tools(): Tools
    {
        return $this->tools ??= $this->montarTools($this->empresa);
    }

    /** @throws SefazAutenticacaoException */
    private function montarTools(Empresa $empresa): Tools
    {
        $conteudoPfx = Storage::disk('local')->get((string) $empresa->empresa_certificado_path);
        if ($conteudoPfx === null) {
            throw new SefazAutenticacaoException('Certificado digital não encontrado no disco.');
        }

        try {
            $certificado = Certificate::readPfx($conteudoPfx, (string) $empresa->empresa_certificado_senha);
        } catch (CertificateException $e) {
            throw new SefazAutenticacaoException('Certificado digital inválido ou senha incorreta.', previous: $e);
        }

        $configJson = json_encode([
            'atualizacao' => now()->toDateTimeString(),
            'tpAmb' => $empresa->empresa_sefaz_ambiente === 'producao' ? 1 : 2,
            'razaosocial' => (string) $empresa->empresa_razao_social,
            'cnpj' => preg_replace('/\D/', '', (string) $empresa->empresa_cnpj) ?? '',
            'siglaUF' => (string) $empresa->empresa_endereco_uf_estado,
            'schemes' => 'PL_009_V4',
            'versao' => '4.00',
        ]);

        $tools = new Tools($configJson, $certificado);
        $tools->model(55);

        return $tools;
    }

    /**
     * @throws SefazIndisponivelException
     */
    private function chamar(callable $chamada, string $operacao): string
    {
        try {
            $resposta = $chamada();
            // Primeiro cStat do envelope = status do retorno (retDistDFeInt/retEnvEvento).
            $status = preg_match('/<cStat>(\d+)<\/cStat>\s*<xMotivo>([^<]*)<\/xMotivo>/', $resposta, $m) ? "cStat {$m[1]} — {$m[2]}" : 'sem cStat';
            Log::channel('sefaz')->info("SEFAZ {$operacao}: {$status}");

            return $resposta;
        } catch (Throwable $e) {
            Log::channel('sefaz')->warning("SEFAZ {$operacao}: falhou — {$e->getMessage()}");

            throw new SefazIndisponivelException("Falha ao comunicar com a SEFAZ ({$operacao}): {$e->getMessage()}", previous: $e);
        }
    }

    /**
     * Confere o cStat do evento de manifestação. Idempotente: cStat 573
     * (Duplicidade de Evento) significa que a ciência já tinha sido
     * registrada antes — não é erro.
     *
     * A resposta crua da lib é o envelope SOAP completo, então o retEvento
     * fica vários níveis abaixo da raiz (dentro de retEnvEvento) — por isso
     * o XPath usa "//" em vez de caminho relativo à raiz. Como fallback,
     * confere também o cStat do lote (retEnvEvento), caso a SEFAZ rejeite
     * o lote inteiro antes de processar o evento individual.
     *
     * cStat 596 (evento após o prazo) vira SefazManifestacaoForaDoPrazoException
     * com orientação específica: Ciência só vale até 10 dias da autorização
     * (aí cabe a Confirmação da Operação); Confirmação só até 90 dias (aí só
     * resta o upload manual do XML).
     */
    private function conferirManifestacao(string $resposta, string $chave, int $tpEvento): void
    {
        $semNamespace = preg_replace('/xmlns="[^"]*"/', '', $resposta);
        libxml_use_internal_errors(true);
        $xml = simplexml_load_string($semNamespace);
        libxml_clear_errors();

        $cStat = trim((string) ($xml?->xpath('//retEvento/infEvento/cStat')[0] ?? $xml?->xpath('//retEnvEvento/cStat')[0] ?? ''));
        $xMotivo = trim((string) ($xml?->xpath('//retEvento/infEvento/xMotivo')[0] ?? $xml?->xpath('//retEnvEvento/xMotivo')[0] ?? ''));

        $sucesso = in_array($cStat, ['135', '136', '155', '573'], true);

        $evento = $tpEvento === Tools::EVT_CONFIRMACAO ? 'Confirmação da operação' : 'Manifestação de ciência';

        Log::channel('sefaz')->info("{$evento} ({$chave}): cStat {$cStat} — {$xMotivo}");

        if ($cStat === '596') {
            throw new SefazManifestacaoForaDoPrazoException($tpEvento === Tools::EVT_CONFIRMACAO
                ? 'A nota passou do prazo de 90 dias para manifestação na SEFAZ. Peça o XML ao fornecedor e use "Importar XML".'
                : 'A nota tem mais de 10 dias e a SEFAZ não aceita mais a ciência da operação. Use "Confirmar recebimento e importar".');
        }

        if (! $sucesso) {
            throw new SefazIndisponivelException("Falha ao registrar {$evento} da nota: {$xMotivo} (cStat {$cStat}).");
        }
    }
}

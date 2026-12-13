<?php

namespace App\Services\Integracao\Repasses;

use App\Exceptions\RepasseAppException;
use Illuminate\Support\Str;
use OpenSpout\Reader\CSV\Options as OpcoesCsv;
use OpenSpout\Reader\CSV\Reader as LeitorCsv;
use OpenSpout\Reader\ReaderInterface;
use OpenSpout\Reader\XLSX\Options as OpcoesXlsx;
use OpenSpout\Reader\XLSX\Reader as LeitorXlsx;
use Throwable;

/**
 * Lê a planilha de repasse de um app (D58), CSV ou XLSX, com o openspout.
 *
 * - **Cabeçalho:** a primeira linha com a coluna do id do pedido (linhas de
 *   título acima dela são puladas). As colunas são achadas pelo
 *   mapeamento do canal (CanalIntegracao::repasseColunas()), comparando os
 *   nomes sem maiúsculas, acentos, espaços e pontuação. As quatro colunas
 *   (`id_externo`, `bruto`, `comissao`, `liquido`) são obrigatórias.
 * - **CSV:** separador detectado no cabeçalho (`;`, `,` ou tabulação, o que
 *   mais aparecer) e arquivo fora do UTF-8 lido como Windows-1252 (o padrão
 *   do Excel em português).
 * - **Números:** aceita o formato brasileiro (1.234,56) e o americano
 *   (1,234.56), com ou sem "R$", e negativo com "-" ou entre parênteses.
 *   O separador decimal é o último entre `.` e `,`; com um só tipo de
 *   separador, ele é decimal, salvo quando aparece mais de uma vez (milhar).
 *   Recusa (com a linha e o valor) o que não dá para ler sem chutar: um
 *   separador só seguido de exatamente 3 dígitos ("1.234" ou "1,234", milhar
 *   ou centavos?) e mais de 2 casas decimais.
 * - **Linhas:** linha sem `id_externo` é ignorada (linha em branco), e a com
 *   "Total", "Totais" ou "Total geral" no lugar do id (linha de total).
 *   Mais de MAXIMO_LINHAS linhas de pedido é erro (divida o extrato).
 *   Linhas com o mesmo `id_externo` são somadas numa só (o app pode mandar a
 *   venda e um acerto do mesmo pedido em linhas separadas). Comissão vazia
 *   vale zero; bruto ou líquido vazio é erro.
 *
 * Erros saem como RepasseAppException, com a linha da planilha.
 */
class LeitorPlanilhaRepasse
{
    /** Textos (normalizados) que marcam a linha de total na coluna do pedido. */
    private const IDS_DE_TOTAL = ['total', 'totais', 'totalgeral'];

    /** Linhas de pedido aceitas numa planilha (um repasse grande se divide por período). */
    public const MAXIMO_LINHAS = 5000;

    /** Bytes lidos do começo do CSV para achar o separador e a codificação. */
    private const AMOSTRA_BYTES = 65536;

    private const CAMPOS_ROTULOS = [
        'id_externo' => 'id do pedido',
        'bruto' => 'bruto',
        'comissao' => 'comissão',
        'liquido' => 'líquido',
    ];

    /**
     * @param  array{id_externo: string, bruto: string, comissao: string, liquido: string}  $colunas  campo => cabeçalho
     * @param  string|null  $extensao  csv, txt ou xlsx; sem ela, vale a do arquivo
     * @return array<string, array{id_externo: string, bruto: int, comissao: int, liquido: int, linha: int}> por id_externo, valores em centavos
     *
     * @throws RepasseAppException
     */
    public function ler(string $caminho, array $colunas, ?string $extensao = null): array
    {
        if (! is_file($caminho) || ! is_readable($caminho)) {
            throw new RepasseAppException('Não foi possível abrir a planilha do repasse.');
        }

        $leitor = $this->leitor($caminho, Str::lower($extensao ?? pathinfo($caminho, PATHINFO_EXTENSION)));

        try {
            $leitor->open($caminho);

            return $this->linhas($leitor, $colunas);
        } catch (RepasseAppException $erro) {
            throw $erro;
        } catch (Throwable $erro) {
            throw new RepasseAppException('Não foi possível ler a planilha do repasse: confira se é um CSV ou XLSX válido.', previous: $erro);
        } finally {
            $leitor->close();
        }
    }

    /**
     * Número em centavos, no formato brasileiro ou americano; null quando vazio.
     *
     * @throws RepasseAppException
     */
    public static function centavos(mixed $valor, string $contexto = ''): ?int
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        if (is_int($valor) || is_float($valor)) {
            return (int) round($valor * 100);
        }

        if (! is_string($valor)) {
            throw new RepasseAppException(trim("{$contexto} o valor não é um número."));
        }

        $texto = str_replace(['R$', ' ', "\u{00A0}"], '', trim($valor));
        $negativo = false;

        if (preg_match('/^\((.*)\)$/', $texto, $entreParenteses) === 1) {
            $negativo = true;
            $texto = $entreParenteses[1];
        }

        if (str_starts_with($texto, '-')) {
            $negativo = ! $negativo;
            $texto = substr($texto, 1);
        }

        if ($texto === '') {
            return null;
        }

        if (preg_match('/^[\d.,]+$/', $texto) !== 1) {
            throw new RepasseAppException(trim("{$contexto} \"{$valor}\" não é um número."));
        }

        $texto = self::normalizarSeparadores($texto, $valor, $contexto);

        if (! is_numeric($texto)) {
            throw new RepasseAppException(trim("{$contexto} \"{$valor}\" não é um número."));
        }

        $centavos = (int) round(((float) $texto) * 100);

        return $negativo ? -$centavos : $centavos;
    }

    /**
     * Deixa só o ponto como separador decimal, sem separador de milhar.
     *
     * @throws RepasseAppException valor ambíguo ou com mais de 2 casas decimais
     */
    private static function normalizarSeparadores(string $texto, string $original, string $contexto): string
    {
        $ultimoPonto = strrpos($texto, '.');
        $ultimaVirgula = strrpos($texto, ',');

        if ($ultimoPonto !== false && $ultimaVirgula !== false) {
            $decimal = $ultimoPonto > $ultimaVirgula ? '.' : ',';
            $milhar = $decimal === '.' ? ',' : '.';
            self::conferirCasasDecimais($texto, max($ultimoPonto, $ultimaVirgula), $original, $contexto);

            return str_replace([$milhar, $decimal], ['', '.'], $texto);
        }

        $separador = $ultimoPonto !== false ? '.' : ($ultimaVirgula !== false ? ',' : null);

        if ($separador === null) {
            return $texto;
        }

        if (substr_count($texto, $separador) > 1) {
            return str_replace($separador, '', $texto);
        }

        $posicao = (int) strrpos($texto, $separador);

        if (strlen($texto) - $posicao - 1 === 3) {
            throw new RepasseAppException(trim("{$contexto} \"{$original}\" é ambíguo (milhar ou centavos?): escreva com os centavos, como 1.234,00 ou 1,23."));
        }

        self::conferirCasasDecimais($texto, $posicao, $original, $contexto);

        return str_replace($separador, '.', $texto);
    }

    /** @throws RepasseAppException */
    private static function conferirCasasDecimais(string $texto, int $posicaoDecimal, string $original, string $contexto): void
    {
        if (strlen($texto) - $posicaoDecimal - 1 > 2) {
            throw new RepasseAppException(trim("{$contexto} \"{$original}\" tem mais de 2 casas decimais."));
        }
    }

    /** @throws RepasseAppException */
    private function leitor(string $caminho, string $extensao): ReaderInterface
    {
        if ($extensao === 'xlsx') {
            $opcoes = new OpcoesXlsx;
            $opcoes->SHOULD_PRESERVE_EMPTY_ROWS = true;

            return new LeitorXlsx($opcoes);
        }

        if (in_array($extensao, ['csv', 'txt'], true)) {
            $amostra = self::semCaractereCortado((string) file_get_contents($caminho, length: self::AMOSTRA_BYTES));
            $opcoes = new OpcoesCsv;
            $opcoes->SHOULD_PRESERVE_EMPTY_ROWS = true;
            $opcoes->FIELD_DELIMITER = $this->separador($amostra);
            $opcoes->ENCODING = mb_check_encoding($amostra, 'UTF-8') ? 'UTF-8' : 'Windows-1252';

            return new LeitorCsv($opcoes);
        }

        throw new RepasseAppException('Formato de planilha não aceito: envie um arquivo CSV ou XLSX.');
    }

    /**
     * Tira do fim da amostra a sequência UTF-8 cortada no meio (a amostra
     * para num número fixo de bytes), para um arquivo UTF-8 válido não ser
     * lido como Windows-1252.
     */
    public static function semCaractereCortado(string $amostra): string
    {
        $tamanho = strlen($amostra);

        for ($voltar = 1; $voltar <= min(4, $tamanho); $voltar++) {
            $byte = ord($amostra[$tamanho - $voltar]);

            if (($byte & 0xC0) === 0x80) {
                continue;
            }

            $esperado = match (true) {
                $byte >= 0xF0 => 4,
                $byte >= 0xE0 => 3,
                $byte >= 0xC0 => 2,
                default => 1,
            };

            return $esperado > $voltar ? substr($amostra, 0, $tamanho - $voltar) : $amostra;
        }

        return $amostra;
    }

    /**
     * O separador que mais aparece na primeira linha que tem algum (pula
     * linhas de título); na dúvida, vírgula.
     */
    private function separador(string $amostra): string
    {
        $cabecalho = collect(preg_split('/\R/', $amostra) ?: [])->first(fn (string $linha): bool => strpbrk($linha, ";,\t") !== false) ?? '';
        $contagem = [';' => substr_count($cabecalho, ';'), ',' => substr_count($cabecalho, ','), "\t" => substr_count($cabecalho, "\t")];
        arsort($contagem);

        return reset($contagem) > 0 ? (string) array_key_first($contagem) : ',';
    }

    /**
     * @param  array{id_externo: string, bruto: string, comissao: string, liquido: string}  $colunas
     * @return array<string, array{id_externo: string, bruto: int, comissao: int, liquido: int, linha: int}>
     *
     * @throws RepasseAppException
     */
    private function linhas(ReaderInterface $leitor, array $colunas): array
    {
        $indices = null;
        $primeiraLinha = null;
        $linhas = [];
        $linhasDePedido = 0;

        foreach ($leitor->getSheetIterator() as $planilha) {
            foreach ($planilha->getRowIterator() as $numero => $linha) {
                $valores = $linha->toArray();

                if ($this->vazia($valores)) {
                    continue;
                }

                if ($indices === null) {
                    $primeiraLinha ??= $valores;

                    if ($this->temColunaDoPedido($valores, $colunas)) {
                        $indices = $this->indices($valores, $colunas);
                    }

                    continue;
                }

                $idExterno = trim((string) ($valores[$indices['id_externo']] ?? ''));

                if ($idExterno === '' || in_array(self::normalizarCabecalho($idExterno), self::IDS_DE_TOTAL, true)) {
                    continue;
                }

                if (++$linhasDePedido > self::MAXIMO_LINHAS) {
                    throw new RepasseAppException(sprintf(
                        'A planilha tem mais de %s linhas de pedido: divida o extrato em repasses menores (por período).',
                        number_format(self::MAXIMO_LINHAS, 0, ',', '.'),
                    ));
                }

                $bruto = $this->valor($valores, $indices, 'bruto', $numero, obrigatorio: true);
                $comissao = $this->valor($valores, $indices, 'comissao', $numero, obrigatorio: false);
                $liquido = $this->valor($valores, $indices, 'liquido', $numero, obrigatorio: true);

                if (isset($linhas[$idExterno])) {
                    $linhas[$idExterno]['bruto'] += $bruto;
                    $linhas[$idExterno]['comissao'] += $comissao;
                    $linhas[$idExterno]['liquido'] += $liquido;

                    continue;
                }

                $linhas[$idExterno] = [
                    'id_externo' => $idExterno,
                    'bruto' => $bruto,
                    'comissao' => $comissao,
                    'liquido' => $liquido,
                    'linha' => (int) $numero,
                ];
            }

            break;
        }

        if ($primeiraLinha === null) {
            throw new RepasseAppException('A planilha do repasse está vazia.');
        }

        if ($indices === null) {
            $this->indices($primeiraLinha, $colunas);
        }

        if ($linhas === []) {
            throw new RepasseAppException('A planilha do repasse não tem nenhuma linha de pedido.');
        }

        return $linhas;
    }

    /**
     * @param  list<mixed>  $valores
     * @param  array{id_externo: string, bruto: string, comissao: string, liquido: string}  $colunas
     */
    private function temColunaDoPedido(array $valores, array $colunas): bool
    {
        $procurado = self::normalizarCabecalho($colunas['id_externo']);

        foreach ($valores as $valor) {
            if (is_scalar($valor) && self::normalizarCabecalho((string) $valor) === $procurado) {
                return true;
            }
        }

        return false;
    }

    /**
     * Índice de cada campo no cabeçalho.
     *
     * @param  list<mixed>  $cabecalho
     * @param  array{id_externo: string, bruto: string, comissao: string, liquido: string}  $colunas
     * @return array{id_externo: int, bruto: int, comissao: int, liquido: int}
     *
     * @throws RepasseAppException
     */
    private function indices(array $cabecalho, array $colunas): array
    {
        $normalizado = array_map(fn (mixed $nome): string => self::normalizarCabecalho((string) $nome), $cabecalho);
        $indices = [];
        $faltando = [];

        foreach (self::CAMPOS_ROTULOS as $campo => $rotulo) {
            $indice = array_search(self::normalizarCabecalho($colunas[$campo]), $normalizado, true);

            if ($indice === false) {
                $faltando[] = "\"{$colunas[$campo]}\" ({$rotulo})";

                continue;
            }

            $indices[$campo] = $indice;
        }

        if ($faltando !== []) {
            $encontradas = collect($cabecalho)->map(fn (mixed $nome): string => trim((string) $nome))->filter()->implode(', ');

            throw new RepasseAppException(sprintf(
                'A planilha não tem %s: %s. Colunas encontradas: %s. Ajuste o mapeamento das colunas no canal ou a planilha.',
                count($faltando) === 1 ? 'a coluna obrigatória' : 'as colunas obrigatórias',
                implode(', ', $faltando),
                $encontradas !== '' ? $encontradas : 'nenhuma',
            ));
        }

        return $indices;
    }

    /**
     * @param  list<mixed>  $valores
     * @param  array{id_externo: int, bruto: int, comissao: int, liquido: int}  $indices
     *
     * @throws RepasseAppException
     */
    private function valor(array $valores, array $indices, string $campo, int $numero, bool $obrigatorio): int
    {
        $rotulo = self::CAMPOS_ROTULOS[$campo];
        $centavos = self::centavos($valores[$indices[$campo]] ?? null, "Linha {$numero}, coluna {$rotulo}:");

        if ($centavos === null && $obrigatorio) {
            throw new RepasseAppException("Linha {$numero}: falta o valor {$rotulo}.");
        }

        return $centavos ?? 0;
    }

    /** @param  list<mixed>  $valores */
    private function vazia(array $valores): bool
    {
        foreach ($valores as $valor) {
            if ($valor !== null && trim((string) (is_scalar($valor) ? $valor : '-')) !== '') {
                return false;
            }
        }

        return true;
    }

    private static function normalizarCabecalho(string $nome): string
    {
        $semBom = preg_replace('/^\x{FEFF}/u', '', $nome) ?? $nome;

        $semMoeda = str_replace('r$', '', Str::lower(Str::ascii($semBom)));

        return preg_replace('/[^a-z0-9]/', '', $semMoeda) ?? '';
    }
}

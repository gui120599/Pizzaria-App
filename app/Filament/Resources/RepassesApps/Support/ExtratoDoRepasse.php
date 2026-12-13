<?php

namespace App\Filament\Resources\RepassesApps\Support;

use App\Enums\ModoRepasseApp;
use App\Enums\StatusRepasseApp;
use App\Exceptions\RepasseAppException;
use App\Models\CanalIntegracao;
use App\Models\IntegracaoRepasse;
use App\Services\Integracao\Repasses\MontadorRepasse;
use App\Services\Integracao\Repasses\PrevisaoRepasse;
use App\Services\Integracao\Repasses\ResultadoConferenciaRepasse;
use Carbon\CarbonImmutable;
use Filament\Notifications\Notification;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Throwable;

/**
 * A etapa "Extrato" do repasse (D58), comum ao novo repasse e ao "Refazer
 * conferência": monta o rascunho com os pedidos do período e aplica o
 * extrato por totais ou por planilha, numa transação só (se a planilha for
 * recusada, nada fica gravado).
 *
 * A planilha chega como upload temporário (FileUpload com storeFiles(false)):
 * é copiada para o disco privado (`local`, pasta DIRETORIO) e lida de lá; o
 * caminho fica em `integracao_repasses.arquivo`. Se a leitura falhar, a cópia
 * é apagada e nada fica gravado. Depois de gravar, a planilha anterior do
 * rascunho (lida do repasse que o montar() devolve, dentro da transação) é
 * apagada quando foi trocada ou o modo virou por totais.
 */
class ExtratoDoRepasse
{
    public const DISCO = 'local';

    public const DIRETORIO = 'integracao/repasses';

    /**
     * Monta (ou remonta) o rascunho e aplica o extrato.
     *
     * @param  array<string, mixed>  $dados  modo, bruto, comissao, taxas, liquido, planilha, data_credito, conta_destino_id
     *
     * @throws RepasseAppException
     */
    public static function montarEAplicar(CanalIntegracao $canal, CarbonImmutable|string $inicio, CarbonImmutable|string $fim, array $dados, ?IntegracaoRepasse $repasse = null): ResultadoConferenciaRepasse
    {
        $arquivoAnterior = null;
        $gravados = [];

        try {
            $resultado = DB::transaction(function () use ($canal, $inicio, $fim, $dados, $repasse, &$gravados, &$arquivoAnterior): ResultadoConferenciaRepasse {
                $montador = app(MontadorRepasse::class);
                $repasse = $montador->montar($canal, $inicio, $fim, $repasse);
                $arquivoAnterior = $repasse->arquivo;

                if (self::modo($dados) === ModoRepasseApp::TOTAIS) {
                    $repasse->forceFill(['arquivo' => null])->save();

                    return $montador->informarTotais(
                        $repasse,
                        self::numero($dados['bruto'] ?? null),
                        self::numero($dados['comissao'] ?? null),
                        self::numero($dados['taxas'] ?? null),
                        self::numero($dados['liquido'] ?? null),
                        $dados['data_credito'] ?? null,
                        self::inteiroOuNulo($dados['conta_destino_id'] ?? null),
                    );
                }

                $montador->informarCredito($repasse, $dados['data_credito'] ?? null, self::inteiroOuNulo($dados['conta_destino_id'] ?? null));
                $planilha = self::planilhaEnviada($dados['planilha'] ?? null);

                if ($planilha !== null) {
                    $extensao = Str::lower($planilha->getClientOriginalExtension()) ?: 'csv';
                    $caminho = self::DIRETORIO.'/'.Str::uuid().'.'.$extensao;
                    Storage::disk(self::DISCO)->put($caminho, (string) $planilha->get());
                    $gravados[] = $caminho;
                    $resultado = $montador->importarPlanilha($repasse, Storage::disk(self::DISCO)->path($caminho), $extensao);
                    $repasse->forceFill(['arquivo' => $caminho])->save();
                    $resultado->repasse->forceFill(['arquivo' => $caminho])->syncOriginal();

                    return $resultado;
                }

                if (blank($repasse->arquivo) || ! Storage::disk(self::DISCO)->exists($repasse->arquivo)) {
                    throw new RepasseAppException('Envie a planilha de repasse do app.');
                }

                return $montador->importarPlanilha($repasse, Storage::disk(self::DISCO)->path($repasse->arquivo));
            });
        } catch (Throwable $erro) {
            foreach ($gravados as $caminho) {
                Storage::disk(self::DISCO)->delete($caminho);
            }

            throw $erro;
        }

        $arquivoAtual = $resultado->repasse->arquivo;

        if (filled($arquivoAnterior) && $arquivoAnterior !== $arquivoAtual) {
            Storage::disk(self::DISCO)->delete($arquivoAnterior);
        }

        return $resultado;
    }

    /** Apaga a planilha anexada do rascunho excluído (o registro some com as linhas). */
    public static function apagarArquivo(IntegracaoRepasse $repasse): void
    {
        if (filled($repasse->arquivo)) {
            Storage::disk(self::DISCO)->delete($repasse->arquivo);
        }
    }

    /** Notificação do resultado da conferência: divergências e avisos. */
    public static function notificar(ResultadoConferenciaRepasse $resultado, string $titulo): void
    {
        $linhas = [];

        if ($resultado->divergencias > 0) {
            $linhas[] = $resultado->divergencias === 1
                ? '1 divergência para tratar antes de confirmar.'
                : "{$resultado->divergencias} divergências para tratar antes de confirmar.";
        }

        array_push($linhas, ...$resultado->avisos);

        Notification::make()
            ->title($titulo)
            ->body($linhas === [] ? 'Sem divergências: confira os valores e confirme.' : self::lista($linhas))
            ->status($resultado->divergencias > 0 || $resultado->avisos !== [] ? 'warning' : 'success')
            ->send();
    }

    /**
     * Sugestão de período e conta para o canal: começa no dia seguinte ao
     * último repasse confirmado (ou no pedido pendente mais antigo, ou uma
     * semana atrás) e vai até ontem.
     *
     * @return array{periodo_inicio: ?string, periodo_fim: string, conta_destino_id: ?int}
     */
    public static function sugestao(?int $canalId): array
    {
        $ontem = CarbonImmutable::yesterday();
        $canal = $canalId === null ? null : CanalIntegracao::find($canalId);

        if ($canal === null) {
            return ['periodo_inicio' => $ontem->subDays(6)->toDateString(), 'periodo_fim' => $ontem->toDateString(), 'conta_destino_id' => null];
        }

        $ultimoFim = $canal->repasses()->where('status', StatusRepasseApp::CONFIRMADO)->max('periodo_fim');
        $maisAntigo = $canal->pedidosExternos()->reais()->semRepasse()->whereNotNull('pedido_id')->whereIn('status_externo', PrevisaoRepasse::STATUS_QUE_ENTRAM)->min('created_at');

        $inicio = match (true) {
            $ultimoFim !== null => CarbonImmutable::parse($ultimoFim)->addDay(),
            $maisAntigo !== null => CarbonImmutable::parse($maisAntigo)->startOfDay(),
            default => $ontem->subDays(6),
        };

        return [
            'periodo_inicio' => $inicio->min($ontem)->toDateString(),
            'periodo_fim' => $ontem->toDateString(),
            'conta_destino_id' => $canal->conta_destino_repasse_id,
        ];
    }

    /** @param  list<string>  $linhas */
    public static function lista(array $linhas): HtmlString
    {
        return new HtmlString(collect($linhas)->map(fn (string $linha): string => '• '.e($linha))->implode('<br>'));
    }

    /** Valor de um campo Money (decimal já desidratado ou texto "1.234,56"). */
    public static function numero(mixed $valor): float
    {
        if ($valor === null || $valor === '') {
            return 0.0;
        }

        if (is_int($valor) || is_float($valor)) {
            return round((float) $valor, 2);
        }

        return round((float) str_replace(['.', ','], ['', '.'], (string) $valor), 2);
    }

    /** Valor para preencher um campo Money a partir do decimal gravado. */
    public static function dinheiro(mixed $valor): ?string
    {
        return $valor === null ? null : number_format((float) $valor, 2, ',', '.');
    }

    /** @param  array<string, mixed>  $dados */
    private static function modo(array $dados): ModoRepasseApp
    {
        $modo = $dados['modo'] ?? ModoRepasseApp::TOTAIS;

        return $modo instanceof ModoRepasseApp ? $modo : ModoRepasseApp::from((string) $modo);
    }

    private static function planilhaEnviada(mixed $estado): ?UploadedFile
    {
        if (is_array($estado)) {
            $estado = collect($estado)->first();
        }

        return $estado instanceof UploadedFile ? $estado : null;
    }

    private static function inteiroOuNulo(mixed $valor): ?int
    {
        return blank($valor) ? null : (int) $valor;
    }
}

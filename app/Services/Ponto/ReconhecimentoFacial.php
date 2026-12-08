<?php

namespace App\Services\Ponto;

use App\Exceptions\PontoException;
use App\Models\Colaborador;
use App\Models\ColaboradorRosto;
use App\Models\PontoHistorico;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Ponto pelo rosto. O navegador (face-api) transforma o rosto num vetor de
 * 128 números; aqui só guardamos esses vetores (criptografados) e
 * comparamos pela distância euclidiana. Nenhuma foto entra no cadastro.
 */
class ReconhecimentoFacial
{
    public const DIMENSOES = 128;

    /**
     * Troca as amostras do colaborador pelas novas.
     *
     * @param  list<mixed>  $amostras  vetores vindos do navegador
     *
     * @throws PontoException
     */
    public function cadastrar(Colaborador $colaborador, array $amostras, bool $consentimento, User $gestor): void
    {
        if (! $consentimento) {
            throw new PontoException('Registre o consentimento do colaborador para guardar a assinatura do rosto.');
        }

        if (! $colaborador->estaAtivoEm(now())) {
            throw new PontoException("{$colaborador->nome} não está ativo.");
        }

        $minimo = max(1, (int) config('ponto.facial.amostras', 3));
        $vetores = array_map(fn (mixed $amostra): array => self::vetor($amostra), array_values($amostras));

        if (count($vetores) < $minimo) {
            throw new PontoException("Capture pelo menos {$minimo} amostras do rosto.");
        }

        if (count($vetores) > 10) {
            throw new PontoException('Amostras demais. Capture de novo.');
        }

        DB::transaction(function () use ($colaborador, $vetores, $gestor): void {
            $colaborador->rostos()->delete();

            foreach ($vetores as $vetor) {
                $colaborador->rostos()->create([
                    'descritor' => $vetor,
                    'consentimento_em' => now(),
                    'cadastrado_por' => $gestor->id,
                ]);
            }

            PontoHistorico::registrar($colaborador, 'rosto_cadastrado', ['amostras' => count($vetores)], $gestor->id);
        });
    }

    public function remover(Colaborador $colaborador, User $gestor): void
    {
        DB::transaction(function () use ($colaborador, $gestor): void {
            $removidas = $colaborador->rostos()->delete();

            if ($removidas > 0) {
                PontoHistorico::registrar($colaborador, 'rosto_removido', ['amostras' => $removidas], $gestor->id);
            }
        });
    }

    /**
     * Colaborador ativo mais parecido, se estiver abaixo do limiar e sem
     * empate com outro colaborador.
     *
     * @throws PontoException rosto não reconhecido ou parecido demais com mais de um colaborador
     */
    public function identificar(mixed $descritor): Colaborador
    {
        $vetor = self::vetor($descritor);
        $limiar = (float) config('ponto.facial.limiar', 0.5);
        $margem = (float) config('ponto.facial.margem', 0.06);

        /** @var array<int, float> $menores colaborador_id → menor distância entre as amostras */
        $menores = [];

        ColaboradorRosto::query()
            ->whereHas('colaborador', fn ($query) => $query->ativos())
            ->get(['id', 'colaborador_id', 'descritor'])
            ->each(function (ColaboradorRosto $rosto) use ($vetor, &$menores): void {
                $distancia = self::distancia($vetor, (array) $rosto->descritor);
                $menores[$rosto->colaborador_id] = min($menores[$rosto->colaborador_id] ?? INF, $distancia);
            });

        asort($menores);
        $ids = array_keys($menores);

        if ($ids === [] || $menores[$ids[0]] >= $limiar) {
            throw new PontoException('Rosto não reconhecido. Use o seu código.');
        }

        if (isset($ids[1]) && $margem > $menores[$ids[1]] - $menores[$ids[0]]) {
            throw new PontoException('Não deu para ter certeza de quem é. Use o seu código.');
        }

        return Colaborador::query()->ativos()->findOrFail($ids[0]);
    }

    /** @param  list<float>  $a */
    public static function distancia(array $a, array $b): float
    {
        if (count($a) !== count($b)) {
            return INF;
        }

        $soma = 0.0;

        foreach ($a as $i => $valor) {
            $soma += ($valor - (float) $b[$i]) ** 2;
        }

        return sqrt($soma);
    }

    /**
     * @return list<float>
     *
     * @throws PontoException
     */
    private static function vetor(mixed $valor): array
    {
        if (! is_array($valor) || count($valor) !== self::DIMENSOES || ! array_is_list($valor)) {
            throw new PontoException('A leitura do rosto veio incompleta. Tente de novo.');
        }

        return array_map(function (mixed $numero): float {
            if ((! is_int($numero) && ! is_float($numero)) || ! is_finite((float) $numero) || abs((float) $numero) > 1) {
                throw new PontoException('A leitura do rosto veio inválida. Tente de novo.');
            }

            return (float) $numero;
        }, $valor);
    }
}

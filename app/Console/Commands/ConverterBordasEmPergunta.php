<?php

namespace App\Console\Commands;

use App\Models\Adicional;
use App\Models\Categoria;
use App\Models\Pergunta;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Bordas cadastradas como Adicional viram a pergunta "Escolha a borda" da
 * categoria (no máximo uma borda por item). Assim o catálogo dos apps de
 * delivery publica a borda como escolha única, a pizza de vários sabores
 * oferece a borda sem depender da interseção de adicionais, e a cozinha lê
 * a borda da resposta (RoteadorProducao::borda()).
 *
 * Borda = adicional cujo nome contém "borda". Por categoria: cria a pergunta
 * com uma opção por borda vinculada a algum produto da categoria (mesmo nome
 * e valor) e desfaz esses vínculos de adicional nos produtos da categoria. O
 * adicional continua cadastrado (outras categorias podem usar).
 *
 * Sem opções: mostra o que faria nas categorias que permitem sabores.
 * --categoria=ID (repetível) escolhe as categorias. --aplicar grava.
 * Categoria que já tem pergunta de borda ativa é pulada.
 */
class ConverterBordasEmPergunta extends Command
{
    protected $signature = 'cardapio:converter-bordas
        {--categoria=* : IDs das categorias (padrão: as que permitem sabores)}
        {--aplicar : Grava a conversão (sem esta opção só mostra o que mudaria)}';

    protected $description = 'Converte as bordas cadastradas como adicional na pergunta "Escolha a borda" da categoria';

    public const TEXTO_PERGUNTA = 'Escolha a borda';

    public function handle(): int
    {
        $bordas = Adicional::query()
            ->whereRaw('LOWER(adicional_nome) LIKE ?', ['%borda%'])
            ->orderBy('adicional_ordem')
            ->orderBy('adicional_nome')
            ->get();

        if ($bordas->isEmpty()) {
            $this->info('Nenhum adicional com "borda" no nome.');

            return self::SUCCESS;
        }

        $comPorcao = $bordas->filter(fn (Adicional $borda): bool => $borda->adicional_insumo_id !== null || (float) $borda->adicional_quantidade_porcao > 0);

        if ($comPorcao->isNotEmpty()) {
            $this->warn('Estas bordas têm insumo ou porção cadastrados, que a pergunta não guarda (a ficha da cozinha deixa de mostrar a quantidade): '.$comPorcao->pluck('adicional_nome')->implode(', '));
        }

        $aplicar = (bool) $this->option('aplicar');
        $convertidas = 0;

        foreach ($this->categorias() as $categoria) {
            $convertidas += $this->converterCategoria($categoria, $bordas, $aplicar) ? 1 : 0;
        }

        if (! $aplicar) {
            $this->warn('Nada foi gravado. Rode com --aplicar para converter.');

            return self::SUCCESS;
        }

        $this->info("{$convertidas} categoria(s) convertida(s).");

        return self::SUCCESS;
    }

    /** @return Collection<int, Categoria> */
    private function categorias(): Collection
    {
        $ids = array_map('intval', (array) $this->option('categoria'));

        return Categoria::query()
            ->when($ids !== [], fn ($query) => $query->whereKey($ids), fn ($query) => $query->where('categoria_permite_sabores', true))
            ->orderBy('categoria_ordem')
            ->orderBy('categoria_nome')
            ->get();
    }

    /** @param  Collection<int, Adicional>  $bordas */
    private function converterCategoria(Categoria $categoria, Collection $bordas, bool $aplicar): bool
    {
        $nome = "{$categoria->categoria_nome} (#{$categoria->id})";

        $jaTem = Pergunta::query()
            ->where('pergunta_categoria_id', $categoria->id)
            ->where('pergunta_ativa', true)
            ->whereRaw('LOWER(pergunta_texto) LIKE ?', ['%borda%'])
            ->exists();

        if ($jaTem) {
            $this->line("{$nome}: já tem pergunta de borda, pulada.");

            return false;
        }

        $produtoIds = DB::table('produtos')
            ->where('produto_categoria_id', $categoria->id)
            ->whereNull('deleted_at')
            ->pluck('id');

        $vinculos = DB::table('adicionais_produtos')
            ->whereNull('deleted_at')
            ->whereIn('ap_produto_id', $produtoIds)
            ->whereIn('ap_adicional_id', $bordas->modelKeys())
            ->get(['id', 'ap_adicional_id']);

        if ($vinculos->isEmpty()) {
            $this->line("{$nome}: nenhuma borda vinculada.");

            return false;
        }

        $porBorda = $vinculos->countBy('ap_adicional_id');
        $bordasDaCategoria = $bordas->filter(fn (Adicional $borda): bool => $porBorda->has($borda->id))->values();

        $this->line("{$nome}: pergunta \"".self::TEXTO_PERGUNTA.'" (0 a 1 escolha), '.$vinculos->count().' vínculo(s) de adicional desfeitos.');
        $this->table(
            ['Borda', 'Valor', 'Produtos hoje', 'Depois'],
            $bordasDaCategoria->map(fn (Adicional $borda): array => [
                $borda->adicional_nome,
                'R$ '.number_format((float) $borda->adicional_valor, 2, ',', '.'),
                $porBorda[$borda->id].' de '.$produtoIds->count(),
                $porBorda[$borda->id] < $produtoIds->count() ? 'todos ('.$produtoIds->count().')' : 'igual',
            ])->all(),
        );

        if (! $aplicar) {
            return false;
        }

        DB::transaction(function () use ($categoria, $bordasDaCategoria, $vinculos): void {
            $pergunta = Pergunta::create([
                'pergunta_categoria_id' => $categoria->id,
                'pergunta_texto' => self::TEXTO_PERGUNTA,
                'pergunta_minimo' => 0,
                'pergunta_maximo' => 1,
                'pergunta_ordem' => (int) Pergunta::where('pergunta_categoria_id', $categoria->id)->max('pergunta_ordem') + 1,
                'pergunta_ativa' => true,
            ]);

            $bordasDaCategoria->values()->each(fn (Adicional $borda, int $ordem) => $pergunta->opcoes()->create([
                'pergunta_opcao_nome' => Str::of($borda->adicional_nome)->trim()->toString(),
                'pergunta_opcao_valor' => $borda->adicional_valor,
                'pergunta_opcao_ordem' => $ordem,
                'pergunta_opcao_ativa' => true,
            ]));

            DB::table('adicionais_produtos')
                ->whereIn('id', $vinculos->pluck('id'))
                ->update(['deleted_at' => now(), 'updated_at' => now()]);

            Log::info('cardapio.bordas_convertidas', [
                'categoria_id' => $categoria->id,
                'pergunta_id' => $pergunta->id,
                'adicionais' => $bordasDaCategoria->modelKeys(),
                'vinculos_desfeitos' => $vinculos->pluck('id')->all(),
            ]);
        });

        return true;
    }
}

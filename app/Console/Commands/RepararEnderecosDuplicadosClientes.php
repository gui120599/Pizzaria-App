<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * O checkout do cardápio gravava em cliente_endereco o texto pré-preenchido
 * "rua, número, bairro" sem limpar número e bairro do cadastro, e a busca pelo
 * WhatsApp somava os dois de novo no pedido seguinte: o endereço crescia
 * ", 100, Centro" a cada pedido até estourar a coluna (erro 500 no checkout).
 *
 * Sem opções: mostra os cadastros cujo endereço termina com uma ou mais cópias
 * de ", número, bairro" e como ficariam. --aplicar: grava. Só tira do fim do
 * texto o que já está nos campos de número e bairro, então nada se perde.
 */
class RepararEnderecosDuplicadosClientes extends Command
{
    protected $signature = 'clientes:reparar-enderecos-duplicados
        {--aplicar : Grava a correção (sem esta opção só mostra o que mudaria)}';

    protected $description = 'Tira do endereço dos clientes as cópias de número e bairro somadas pelo checkout antigo do cardápio';

    public function handle(): int
    {
        /** @var array<int, array{0: string, 1: string}> $aReparar */
        $aReparar = [];

        DB::table('clientes')
            ->select(['id', 'cliente_endereco', 'cliente_numero_endereco', 'cliente_bairro'])
            ->whereNotNull('cliente_endereco')
            ->where(fn ($query) => $query->whereNotNull('cliente_numero_endereco')->orWhereNotNull('cliente_bairro'))
            ->orderBy('id')
            ->chunkById(500, function ($clientes) use (&$aReparar): void {
                foreach ($clientes as $cliente) {
                    $reparado = $this->semCopiasNoFim($cliente->cliente_endereco, $cliente->cliente_numero_endereco, $cliente->cliente_bairro);

                    if ($reparado !== null) {
                        $aReparar[$cliente->id] = [$cliente->cliente_endereco, $reparado];
                    }
                }
            });

        $this->line(count($aReparar).' cliente(s) com número/bairro repetido no endereço.');
        $this->table(
            ['id', 'gravado', 'corrigido'],
            collect($aReparar)->take(20)->map(fn (array $par, int $id): array => [$id, ...$par])->values()->all(),
        );

        if (! $this->option('aplicar')) {
            $this->warn('Nada foi gravado. Rode com --aplicar para corrigir.');

            return self::SUCCESS;
        }

        foreach ($aReparar as $id => [, $reparado]) {
            DB::table('clientes')->where('id', $id)->update(['cliente_endereco' => $reparado]);
        }

        Log::info('clientes.enderecos_duplicados_reparados', ['total' => count($aReparar), 'antes' => $aReparar]);
        $this->info(count($aReparar).' endereço(s) corrigido(s).');

        return self::SUCCESS;
    }

    /**
     * O endereço sem as cópias de ", número, bairro" no fim (maiúsculas e
     * espaços não importam). Null quando não há o que tirar ou quando não
     * sobraria nada.
     */
    private function semCopiasNoFim(string $endereco, ?string $numero, ?string $bairro): ?string
    {
        $partes = array_values(array_filter(
            [trim((string) $numero), trim((string) $bairro)],
            fn (string $parte): bool => $parte !== '',
        ));

        if ($partes === []) {
            return null;
        }

        $copia = '\s*,\s*'.implode('\s*,\s*', array_map(fn (string $parte): string => preg_quote($parte, '~'), $partes));

        if (! preg_match('~^(.*?)(?:'.$copia.')+[\s,]*$~iu', $endereco, $encontrado)) {
            return null;
        }

        $base = rtrim(trim($encontrado[1]), ' ,');

        return $base !== '' ? $base : null;
    }
}

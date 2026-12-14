<?php

namespace App\Http\Controllers;

use App\Filament\Pages\ExtratoCliente;
use App\Models\Cliente;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * "Imprimir" do extrato do fiado de um cliente (compras a prazo e
 * pagamentos) — mesma montagem da página App\Filament\Pages\ExtratoCliente.
 * Abre para quem vê clientes ou para o caixa (aba Pendentes do PDV), como o
 * RelatorioDebitosClientesController.
 */
class RelatorioExtratoClienteController extends Controller
{
    public function imprimir(Request $request, Cliente $cliente): View
    {
        $user = $request->user();
        abort_unless($user->can('viewAny', Cliente::class) || $user->can('operar:venda'), 403);

        $extrato = ExtratoCliente::montar($cliente, $request->query('de'), $request->query('ate'));

        return view('relatorios.extrato-cliente', [
            'cliente' => $cliente,
            'extrato' => $extrato,
            'totais' => $extrato->totais(),
            'movimentos' => $extrato->movimentos(),
            'totaisHaver' => $extrato->temHaver() ? $extrato->totaisHaver() : null,
            'movimentosHaver' => $extrato->movimentosHaver(),
            'geradoEm' => now(),
            'geradoPor' => $user->name ?? 'Sistema',
        ]);
    }
}

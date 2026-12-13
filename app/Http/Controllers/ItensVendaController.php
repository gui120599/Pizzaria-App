<?php

namespace App\Http\Controllers;

use App\Enums\PedidoOrigemEnum;
use App\Exceptions\EstoqueInsuficienteException;
use App\Models\AdicionaisItemPedido;
use App\Models\AdicionaisItemVenda;
use App\Models\ItensPedido;
use App\Models\ItensVenda;
use App\Models\Mesa;
use App\Models\Pedido;
use App\Models\Produto;
use App\Models\SessaoMesa;
use App\Models\Venda;
use App\Services\EstoqueService;
use App\Services\VendaService;
use App\Support\RateioCentavos;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class ItensVendaController extends Controller
{
    /** Resposta das rotas legadas que lançam pedido na venda quando o pedido é de app de delivery. */
    public const ERRO_PEDIDO_APP_PARCEIRO = 'Pedido de app de delivery não é lançado no caixa: a venda dele é criada no "Retirado", com a forma do canal.';

    protected $vendaService;

    public function __construct(VendaService $vendaService)
    {
        $this->vendaService = $vendaService;
    }

    /**
     * Retorna os itens de múltiplas sessões de mesa, unificando produtos repetidos.
     *
     * @return Response
     */
    /*public function adicionarItensSessaoMesa(Request $request)
    {
        // Recebe os IDs da sessão da mesa e da venda do request
        $sessaoMesa_id = $request->input('sessaoMesa_id');
        $venda_id = $request->input('venda_id');

        // Obter a venda
        $venda = Venda::find($venda_id);

        if (!$venda) {
            return response()->json(['error' => 'Venda não encontrada'], 404);
        }

        // Obter todos os pedidos da sessão de mesa fornecida
        $pedidos = Pedido::where('pedido_sessao_mesa_id', $sessaoMesa_id)->whereNotIn('pedido_status', ['CANCELADO', 'FINALIZADO'])->get();

        foreach ($pedidos as $pedido) {
            // Obter todos os itens dos pedidos fornecidos
            $itensPedido = ItensPedido::where('item_pedido_pedido_id', $pedido->id)
                ->where('item_pedido_status', 'INSERIDO')
                ->get();

            foreach ($itensPedido as $item) {

                $itemVenda = ItensVenda::where('item_venda_produto_id', $item->item_pedido_produto_id)
                    ->where('item_venda_venda_id', $venda_id)
                    ->where('item_venda_valor_adicionais', '=', 0)
                    ->where('item_venda_quantidade', '<>', 0.5)
                    ->first();

                if ($itemVenda) {
                    // Se o item já existe na venda, atualizar os valores
                    $itemVenda->item_venda_quantidade += $item->item_pedido_quantidade;
                    $itemVenda->item_venda_desconto += $item->descontoTotal();
                    $itemVenda->item_venda_valor += (($item->produto->produto_preco_venda * $item->item_pedido_quantidade) - $item->descontoTotal() + $item->item_pedido_valor_adicionais);

                    $itemVenda->item_venda_quantidade_tributavel += $item->item_pedido_quantidade;
                    $itemVenda->item_venda_valor_base_calculo += (($item->produto->produto_preco_venda * $item->item_pedido_quantidade) - $item->descontoTotal() + $item->item_pedido_valor_adicionais);
                    $itemVenda->item_venda_valor_icms += ((($item->produto->produto_preco_venda * $item->item_pedido_quantidade) - $item->descontoTotal() + $item->item_pedido_valor_adicionais) * $item->produto->produto_valor_percentual_icms) / 100;
                    $itemVenda->item_venda_valor_pis += ((($item->produto->produto_preco_venda * $item->item_pedido_quantidade) - $item->descontoTotal() + $item->item_pedido_valor_adicionais) * $item->produto->produto_valor_percentual_pis) / 100;
                    $itemVenda->item_venda_valor_cofins += ((($item->produto->produto_preco_venda * $item->item_pedido_quantidade) - $item->descontoTotal() + $item->item_pedido_valor_adicionais) * $item->produto->produto_valor_percentual_cofins) / 100;
                    $itemVenda->item_venda_valor_total_tributos += (((($item->produto->produto_preco_venda * $item->item_pedido_quantidade) - $item->descontoTotal() + $item->item_pedido_valor_adicionais) * $item->produto->produto_valor_percentual_icms) / 100) + (((($item->produto->produto_preco_venda * $item->item_pedido_quantidade) - $item->descontoTotal() + $item->item_pedido_valor_adicionais) * $item->produto->produto_valor_percentual_pis) / 100) + (((($item->produto->produto_preco_venda * $item->item_pedido_quantidade) - $item->descontoTotal() + $item->item_pedido_valor_adicionais) * $item->produto->produto_valor_percentual_cofins) / 100);
                    $itemVenda->save();

                    // Verificar se há adicionais no item do pedido
                    $adicionaisPedido = AdicionaisItemPedido::where('aip_item_pedido_id', $item->id)->get();

                    foreach ($adicionaisPedido as $adicionalPedido) {
                        // Verificar se o adicional já existe no item da venda
                        $adicionalVenda = AdicionaisItemVenda::where('aiv_item_venda_id', $itemVenda->id)
                            ->where('aiv_adicional_id', $adicionalPedido->aip_adicional_id)
                            ->first();

                        if ($adicionalVenda) {
                            // Atualizar o adicional existente
                            $adicionalVenda->aiv_quantidade += $adicionalPedido->aip_quantidade;
                            $adicionalVenda->aiv_valor_total += $adicionalPedido->aip_valor_total;
                            $adicionalVenda->save();
                        } else {
                            // Criar um novo adicional para o item da venda
                            AdicionaisItemVenda::create([
                                'aiv_adicional_id' => $adicionalPedido->aip_adicional_id,
                                'aiv_item_venda_id' => $itemVenda->id,
                                'aiv_valor_unitario' => $adicionalPedido->aip_valor_unitario,
                                'aiv_quantidade' => $adicionalPedido->aip_quantidade,
                                'aiv_valor_total' => $adicionalPedido->aip_valor_total,
                            ]);
                        }
                    }
                } else {
                    // Buscar o último número sequencial da venda
                    $lastItem = ItensVenda::where('item_venda_venda_id', $venda_id)
                        ->orderBy('item_numero', 'desc')
                        ->first();

                    // Definir o próximo número sequencial
                    $nextItemNumber = $lastItem ? $lastItem->item_numero + 1 : 1;
                    $quantidade_unitaria = 1;
                    if ($item->item_pedido_quantidade < 1) {
                        $quantidade_unitaria = $item->item_pedido_quantidade;
                    }

                    //Cria uma variavel de valor unitario para economizar lina de codigo
                    $valorUnitario = ($item->produto->produto_preco_venda - $item->descontoTotal() + $item->item_pedido_valor_adicionais)/$item->item_pedido_quantidade;
                    $valorTotal = $valorUnitario*$item->item_pedido_quantidade ;

                    // Se o item não existe na venda, adicionar o item
                    $itemVenda = ItensVenda::create([
                        'item_numero' => $nextItemNumber,
                        'item_venda_venda_id' => $venda_id,
                        'item_venda_produto_id' => $item->item_pedido_produto_id,
                        'item_venda_quantidade' => $item->item_pedido_quantidade,
                        'item_venda_valor_unitario' => $valorUnitario,
                        'item_venda_valor_adicionais' => $item->item_pedido_valor_adicionais,
                        'item_venda_desconto' => $item->descontoTotal(),
                        'item_venda_valor' => $valorTotal,
                        'item_venda_status' => 'INSERIDO',

                        //Impostos
                        'item_venda_quantidade_tributavel' => $item->item_pedido_quantidade,
                        'item_venda_valor_unitario_tributavel' => $valorUnitario,
                        'item_venda_valor_base_calculo' => $valorTotal,
                        'item_venda_valor_icms' => ($valorTotal * $item->produto->produto_valor_percentual_icms) / 100,
                        'item_venda_valor_pis' => ($valorTotal * $item->produto->produto_valor_percentual_pis) / 100,
                        'item_venda_valor_cofins' => ($valorTotal * $item->produto->produto_valor_percentual_cofins) / 100,
                        'item_venda_valor_total_tributos' => (($valorTotal * $item->produto->produto_valor_percentual_icms) / 100) + (($valorTotal * $item->produto->produto_valor_percentual_pis) / 100) + (($valorTotal * $item->produto->produto_valor_percentual_cofins) / 100),
                    ]);

                    // Verificar se há adicionais para item do pedido
                    $adicionais = AdicionaisItemPedido::where('aip_item_pedido_id', $item->id)->get();
                    $valorAdicionais = $adicionais->sum('aip_valor_total');

                    foreach ($adicionais as $adicional) {
                        // Adicionar o adicional à tabela de AdicionaisItemVenda
                        AdicionaisItemVenda::create([
                            'aiv_adicional_id' => $adicional->aip_adicional_id,
                            'aiv_item_venda_id' => $itemVenda->id, // ID do item na tabela ItensVenda
                            'aiv_valor_unitario' => $adicional->aip_valor_unitario,
                            'aiv_quantidade' => $adicional->aip_quantidade,
                            'aiv_valor_total' => $adicional->aip_valor_total,
                        ]);
                    }
                }
            }
        }

        // Atualizar valores da venda
        $this->vendaService->atualizarValoresdaVenda($request->input('venda_id'));

        return response()->json(['success' => 'Itens adicionados e pedidos finalizados'], 200);
    }*/

    public function adicionarItensSessaoMesa(Request $request)
    {
        $sessaoMesa_id = $request->input('sessaoMesa_id');
        $venda_id = $request->input('venda_id');

        $venda = Venda::find($venda_id);

        if (! $venda) {
            return response()->json(['error' => 'Venda não encontrada'], 404);
        }

        $pedidos = Pedido::where('pedido_sessao_mesa_id', $sessaoMesa_id)
            ->whereNotIn('pedido_status', ['CANCELADO', 'FINALIZADO'])
            ->whereNull('pedido_venda_id')
            ->excetoAppParceiro()
            ->get();

        foreach ($pedidos as $pedido) {
            $itensPedido = ItensPedido::where('item_pedido_pedido_id', $pedido->id)
                ->where('item_pedido_status', 'INSERIDO')
                ->with('adicionaisItemPedido')
                ->get();

            $this->adicionarItensPedidoNaVenda($venda_id, $itensPedido);

            ItensPedido::where('item_pedido_pedido_id', $pedido->id)
                ->where('item_pedido_status', 'INSERIDO')
                ->update(['item_pedido_venda_id' => $venda_id]);
        }

        $this->vendaService->atualizarValoresdaVenda($venda_id);

        $finalizada = $this->finalizarSessaoSeCompleta((int) $sessaoMesa_id);

        return response()->json([
            'success' => 'Itens adicionados e pedidos finalizados',
            'sessoes_finalizadas' => $finalizada ? [(int) $sessaoMesa_id] : [],
        ], 200);
    }

    public function adicionarItensSessaoMesaPorCliente(Request $request)
    {
        $sessaoMesa_id = $request->input('sessaoMesa_id');
        $cliente_id = $request->input('cliente_id');
        $venda_id = $request->input('venda_id');

        $venda = Venda::find($venda_id);
        if (! $venda) {
            return response()->json(['error' => 'Venda não encontrada'], 404);
        }

        $pedidos = Pedido::where('pedido_sessao_mesa_id', $sessaoMesa_id)
            ->whereNotIn('pedido_status', ['CANCELADO', 'FINALIZADO'])
            ->whereNull('pedido_venda_id')
            ->excetoAppParceiro()
            ->get();

        foreach ($pedidos as $pedido) {
            $query = ItensPedido::where('item_pedido_pedido_id', $pedido->id)
                ->where('item_pedido_status', 'INSERIDO')
                ->with('adicionaisItemPedido');

            if ($cliente_id === 'sem_cliente') {
                $query->whereNull('item_pedido_cliente_id');
            } else {
                $query->where('item_pedido_cliente_id', $cliente_id);
            }

            $this->adicionarItensPedidoNaVenda($venda_id, $query->get());
        }

        $this->vendaService->atualizarValoresdaVenda($venda_id);

        $finalizada = $this->finalizarSessaoSeCompleta((int) $sessaoMesa_id);

        return response()->json([
            'success' => 'Itens do cliente adicionados',
            'sessoes_finalizadas' => $finalizada ? [(int) $sessaoMesa_id] : [],
        ], 200);
    }

    public function adicionarItensPorSelecao(Request $request)
    {
        $item_ids = $request->input('item_ids', []);
        $venda_id = $request->input('venda_id');

        $venda = Venda::find($venda_id);
        if (! $venda) {
            return response()->json(['error' => 'Venda não encontrada'], 404);
        }

        $itensPedido = ItensPedido::whereIn('id', $item_ids)
            ->whereNull('item_pedido_venda_id')
            ->where('item_pedido_status', 'INSERIDO')
            ->whereDoesntHave('pedido', fn ($pedido) => $pedido->withTrashed()->where('pedido_origem', PedidoOrigemEnum::APP_PARCEIRO->value))
            ->with('adicionaisItemPedido', 'produto')
            ->get();

        if ($itensPedido->isEmpty()) {
            return response()->json(['warning' => 'Nenhum item disponível para lançar'], 200);
        }

        $this->adicionarItensPedidoNaVenda($venda_id, $itensPedido);

        ItensPedido::whereIn('id', $itensPedido->pluck('id'))
            ->update(['item_pedido_venda_id' => $venda_id]);

        $this->vendaService->atualizarValoresdaVenda($venda_id);

        $sessaoIds = Pedido::whereIn('id', $itensPedido->pluck('item_pedido_pedido_id')->filter()->unique())
            ->whereNotNull('pedido_sessao_mesa_id')
            ->pluck('pedido_sessao_mesa_id')
            ->unique();

        $sessoesFinalizadas = [];
        foreach ($sessaoIds as $sessaoId) {
            if ($this->finalizarSessaoSeCompleta((int) $sessaoId)) {
                $sessoesFinalizadas[] = (int) $sessaoId;
            }
        }

        return response()->json([
            'success' => 'Itens lançados na venda',
            'cobrados' => $itensPedido->pluck('id'),
            'sessoes_finalizadas' => $sessoesFinalizadas,
        ], 200);
    }

    public function removerItensSessaoMesa(Request $request)
    {
        // Recebe os IDs da sessão da mesa e da venda do request
        $sessaoMesa_id = $request->input('sessaoMesa_id');
        $venda_id = $request->input('venda_id');

        // Obter a venda
        $venda = Venda::find($venda_id);

        if (! $venda) {
            return response()->json(['error' => 'Venda não encontrada'], 404);
        }

        // Obter todos os pedidos da sessão de mesa fornecida
        $pedidos = Pedido::where('pedido_sessao_mesa_id', $sessaoMesa_id)->get();

        foreach ($pedidos as $pedido) {

            // Obter todos os itens dos pedidos fornecidos
            $itensPedido = ItensPedido::where('item_pedido_pedido_id', $pedido->id)
                ->where('item_pedido_status', 'INSERIDO')
                ->get();

            foreach ($itensPedido as $item) {
                $itemVenda = ItensVenda::correspondenteAoItemPedido((int) $venda_id, $item);

                if ($itemVenda) {
                    // Reduzir a quantidade do item na venda
                    $itemVenda->item_venda_quantidade -= $item->item_pedido_quantidade;
                    $itemVenda->item_venda_desconto -= $item->descontoTotal();
                    $itemVenda->item_venda_valor -= $item->item_pedido_valor;

                    $itemVenda->item_venda_quantidade_tributavel -= $item->item_pedido_quantidade;
                    $itemVenda->item_venda_valor_unitario_tributavel -= $item->item_pedido_valor_unitario - ($item->descontoTotal() / $item->item_pedido_quantidade);
                    $itemVenda->item_venda_valor_base_calculo -= $item->item_pedido_valor;
                    $itemVenda->item_venda_valor_icms -= ($item->item_pedido_valor * $item->produto->produto_valor_percentual_icms) / 100;
                    $itemVenda->item_venda_valor_pis -= ($item->item_pedido_valor * $item->produto->produto_valor_percentual_pis) / 100;
                    $itemVenda->item_venda_valor_cofins -= ($item->item_pedido_valor * $item->produto->produto_valor_percentual_cofins) / 100;

                    // Verificar se a quantidade é menor ou igual a zero para remover o item
                    if ($itemVenda->item_venda_quantidade <= 0) {
                        // Deletar adicionais associados antes de remover o item
                        AdicionaisItemVenda::where('aiv_item_venda_id', $itemVenda->id)->delete();
                        $itemVenda->delete();
                    } else {
                        // Abate cada adicional usando a quantidade e o valor do próprio
                        // adicional do pedido (aip_quantidade / aip_valor_total), e não a
                        // quantidade do item — espelha a lógica de adicionarOuAtualizarAdicionais().
                        $adicionaisPedido = AdicionaisItemPedido::where('aip_item_pedido_id', $item->id)->get();

                        foreach ($adicionaisPedido as $adicionalPedido) {
                            $adicionalVenda = AdicionaisItemVenda::where('aiv_item_venda_id', $itemVenda->id)
                                ->where('aiv_adicional_id', $adicionalPedido->aip_adicional_id)
                                ->first();

                            if (! $adicionalVenda) {
                                continue;
                            }

                            $adicionalVenda->aiv_quantidade -= $adicionalPedido->aip_quantidade;
                            $adicionalVenda->aiv_valor_total -= $adicionalPedido->aip_valor_total;

                            // Remover o adicional se a quantidade for menor ou igual a zero
                            if ($adicionalVenda->aiv_quantidade <= 0) {
                                $adicionalVenda->delete();
                            } else {
                                $adicionalVenda->save();
                            }
                        }

                        $itemVenda->save();
                    }
                }
            }
        }

        // Libera os itens dos pedidos da sessão
        foreach ($pedidos as $pedido) {
            ItensPedido::where('item_pedido_pedido_id', $pedido->id)
                ->where('item_pedido_venda_id', $venda_id)
                ->update(['item_pedido_venda_id' => null]);
        }

        $this->vendaService->atualizarValoresdaVenda($request->input('venda_id'));

        return response()->json(['success' => 'Itens removidos e pedidos atualizados para ENTREGUE'], 200);
    }

    /**
     * Pedido de app de delivery (APP_PARCEIRO) é recusado (D28): a venda dele
     * nasce no "Retirado", com a forma do canal e sem NFC-e; lançado aqui,
     * seria recebido de novo com outra forma e poderia emitir nota.
     */
    public function adicionarItensPedido(Request $request)
    {
        // Recebe os IDs dos pedidos e o ID da venda do request
        $pedido_id = $request->input('pedido_id');
        $venda_id = $request->input('venda_id');

        // Obter a venda
        $venda = Venda::find($venda_id);

        if (! $venda) {
            return response()->json(['error' => 'Venda não encontrada'], 404);
        }

        if (Pedido::withTrashed()->whereKey($pedido_id)->where('pedido_origem', PedidoOrigemEnum::APP_PARCEIRO->value)->exists()) {
            return response()->json(['error' => self::ERRO_PEDIDO_APP_PARCEIRO], 422);
        }

        // Obter todos os itens dos pedidos fornecidos
        $itensPedido = ItensPedido::where('item_pedido_pedido_id', $pedido_id)
            ->where('item_pedido_status', 'INSERIDO')
            ->whereHas('pedido', function ($query) {
                $query->whereNull('pedido_venda_id')->excetoAppParceiro();
            })
            ->get();

        $this->adicionarItensPedidoNaVenda($venda_id, $itensPedido);

        ItensPedido::whereIn('id', $itensPedido->pluck('id'))
            ->update(['item_pedido_venda_id' => $venda_id]);

        $this->vendaService->atualizarValoresdaVenda($venda_id);

        return response()->json(['success' => 'Itens adicionados!'], 200);
    }

    public function removerItensPedido(Request $request)
    {
        // Recebe os IDs dos pedidos e o ID da venda do request
        $pedido_id = $request->input('pedido_id');
        $venda_id = $request->input('venda_id');

        // Obter a venda
        $venda = Venda::find($venda_id);

        if (! $venda) {
            return response()->json(['error' => 'Venda não encontrada'], 404);
        }

        // Obter todos os itens dos pedidos fornecidos
        $itensPedido = ItensPedido::where('item_pedido_pedido_id', $pedido_id)
            ->where('item_pedido_status', 'INSERIDO')
            ->get();

        foreach ($itensPedido as $item) {
            $itemVenda = ItensVenda::correspondenteAoItemPedido((int) $venda_id, $item);

            if ($itemVenda) {
                // Reduzir a quantidade do item na venda
                $itemVenda->item_venda_quantidade -= $item->item_pedido_quantidade;
                $itemVenda->item_venda_quantidade_tributavel -= $item->item_pedido_quantidade;
                $itemVenda->item_venda_valor_unitario_tributavel -= $item->item_pedido_valor_unitario;
                $itemVenda->item_venda_desconto -= $item->descontoTotal();
                $itemVenda->item_venda_valor -= $item->item_pedido_valor;

                $itemVenda->item_venda_valor_base_calculo -= $item->item_pedido_valor;

                $itemVenda->item_venda_valor_icms -= ($item->item_pedido_valor * $item->produto->produto_valor_percentual_icms) / 100;
                $itemVenda->item_venda_valor_pis -= ($item->item_pedido_valor * $item->produto->produto_valor_percentual_pis) / 100;
                $itemVenda->item_venda_valor_cofins -= ($item->item_pedido_valor * $item->produto->produto_valor_percentual_cofins) / 100;

                // Verificar se a quantidade é menor ou igual a zero para remover o item
                if ($itemVenda->item_venda_quantidade <= 0) {
                    if ($itemVenda->adicionaisItemVenda()) {
                        $this->removeAdicionais($itemVenda);
                    }
                    $itemVenda->delete();
                } else {

                    $itemVenda->save();
                }
            }
        }

        // Libera os itens do pedido
        ItensPedido::where('item_pedido_pedido_id', $pedido_id)
            ->where('item_pedido_venda_id', $venda_id)
            ->update(['item_pedido_venda_id' => null]);

        $this->vendaService->atualizarValoresdaVenda($request->input('venda_id'));

        return response()->json(['success' => 'Itens removidos e pedido atualizado para ENTREGUE'], 200);
    }

    public function adicionarProduto(Request $request)
    {
        // Recebe os IDs dos pedidos e o ID da venda do request
        $produto_id = $request->input('produto_id');
        $venda_id = $request->input('venda_id');

        // Obter a venda
        $venda = Venda::find($venda_id);

        if (! $venda) {
            return response()->json(['error' => 'Venda não encontrada'], 404);
        }

        $produtoParaChecagem = Produto::find($produto_id);
        $aviso = null;

        if ($produtoParaChecagem) {
            try {
                $avisos = app(EstoqueService::class)->validarDisponibilidade($produtoParaChecagem, 1.0);
                $aviso = $avisos !== [] ? implode(' | ', $avisos) : null;
            } catch (EstoqueInsuficienteException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
        }

        $itemVenda = ItensVenda::where('item_venda_produto_id', $produto_id)
            ->where('item_venda_venda_id', $venda_id)
            ->where('item_venda_valor_adicionais', '=', 0)
            ->where('item_venda_quantidade', '<>', 0.5)
            ->whereNull('item_venda_sabores')
            ->whereNull('item_venda_respostas')
            ->first();

        if ($itemVenda) {
            // Se o item já existe na venda e não possui adicionais
            $precoVendaExistente = (float) $itemVenda->produto->produto_preco_venda;
            $precoPromoExistente = (float) ($itemVenda->produto->produto_preco_promocional ?? 0);
            $precoEfetivoExistente = $precoPromoExistente > 0 ? $precoPromoExistente : $precoVendaExistente;
            $descontoUnitarioExistente = $precoEfetivoExistente < $precoVendaExistente ? ($precoVendaExistente - $precoEfetivoExistente) : 0;

            $itemVenda->item_venda_quantidade += 1;
            $itemVenda->item_venda_desconto += $descontoUnitarioExistente;
            $itemVenda->item_venda_valor += $precoEfetivoExistente;

            $itemVenda->item_venda_quantidade_tributavel += 1;
            $itemVenda->item_venda_valor_base_calculo += $precoEfetivoExistente;
            $itemVenda->item_venda_valor_icms += ($precoEfetivoExistente * $itemVenda->produto->produto_valor_percentual_icms) / 100;
            $itemVenda->item_venda_valor_pis += ($precoEfetivoExistente * $itemVenda->produto->produto_valor_percentual_pis) / 100;
            $itemVenda->item_venda_valor_cofins += ($precoEfetivoExistente * $itemVenda->produto->produto_valor_percentual_cofins) / 100;
            $itemVenda->item_venda_valor_total_tributos += (($precoEfetivoExistente * $itemVenda->produto->produto_valor_percentual_icms) / 100) + (($precoEfetivoExistente * $itemVenda->produto->produto_valor_percentual_pis) / 100) + (($precoEfetivoExistente * $itemVenda->produto->produto_valor_percentual_cofins) / 100);
            $itemVenda->save();
            Produto::where('id', $produto_id)->increment('produto_qtd_vendas');
        } else {
            $produto = $produtoParaChecagem;

            $precoVenda = (float) $produto->produto_preco_venda;
            $precoPromo = (float) ($produto->produto_preco_promocional ?? 0);
            $precoEfetivo = $precoPromo > 0 ? $precoPromo : $precoVenda;
            $descontoUnitario = $precoEfetivo < $precoVenda ? ($precoVenda - $precoEfetivo) : 0;

            // Buscar o último número sequencial da venda
            $lastItem = ItensVenda::where('item_venda_venda_id', $venda_id)
                ->orderBy('item_numero', 'desc')
                ->first();

            // Definir o próximo número sequencial
            $nextItemNumber = $lastItem ? $lastItem->item_numero + 1 : 1;

            // Se o item não existe na venda, adicionar o item
            ItensVenda::create([
                'item_numero' => $nextItemNumber,
                'item_venda_venda_id' => $venda_id,
                'item_venda_produto_id' => $produto_id,
                'item_venda_quantidade' => 1,
                'item_venda_valor_unitario' => $precoEfetivo,
                'item_venda_desconto' => $descontoUnitario,
                'item_venda_valor' => $precoEfetivo,
                'item_venda_status' => 'INSERIDO',
                // Impostos
                'item_venda_quantidade_tributavel' => 1,
                'item_venda_valor_unitario_tributavel' => $precoEfetivo,
                'item_venda_valor_base_calculo' => $precoEfetivo,
                'item_venda_valor_icms' => ($precoEfetivo * $produto->produto_valor_percentual_icms) / 100,
                'item_venda_valor_pis' => ($precoEfetivo * $produto->produto_valor_percentual_pis) / 100,
                'item_venda_valor_cofins' => ($precoEfetivo * $produto->produto_valor_percentual_cofins) / 100,
                'item_venda_valor_total_tributos' => (($precoEfetivo * $produto->produto_valor_percentual_icms) / 100) + (($precoEfetivo * $produto->produto_valor_percentual_pis) / 100) + (($precoEfetivo * $produto->produto_valor_percentual_cofins) / 100),
            ]);
            $produto->increment('produto_qtd_vendas');
        }

        // Atualizar valores da venda
        $this->vendaService->atualizarValoresdaVenda($request->input('venda_id'));

        return response()->json(['success' => 'Adicionado', 'aviso' => $aviso]);
    }

    public function removerProduto(Request $request)
    {
        // Recebe os IDs dos pedidos e o ID da venda do request
        $item_id = $request->input('item_id');
        $venda_id = $request->input('venda_id');

        // Obter a venda
        $venda = Venda::find($venda_id);

        if (! $venda) {
            return response()->json(['error' => 'Venda não encontrada'], 404);
        }

        $itemVenda = ItensVenda::find($item_id);

        if ($itemVenda) {
            if ($itemVenda->adicionaisItemVenda()) {
                $this->removeAdicionais($itemVenda);
            }
            // Se o item já existe na venda
            $itemVenda->delete();
        } else {
            return response()->json(['success' => 'Item Não encontrado'], 200);
        }

        // Atualizar valores da venda
        $this->vendaService->atualizarValoresdaVenda($request->input('venda_id'));

        return response()->json(['success' => 'Removido']);
    }

    public function atualizarQtdValorItemVenda(Request $request)
    {
        $item_id = $request->input('item_id');
        $venda_id = $request->input('venda_id');
        $novaQtd = (float) $request->input('item_venda_quantidade');

        $itemVenda = ItensVenda::find($item_id);
        if (! $itemVenda) {
            return response()->json(['error' => 'Item não encontrado'], 200);
        }

        $precoBase = $this->precoBaseParaDesconto($itemVenda);

        $desconto = (float) $itemVenda->item_venda_desconto;
        // Adicional é cobrado pela própria quantidade (1 porção), não pela
        // quantidade do produto — por isso soma cheio aqui, sem escalar pela
        // nova quantidade do item.
        $adicionais = (float) $itemVenda->item_venda_valor_adicionais;
        $valorBase = round(($precoBase * $novaQtd) + $adicionais - $desconto, 2);

        $itemVenda->item_venda_quantidade = $novaQtd;
        $itemVenda->item_venda_quantidade_tributavel = $novaQtd;
        $itemVenda->item_venda_valor_base_calculo = $valorBase;
        $itemVenda->item_venda_valor = $valorBase;
        $itemVenda->item_venda_valor_icms = round($valorBase * $itemVenda->produto->produto_valor_percentual_icms / 100, 4);
        $itemVenda->item_venda_valor_pis = round($valorBase * $itemVenda->produto->produto_valor_percentual_pis / 100, 4);
        $itemVenda->item_venda_valor_cofins = round($valorBase * $itemVenda->produto->produto_valor_percentual_cofins / 100, 4);
        $itemVenda->save();

        $this->vendaService->atualizarValoresdaVenda($venda_id);

        return response()->json([
            'success' => 'Quantidade atualizada!',
            'item_venda_valor' => $itemVenda->item_venda_valor,
            'item_venda_quantidade' => $itemVenda->item_venda_quantidade,
        ]);
    }

    public function atualizarDescontoItemVenda(Request $request)
    {
        // Recebe os IDs dos pedidos e o ID da venda do request
        $item_id = $request->input('item_id');
        $venda_id = $request->input('venda_id');
        $item_venda_desconto = (float) $request->input('item_desconto');

        // Obter a venda
        $venda = Venda::find($venda_id);
        if (! $venda) {
            return response()->json(['error' => 'Venda não encontrada'], 200);
        }

        // Obter o item da venda
        $itemVenda = ItensVenda::find($item_id);
        if (! $itemVenda) {
            return response()->json(['error' => 'Item não encontrado'], 200);
        }

        // Desconto maior que o item deixava a linha negativa (rejeitada na NFC-e).
        $valorBruto = $this->precoBaseParaDesconto($itemVenda) * (float) $itemVenda->item_venda_quantidade
            + (float) $itemVenda->item_venda_valor_adicionais;
        if ($item_venda_desconto < 0 || round($item_venda_desconto, 2) > round($valorBruto, 2)) {
            return response()->json(['error' => 'O desconto passa do valor do item.'], 200);
        }

        $this->aplicarDescontoNoItem($itemVenda, $item_venda_desconto);

        // Atualizar valores da venda
        $this->vendaService->atualizarValoresdaVenda($request->input('venda_id'));

        return response()->json([
            'success' => 'Valor de desconto atualizado!',
            'item_venda_valor' => $itemVenda->item_venda_valor,
        ]);
    }

    /**
     * Preço unitário sobre o qual o desconto é recalculado. Pizza de vários
     * sabores usa o preço congelado no lançamento (média ou maior dos sabores),
     * não o do produto da linha, que é só o 1º sabor.
     */
    private function precoBaseParaDesconto(ItensVenda $itemVenda): float
    {
        if ($itemVenda->ehMultiSabor() && (float) $itemVenda->item_venda_valor_unitario > 0) {
            return (float) $itemVenda->item_venda_valor_unitario;
        }

        $produto = $itemVenda->produto;

        return ($produto->produto_preco_promocional > 0 && $produto->produto_preco_promocional > $produto->produto_preco_venda)
            ? (float) $produto->produto_preco_promocional
            : (float) $produto->produto_preco_venda;
    }

    /**
     * Aplica o novo valor de desconto (R$) a um item de venda, recalculando
     * a base de cálculo, o valor líquido e os tributos proporcionalmente.
     * Não persiste os totais da venda — quem chama deve rodar
     * VendaService::atualizarValoresdaVenda() em seguida.
     */
    private function aplicarDescontoNoItem(ItensVenda $itemVenda, float $novoDesconto): void
    {
        $precoBaseDesconto = $this->precoBaseParaDesconto($itemVenda);

        // Adicional entra cheio, pela própria quantidade — não escala com a
        // quantidade do produto.
        $adicionaisDesconto = (float) $itemVenda->item_venda_valor_adicionais;
        $itemVenda->item_venda_valor_base_calculo = (($precoBaseDesconto * $itemVenda->item_venda_quantidade) + $adicionaisDesconto - $novoDesconto);
        $itemVenda->item_venda_desconto = $novoDesconto;
        $itemVenda->item_venda_valor = $itemVenda->item_venda_valor_base_calculo;
        $itemVenda->item_venda_valor_icms = ($itemVenda->item_venda_valor_base_calculo * $itemVenda->produto->produto_valor_percentual_icms) / 100;
        $itemVenda->item_venda_valor_pis = ($itemVenda->item_venda_valor_base_calculo * $itemVenda->produto->produto_valor_percentual_pis) / 100;
        $itemVenda->item_venda_valor_cofins = ($itemVenda->item_venda_valor_base_calculo * $itemVenda->produto->produto_valor_percentual_cofins) / 100;

        $itemVenda->save();
    }

    /**
     * Aplica um desconto percentual sobre o valor bruto de todos os itens
     * ativos da venda, distribuindo o total proporcionalmente entre eles
     * (sem perder centavos) e somando ao desconto que cada item já tiver.
     * Só pode ser aplicado uma vez por venda — para reaplicar é preciso
     * primeiro remover manualmente o desconto já lançado nos itens.
     */
    public function aplicarDescontoPercentualVenda(Request $request)
    {
        $venda_id = $request->input('venda_id');
        $percentual = (float) $request->input('desconto_percentual');

        if ($percentual <= 0 || $percentual > 100) {
            return response()->json(['error' => 'Informe um percentual de desconto válido (entre 0 e 100).'], 422);
        }

        $venda = Venda::find($venda_id);
        if (! $venda) {
            return response()->json(['error' => 'Venda não encontrada'], 404);
        }

        if (! is_null($venda->venda_desconto_percentual)) {
            return response()->json(['error' => 'Desconto percentual já aplicado nesta venda.'], 422);
        }

        return DB::transaction(function () use ($venda, $percentual) {
            $itens = ItensVenda::with('produto')
                ->where('item_venda_venda_id', $venda->id)
                ->where('item_venda_status', 'INSERIDO')
                ->lockForUpdate()
                ->get();

            if ($itens->isEmpty()) {
                return response()->json(['error' => 'Não há itens lançados nesta venda.'], 422);
            }

            $pesosCents = [];
            foreach ($itens as $item) {
                $precoBase = $this->precoBaseParaDesconto($item);

                $valorBruto = ($precoBase * $item->item_venda_quantidade) + (float) $item->item_venda_valor_adicionais;
                $pesosCents[$item->id] = (int) round($valorBruto * 100);
            }

            $totalCents = array_sum($pesosCents);
            if ($totalCents <= 0) {
                return response()->json(['error' => 'Não é possível calcular o desconto para os itens desta venda.'], 422);
            }

            $descontoTotalCents = (int) round($totalCents * $percentual / 100);
            $rateio = RateioCentavos::ratearProporcional($descontoTotalCents, $pesosCents);

            foreach ($itens as $item) {
                $descontoAdicional = ($rateio[$item->id] ?? 0) / 100;
                $novoDesconto = (float) $item->item_venda_desconto + $descontoAdicional;
                // Snapshot do quanto esta aplicação somou neste item — permite
                // desfazer exatamente esse valor depois, sem afetar qualquer
                // desconto que o item já tivesse (pedido, promoção, manual).
                $item->item_venda_desconto_percentual_aplicado = $descontoAdicional;
                $this->aplicarDescontoNoItem($item, $novoDesconto);
            }

            $venda->venda_desconto_percentual = $percentual;
            $venda->save();

            $this->vendaService->atualizarValoresdaVenda($venda->id);

            return response()->json(['success' => 'Desconto percentual aplicado!']);
        });
    }

    /**
     * Desfaz a última aplicação de desconto percentual da venda: subtrai de
     * cada item exatamente o valor que aquela aplicação somou (preservando
     * qualquer desconto anterior, seja do pedido ou manual) e libera a trava
     * para uma nova aplicação percentual.
     */
    public function desfazerDescontoPercentualVenda(Request $request)
    {
        $venda_id = $request->input('venda_id');

        $venda = Venda::find($venda_id);
        if (! $venda) {
            return response()->json(['error' => 'Venda não encontrada'], 404);
        }

        if (is_null($venda->venda_desconto_percentual)) {
            return response()->json(['error' => 'Não há desconto percentual aplicado nesta venda.'], 422);
        }

        return DB::transaction(function () use ($venda) {
            $itens = ItensVenda::with('produto')
                ->where('item_venda_venda_id', $venda->id)
                ->where('item_venda_status', 'INSERIDO')
                ->lockForUpdate()
                ->get();

            foreach ($itens as $item) {
                if ((float) $item->item_venda_desconto_percentual_aplicado <= 0) {
                    continue;
                }

                $novoDesconto = max(0, (float) $item->item_venda_desconto - (float) $item->item_venda_desconto_percentual_aplicado);
                $item->item_venda_desconto_percentual_aplicado = 0;
                $this->aplicarDescontoNoItem($item, $novoDesconto);
            }

            $venda->venda_desconto_percentual = null;
            $venda->save();

            $this->vendaService->atualizarValoresdaVenda($venda->id);

            return response()->json(['success' => 'Desconto percentual desfeito!']);
        });
    }

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        // Recebe os IDs dos pedidos e o ID da venda do request
        $pedido_id = 1;
        $venda_id = 73;

        // Obter a venda
        $venda = Venda::find($venda_id);

        if (! $venda) {
            return response()->json(['error' => 'Venda não encontrada'], 404);
        }

        // Obter todos os itens dos pedidos fornecidos
        $itensPedido = ItensPedido::where('item_pedido_pedido_id', $pedido_id)
            ->where('item_pedido_status', 'INSERIDO')
            ->whereHas('pedido', fn ($pedido) => $pedido->excetoAppParceiro())
            ->get();

        foreach ($itensPedido as $item) {
            $itemVenda = ItensVenda::correspondenteAoItemPedido((int) $venda_id, $item);

            if ($itemVenda) {
                // Se o item já existe na venda, atualizar os valores
                $itemVenda->item_venda_quantidade += $item->item_pedido_quantidade;
                $itemVenda->item_venda_desconto += $item->descontoTotal();
                $itemVenda->item_venda_valor += (($item->produto->produto_preco_venda * $item->item_pedido_quantidade) - $item->descontoTotal() + $item->item_pedido_valor_adicionais);

                $itemVenda->item_venda_quantidade_tributavel += $item->item_pedido_quantidade;
                $itemVenda->item_venda_valor_unitario_tributavel += $item->produto->produto_preco_venda - ($item->descontoTotal() / $item->item_pedido_quantidade);
                $itemVenda->item_venda_valor_base_calculo += (($item->produto->produto_preco_venda * $item->item_pedido_quantidade) - $item->descontoTotal() + $item->item_pedido_valor_adicionais);
                $itemVenda->item_venda_valor_icms += ((($item->produto->produto_preco_venda * $item->item_pedido_quantidade) - $item->descontoTotal() + $item->item_pedido_valor_adicionais) * $item->produto->produto_valor_percentual_icms) / 100;
                $itemVenda->item_venda_valor_pis += ((($item->produto->produto_preco_venda * $item->item_pedido_quantidade) - $item->descontoTotal() + $item->item_pedido_valor_adicionais) * $item->produto->produto_valor_percentual_pis) / 100;
                $itemVenda->item_venda_valor_cofins += ((($item->produto->produto_preco_venda * $item->item_pedido_quantidade) - $item->descontoTotal() + $item->item_pedido_valor_adicionais) * $item->produto->produto_valor_percentual_cofins) / 100;
                $itemVenda->save();
            } else {
                // Buscar o último número sequencial da venda
                $lastItem = ItensVenda::where('item_venda_venda_id', $venda_id)
                    ->orderBy('item_numero', 'desc')
                    ->first();

                // Definir o próximo número sequencial
                $nextItemNumber = $lastItem ? $lastItem->item_numero + 1 : 1;
                $quantidade_unitaria = 1;
                if ($item->item_pedido_quantidade < 1) {
                    $quantidade_unitaria = $item->item_pedido_quantidade;
                }

                // Se o item não existe na venda, adicionar o item
                ItensVenda::create([
                    'item_numero' => $nextItemNumber,
                    'item_venda_venda_id' => $venda_id,
                    'item_venda_produto_id' => $item->item_pedido_produto_id,
                    'item_venda_quantidade' => $item->item_pedido_quantidade,
                    'item_venda_valor_unitario' => $item->produto->produto_preco_venda,
                    'item_venda_desconto' => $item->descontoTotal(),
                    'item_venda_valor' => (($item->produto->produto_preco_venda * $item->item_pedido_quantidade) - $item->descontoTotal() + $item->item_pedido_valor_adicionais),
                    'item_venda_status' => 'INSERIDO',

                    // Impostos
                    'item_venda_quantidade_tributavel' => $item->item_pedido_quantidade,
                    'item_venda_valor_unitario_tributavel' => $item->produto->produto_preco_venda - ($item->descontoTotal() / $item->item_pedido_quantidade),
                    'item_venda_valor_base_calculo' => (($item->produto->produto_preco_venda * $item->item_pedido_quantidade) - $item->descontoTotal() + $item->item_pedido_valor_adicionais),
                    'item_venda_valor_icms' => ((($item->produto->produto_preco_venda * $item->item_pedido_quantidade) - $item->descontoTotal() + $item->item_pedido_valor_adicionais) * $item->produto->produto_valor_percentual_icms) / 100,
                    'item_venda_valor_pis' => ((($item->produto->produto_preco_venda * $item->item_pedido_quantidade) - $item->descontoTotal() + $item->item_pedido_valor_adicionais) * $item->produto->produto_valor_percentual_pis) / 100,
                    'item_venda_valor_cofins' => ((($item->produto->produto_preco_venda * $item->item_pedido_quantidade) - $item->descontoTotal() + $item->item_pedido_valor_adicionais) * $item->produto->produto_valor_percentual_cofins) / 100,
                ]);
            }
        }

        // Atualizar valores da venda
        // $this->vendaService->atualizarValoresdaVenda($request->input('venda_id'));

        return response()->json(['success' => 'Adicionado']);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function listarItensVenda(Request $request)
    {
        $venda_id = $request->input('venda_id');
        $itensVenda = ItensVenda::with('produto.categoria', 'produto.ap_produto_id.adicional', 'adicionaisItemVenda.adicional')
            ->where('item_venda_venda_id', $venda_id)
            ->where('item_venda_status', 'INSERIDO')->get();

        return response()->json($itensVenda, 200);
    }

    /**
     * Atualiza os tributos do item da venda.
     */
    private function atualizarTributos($itemVenda, $item, $valorTotal)
    {
        $itemVenda->item_venda_valor_base_calculo += $valorTotal;
        $itemVenda->item_venda_valor_icms += ($valorTotal * $item->produto->produto_valor_percentual_icms) / 100;
        $itemVenda->item_venda_valor_pis += ($valorTotal * $item->produto->produto_valor_percentual_pis) / 100;
        $itemVenda->item_venda_valor_cofins += ($valorTotal * $item->produto->produto_valor_percentual_cofins) / 100;
        $itemVenda->item_venda_valor_total_tributos += ($valorTotal * ($item->produto->produto_valor_percentual_icms + $item->produto->produto_valor_percentual_pis + $item->produto->produto_valor_percentual_cofins)) / 100;
    }

    /**
     * Adiciona ou atualiza os adicionais do item.
     */
    private function adicionarOuAtualizarAdicionais($item, $itemVenda)
    {
        $adicionaisPedido = AdicionaisItemPedido::where('aip_item_pedido_id', $item->id)->get();

        foreach ($adicionaisPedido as $adicionalPedido) {
            $adicionalVenda = AdicionaisItemVenda::where('aiv_item_venda_id', $itemVenda->id)
                ->where('aiv_adicional_id', $adicionalPedido->aip_adicional_id)
                ->first();

            if ($adicionalVenda) {
                $adicionalVenda->aiv_quantidade += $adicionalPedido->aip_quantidade;
                $adicionalVenda->aiv_valor_total += $adicionalPedido->aip_valor_total;
                $adicionalVenda->save();
            } else {
                AdicionaisItemVenda::create([
                    'aiv_adicional_id' => $adicionalPedido->aip_adicional_id,
                    'aiv_item_venda_id' => $itemVenda->id,
                    'aiv_valor_unitario' => $adicionalPedido->aip_valor_unitario,
                    'aiv_quantidade' => $adicionalPedido->aip_quantidade,
                    'aiv_valor_total' => $adicionalPedido->aip_valor_total,
                ]);
            }
        }
    }

    /**
     * Adiciona Itens dos Pedidos na venda
     */
    private function adicionarItensPedidoNaVenda($venda_id, $itensPedido)
    {
        foreach ($itensPedido as $item) {

            // Verifica se o ITEM ATUAL tem adicionais
            $itemAtualTemAdicionais = (isset($item->adicionaisItemVenda) &&
                $item->adicionaisItemVenda !== null &&
                ! $item->adicionaisItemVenda->isEmpty()) ||
                ($item->item_pedido_valor_adicionais > 0);

            // Pizza de sabores nunca mescla — ver LancamentoItensVendaService::lancarItens().
            // Nem item com respostas (borda, ponto da carne): cada escolha é
            // uma linha própria na venda.
            $itemVenda = $item->ehMultiSabor() || $item->respostas() !== []
                ? null
                : ItensVenda::where('item_venda_produto_id', $item->item_pedido_produto_id)
                    ->where('item_venda_venda_id', $venda_id)
                    ->where('item_venda_valor_adicionais', 0)
                    ->whereNull('item_venda_sabores')
                    ->whereNull('item_venda_respostas')
                    ->first();

            // Só atualiza item existente se o item ATUAL NÃO tiver adicionais
            if ($itemVenda && ! $itemAtualTemAdicionais) {
                // Atualizar item existente
                $itemVenda->item_venda_quantidade += $item->item_pedido_quantidade;
                $itemVenda->item_venda_desconto += $item->descontoTotal();
                $itemVenda->item_venda_valor += $item->item_pedido_valor;
                $itemVenda->item_venda_quantidade_tributavel += $item->item_pedido_quantidade;
                $this->atualizarTributos($itemVenda, $item, $item->item_pedido_valor);
                $itemVenda->save();
            } else {
                // Criar novo item (sempre cria se o item ATUAL tiver adicionais)
                $lastItem = ItensVenda::where('item_venda_venda_id', $venda_id)
                    ->orderBy('item_numero', 'desc')
                    ->first();
                $nextItemNumber = $lastItem ? $lastItem->item_numero + 1 : 1;

                // item_pedido_valor(_adicionais/_unitario) já vem correto do pedido
                // — o adicional é sempre cobrado pela sua própria quantidade (1
                // porção), independente da fração do produto (inteira, meia,
                // terço etc.). Não recalcular nem escalar por item_pedido_quantidade
                // aqui; só copiar. (Havia um caso especial para quantidade 0.5 que
                // dividia o adicional por 2 para compensar uma duplicação que a
                // tela de pedido fazia — essa duplicação não existe mais, então a
                // divisão só cobrava metade do adicional errado.)
                $valorEfetivo = $item->item_pedido_valor;
                $itemVenda = ItensVenda::create([
                    'item_numero' => $nextItemNumber,
                    'item_venda_venda_id' => $venda_id,
                    'item_venda_produto_id' => $item->item_pedido_produto_id,
                    'item_venda_quantidade' => $item->item_pedido_quantidade,
                    'item_venda_valor_unitario' => $item->item_pedido_valor_unitario,
                    'item_venda_valor_adicionais' => $item->item_pedido_valor_adicionais,
                    'item_venda_desconto' => $item->descontoTotal(),
                    'item_venda_valor' => $valorEfetivo,
                    'item_venda_sabores' => $item->item_pedido_sabores,
                    'item_venda_respostas' => $item->item_pedido_respostas,
                    'item_venda_status' => 'INSERIDO',
                    'item_venda_quantidade_tributavel' => $item->item_pedido_quantidade,
                    'item_venda_valor_unitario_tributavel' => $item->item_pedido_valor_unitario,
                    'item_venda_valor_base_calculo' => $valorEfetivo,
                    'item_venda_valor_icms' => ($valorEfetivo * $item->produto->produto_valor_percentual_icms) / 100,
                    'item_venda_valor_pis' => ($valorEfetivo * $item->produto->produto_valor_percentual_pis) / 100,
                    'item_venda_valor_cofins' => ($valorEfetivo * $item->produto->produto_valor_percentual_cofins) / 100,
                    'item_venda_valor_total_tributos' => ($valorEfetivo * ($item->produto->produto_valor_percentual_icms + $item->produto->produto_valor_percentual_pis + $item->produto->produto_valor_percentual_cofins)) / 100,
                ]);
            }

            // Atualizar ou criar adicionais
            $this->adicionarOuAtualizarAdicionais($item, $itemVenda);
        }
    }

    /**
     * Remove os adicionais do item.
     */
    private function removeAdicionais($itemVenda)
    {
        $adicionaisVenda = AdicionaisItemVenda::where('aiv_item_venda_id', $itemVenda->id)->get();

        foreach ($adicionaisVenda as $adicionalVenda) {

            $adicionalVenda->delete();
        }
    }

    /**
     * Finaliza a sessão de mesa quando todos os itens dos seus pedidos foram
     * recebidos (lançados) na venda. A mesa só é liberada se a sessão recebida
     * for a mesma que está ocupando a mesa no momento (mesa_sessao_atual_id).
     *
     * Retorna true se a sessão foi finalizada automaticamente, false caso contrário.
     */
    private function finalizarSessaoSeCompleta(int $sessaoMesaId): bool
    {
        $sessao = SessaoMesa::find($sessaoMesaId);
        // Só finaliza sessões que ainda estão em aberto ou fechadas (não recebidas)
        if (! $sessao || ! in_array($sessao->sessao_mesa_status, ['ABERTA', 'FECHADA'])) {
            return false;
        }

        // Deve haver pelo menos um pedido ativo para que a sessão faça sentido
        $temPedidosAtivos = Pedido::where('pedido_sessao_mesa_id', $sessaoMesaId)
            ->whereNotIn('pedido_status', ['CANCELADO', 'FINALIZADO'])
            ->exists();

        if (! $temPedidosAtivos) {
            return false;
        }

        // Verifica se ainda há itens não recebidos nos pedidos ativos da sessão
        $pendentes = ItensPedido::whereHas('pedido', function ($q) use ($sessaoMesaId) {
            $q->where('pedido_sessao_mesa_id', $sessaoMesaId)
                ->whereNotIn('pedido_status', ['CANCELADO', 'FINALIZADO']);
        })
            ->where('item_pedido_status', 'INSERIDO')
            ->whereNull('item_pedido_venda_id')
            ->count();

        if ($pendentes > 0) {
            return false;
        }

        // Todos os itens recebidos: finaliza a sessão
        $sessao->update(['sessao_mesa_status' => 'FINALIZADA']);

        // Libera a mesa apenas se ela ainda estiver ocupada por ESTA sessão.
        // Se já houver uma nova sessão ocupando a mesa, ela permanece OCUPADA.
        $mesa = Mesa::find($sessao->sessao_mesa_mesa_id);
        if ($mesa
            && $mesa->mesa_status === 'OCUPADA'
            && (int) $mesa->mesa_sessao_atual_id === (int) $sessao->id) {
            $mesa->update([
                'mesa_status' => 'LIBERADA',
                'mesa_sessao_atual_id' => null,
            ]);
        }

        return true;
    }
}

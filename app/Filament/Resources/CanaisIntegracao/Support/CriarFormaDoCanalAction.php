<?php

namespace App\Filament\Resources\CanaisIntegracao\Support;

use App\Models\CanalIntegracao;
use App\Models\OpcoesPagamento;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;

/**
 * Cria a forma de pagamento "Online – <canal>" (D24) e vincula ao canal: é a
 * forma da venda criada no "Retirado" do pedido do app
 * (FinalizadorVendaPedidoExterno). Fora do caixa, sem NFC-e automática (a nota
 * é do app), fora do cardápio e não confirmável no pedido. Só aparece enquanto
 * o canal não tem forma.
 */
class CriarFormaDoCanalAction
{
    public static function make(): Action
    {
        return Action::make('criarFormaDoCanal')
            ->label('Criar forma do canal')
            ->icon(Heroicon::OutlinedCreditCard)
            ->color('gray')
            ->authorize('update')
            ->visible(fn (CanalIntegracao $record): bool => ! $record->trashed() && blank($record->forma_pagamento_id))
            ->requiresConfirmation()
            ->modalHeading(fn (CanalIntegracao $record): string => "Criar a forma de pagamento de {$record->nome}")
            ->modalDescription(fn (CanalIntegracao $record): string => 'Cria a forma "'.self::nomeDaForma($record).'", fora do caixa e sem NFC-e automática, e a usa nos pedidos deste canal. Depois, escolha nela o plano de receita e a conta financeira "A receber – '.$record->nome.'".')
            ->modalSubmitActionLabel('Criar')
            ->action(function (CanalIntegracao $record, EditRecord $livewire): void {
                $forma = self::criar($record);

                $livewire->refreshFormData(['forma_pagamento_id']);

                Notification::make()
                    ->success()
                    ->title("Forma \"{$forma->opcaopag_nome}\" criada e vinculada ao canal")
                    ->body('Configure nela o plano de receita e a conta financeira em Formas de pagamento.')
                    ->send();
            });
    }

    /** Cria e vincula, com o canal travado; se outra pessoa já vinculou uma forma, devolve essa. */
    public static function criar(CanalIntegracao $canal): OpcoesPagamento
    {
        return DB::transaction(function () use ($canal): OpcoesPagamento {
            $travado = CanalIntegracao::whereKey($canal->getKey())->lockForUpdate()->firstOrFail();

            if (filled($travado->forma_pagamento_id) && ($existente = OpcoesPagamento::find($travado->forma_pagamento_id)) !== null) {
                $canal->setRawAttributes($travado->getAttributes(), true);

                return $existente;
            }

            $forma = OpcoesPagamento::create([
                'opcaopag_nome' => self::nomeDaForma($travado),
                'opcaopag_descricao' => "Pago pelo cliente no app {$travado->nome}.",
                'opcaopag_aparece_cardapio' => false,
                'opcaopag_tipo_taxa' => 'N/A',
                'opcaopag_desc_nfe' => 'others',
                'opcaopag_envio_automatico_nfe' => false,
                'opcaopag_valor_percentual_taxa' => 0,
                'opcaopag_requer_bandeira' => false,
                'opcaopag_requer_autorizacao' => false,
                'opcaopag_stone_integrada' => false,
                'opcaopag_pix_cnpj' => false,
                'opcaopag_confirmavel_no_pedido' => false,
                'opcaopag_carteira_influenciador' => false,
                'opcaopag_haver_cliente' => false,
                'opcaopag_fora_do_caixa' => true,
            ]);

            $travado->forceFill(['forma_pagamento_id' => $forma->id])->save();
            $canal->setRawAttributes($travado->getAttributes(), true);

            return $forma;
        });
    }

    private static function nomeDaForma(CanalIntegracao $canal): string
    {
        return "Online – {$canal->nome}";
    }
}

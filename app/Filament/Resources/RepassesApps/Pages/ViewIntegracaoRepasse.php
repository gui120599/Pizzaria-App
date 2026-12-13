<?php

namespace App\Filament\Resources\RepassesApps\Pages;

use App\Filament\Resources\RepassesApps\IntegracaoRepasseResource;
use App\Filament\Resources\RepassesApps\Support\AcoesRepasse;
use App\Filament\Resources\RepassesApps\Support\ExtratoDoRepasse;
use App\Filament\Resources\RepassesApps\Tables\IntegracaoRepassesTable;
use App\Models\IntegracaoRepasse;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\ViewRecord;
use Livewire\Attributes\On;

/**
 * Página do repasse (rascunho, confirmado ou estornado). As ações mudam o
 * repasse pelos serviços (AcoesRepasse); o tratamento das linhas fica no
 * ItensRelationManager, que avisa esta página pelo evento
 * AcoesRepasse::EVENTO para os totais e as pendências se atualizarem.
 *
 * @property IntegracaoRepasse $record
 */
class ViewIntegracaoRepasse extends ViewRecord
{
    protected static string $resource = IntegracaoRepasseResource::class;

    public function getTitle(): string
    {
        return "Repasse #{$this->record->id} — {$this->record->canal->nome} (".IntegracaoRepassesTable::periodo($this->record).')';
    }

    #[On(AcoesRepasse::EVENTO)]
    public function atualizarRepasse(): void
    {
        $this->record->refresh();
    }

    protected function getHeaderActions(): array
    {
        return [
            AcoesRepasse::confirmar(),
            AcoesRepasse::refazerConferencia(),
            AcoesRepasse::alterarCredito(),
            AcoesRepasse::estornar(),
            AcoesRepasse::baixarPlanilha(),
            DeleteAction::make()
                ->visible(fn (IntegracaoRepasse $record): bool => $record->ehRascunho())
                ->after(ExtratoDoRepasse::apagarArquivo(...)),
        ];
    }
}

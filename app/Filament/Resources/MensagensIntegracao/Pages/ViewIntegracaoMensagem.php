<?php

namespace App\Filament\Resources\MensagensIntegracao\Pages;

use App\Enums\EventoIntegracaoEnum;
use App\Filament\Resources\MensagensIntegracao\IntegracaoMensagemResource;
use App\Filament\Resources\MensagensIntegracao\Support\ReenviarMensagemAction;
use App\Models\IntegracaoMensagem;
use Filament\Resources\Pages\ViewRecord;

/**
 * @property IntegracaoMensagem $record
 */
class ViewIntegracaoMensagem extends ViewRecord
{
    protected static string $resource = IntegracaoMensagemResource::class;

    public function getTitle(): string
    {
        $tipo = EventoIntegracaoEnum::tryFrom($this->record->tipo)?->label() ?? $this->record->tipo;

        return "Mensagem #{$this->record->id} — {$tipo}";
    }

    protected function getHeaderActions(): array
    {
        return [
            ReenviarMensagemAction::make(),
        ];
    }
}

<?php

namespace App\Filament\Resources\RepassesApps\Pages;

use App\Exceptions\RepasseAppException;
use App\Filament\Resources\RepassesApps\IntegracaoRepasseResource;
use App\Filament\Resources\RepassesApps\Schemas\IntegracaoRepasseForm;
use App\Filament\Resources\RepassesApps\Support\ExtratoDoRepasse;
use App\Models\CanalIntegracao;
use App\Models\IntegracaoRepasse;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\CreateRecord\Concerns\HasWizard;
use Illuminate\Database\Eloquent\Model;

/**
 * Novo repasse em duas etapas (D58): canal e período (com a prévia dos
 * pedidos sem repasse), depois o extrato por totais ou por planilha. Ao
 * concluir, monta o rascunho, aplica o extrato e leva à página do repasse,
 * onde ficam as divergências e a confirmação. `?canal=ID` pré-escolhe o
 * canal (ação "Novo repasse" do quadro A receber dos apps).
 */
class CreateIntegracaoRepasse extends CreateRecord
{
    use HasWizard;

    protected static string $resource = IntegracaoRepasseResource::class;

    protected static ?string $title = 'Novo repasse';

    /** @return array<int, mixed> */
    protected function getSteps(): array
    {
        return IntegracaoRepasseForm::etapas();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        try {
            $resultado = ExtratoDoRepasse::montarEAplicar(
                CanalIntegracao::query()->deProducao()->findOrFail($data['canal_id']),
                $data['periodo_inicio'],
                $data['periodo_fim'],
                $data,
            );
        } catch (RepasseAppException $erro) {
            Notification::make()->danger()->title('Não foi possível montar o repasse')->body($erro->getMessage())->persistent()->send();

            $this->halt();
        }

        ExtratoDoRepasse::notificar($resultado, 'Repasse montado');

        return $resultado->repasse;
    }

    protected function getCreatedNotification(): ?Notification
    {
        return null;
    }

    protected function getRedirectUrl(): string
    {
        /** @var IntegracaoRepasse $repasse */
        $repasse = $this->getRecord();

        return IntegracaoRepasseResource::getUrl('view', ['record' => $repasse]);
    }
}

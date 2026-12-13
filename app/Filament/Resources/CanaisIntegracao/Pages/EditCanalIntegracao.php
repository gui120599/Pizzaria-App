<?php

namespace App\Filament\Resources\CanaisIntegracao\Pages;

use App\Exceptions\CanalComPedidosReaisException;
use App\Filament\Resources\CanaisIntegracao\CanalIntegracaoResource;
use App\Filament\Resources\CanaisIntegracao\Schemas\CanalIntegracaoForm;
use App\Filament\Resources\CanaisIntegracao\Support\CriarFormaDoCanalAction;
use App\Filament\Resources\CanaisIntegracao\Support\EnviarEventoTesteAction;
use App\Filament\Resources\CanaisIntegracao\Support\GerarTokenCanalAction;
use App\Filament\Resources\CanaisIntegracao\Support\PausarAppsAction;
use App\Filament\Resources\CanaisIntegracao\Support\RetomarAppsAction;
use App\Models\CanalIntegracao;
use App\Services\Integracao\Catalogo\CatalogoPublicado;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

/**
 * @property CanalIntegracao $record
 */
class EditCanalIntegracao extends EditRecord
{
    protected static string $resource = CanalIntegracaoResource::class;

    protected function getHeaderActions(): array
    {
        return [
            GerarTokenCanalAction::make(),
            CriarFormaDoCanalAction::make(),
            PausarAppsAction::doCanal(),
            RetomarAppsAction::doCanal(),
            EnviarEventoTesteAction::make(),
            DeleteAction::make(),
            RestoreAction::make(),
            ForceDeleteAction::make()
                ->before(function (ForceDeleteAction $action, CanalIntegracao $record): void {
                    if ($record->temPedidosReais()) {
                        Notification::make()->danger()->title(CanalComPedidosReaisException::MENSAGEM)->send();
                        $action->cancel();
                    }
                }),
        ];
    }

    /**
     * A seção "Repasse" grava só algumas chaves de `configuracoes`: as outras
     * (simulação automática dos pedidos de teste, por exemplo) são mantidas.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (array_key_exists('configuracoes', $data)) {
            $data['configuracoes'] = array_replace((array) ($this->record->configuracoes ?? []), (array) ($data['configuracoes'] ?? []));
        }

        return $data;
    }

    /**
     * O percentual de acréscimo e o conector entram no catálogo publicado:
     * descarta o cache. Ao desligar o modo teste de um canal com pedidos de
     * teste, avisa que eles continuam de teste (D49), sem impedir.
     */
    protected function afterSave(): void
    {
        app(CatalogoPublicado::class)->esquecer($this->record);

        if ($this->record->wasChanged('modo_teste') && ! $this->record->modo_teste && $this->record->pedidosExternos()->teste()->exists()) {
            Notification::make()
                ->warning()
                ->title('Modo teste desligado')
                ->body(CanalIntegracaoForm::AVISO_DESLIGAR_MODO_TESTE)
                ->persistent()
                ->send();
        }
    }
}

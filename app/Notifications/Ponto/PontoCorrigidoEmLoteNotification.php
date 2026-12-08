<?php

namespace App\Notifications\Ponto;

use App\Filament\Garcom\Pages\MeuEspelho;
use App\Models\Colaborador;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Notifications\Notification;

/**
 * Ao colaborador: o gestor mexeu em vários dias do ponto dele de uma vez
 * (lançou pela escala, desfez lançamentos). Um aviso só para o lote, em vez
 * de um PontoCorrigidoNotification por dia.
 */
class PontoCorrigidoEmLoteNotification extends Notification
{
    /**
     * @param  list<string>  $dias  datas Y-m-d afetadas, em ordem
     * @param  string  $acao  o que o gestor fez, ex.: "lançou pelos horários da escala"
     */
    public function __construct(
        public readonly Colaborador $colaborador,
        public readonly array $dias,
        public readonly User $gestor,
        public readonly string $acao,
    ) {}

    /** @return array<int, string> */
    public function via(User $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(User $notifiable): array
    {
        $primeiro = CarbonImmutable::parse($this->dias[0])->format('d/m');
        $ultimo = CarbonImmutable::parse($this->dias[array_key_last($this->dias)])->format('d/m');
        $quantos = count($this->dias);

        return [
            ...FilamentNotification::make()
                ->title("Seu ponto de {$primeiro} a {$ultimo} foi corrigido")
                ->body("{$this->gestor->name_first} {$this->acao} {$quantos} dia(s). Confira e dê ciência; se algum dia não bate, peça o ajuste.")
                ->icon(Heroicon::OutlinedPencilSquare)
                ->iconColor('warning')
                ->actions([
                    Action::make('abrir')->label('Ver e dar ciência')->url(MeuEspelho::getUrl(panel: 'garcom'))->markAsRead(),
                ])
                ->getDatabaseMessage(),
            'colaborador_id' => $this->colaborador->id,
            'dias' => $this->dias,
        ];
    }
}

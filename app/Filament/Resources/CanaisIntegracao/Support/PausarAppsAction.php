<?php

namespace App\Filament\Resources\CanaisIntegracao\Support;

use App\Models\CanalIntegracao;
use App\Models\HorarioFuncionamento;
use App\Models\Pedido;
use App\Services\Integracao\PausaDosApps;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * "Pausar apps" (D39): fecha a loja nos apps de delivery por um tempo (cozinha
 * sobrecarregada), sem desativar o canal nem derrubar o token. Grava
 * `fechado_ate` e avisa `loja.fechada` na hora (PausaDosApps).
 *
 * Autorização:
 * - no Painel de Pedidos (make()), quem pausa é a operação: vale a mesma
 *   regra de aceitar pedido de app no painel (PedidoPolicy::accept, permission
 *   `accept:pedido`, que Gerente e Atendente têm). A policy do canal é só do
 *   Admin porque a tela dele gera tokens, e não serve para a operação.
 * - na página do canal (doCanal()), vale a policy do canal (`update`).
 *
 * No Painel de Pedidos só entram os canais fora do modo teste (D48); o canal
 * de homologação é pausado pela página dele.
 */
class PausarAppsAction
{
    /** Opção de duração => rótulo no select. */
    public const DURACOES = [
        '30' => '30 minutos',
        '60' => '1 hora',
        '120' => '2 horas',
        self::FIM_DO_EXPEDIENTE => 'Até o fim do expediente',
    ];

    /**
     * Até o fechamento do horário de funcionamento aberto agora (que pode
     * cair depois da meia-noite); sem horário aberto, até o fim de hoje.
     */
    public const FIM_DO_EXPEDIENTE = 'fim_do_expediente';

    private const TODOS = 'todos';

    /** Painel de Pedidos: escolhe "Todos os apps" ou um canal ativo fora do modo teste. */
    public static function make(): Action
    {
        return self::base()
            ->label('Pausar apps')
            ->authorize(fn (): bool => (bool) Auth::user()?->can('accept', Pedido::class))
            ->modalHeading('Pausar os apps de delivery')
            ->schema([
                Select::make('canal')
                    ->label('App')
                    ->options(fn (): array => [self::TODOS => 'Todos os apps']
                        + CanalIntegracao::query()->ativos()->deProducao()->orderBy('nome')->pluck('nome', 'id')->all())
                    ->default(self::TODOS)
                    ->selectablePlaceholder(false)
                    ->required(),
                self::campoDuracao(),
            ])
            ->action(function (array $data): void {
                $canais = CanalIntegracao::query()
                    ->ativos()
                    ->deProducao()
                    ->when($data['canal'] !== self::TODOS, fn ($query) => $query->whereKey($data['canal']))
                    ->orderBy('nome')
                    ->get();

                self::pausar($canais, $data['duracao'], $data['canal'] === self::TODOS ? 'Apps pausados' : null);
            });
    }

    /** Página do canal: só aquele canal. */
    public static function doCanal(): Action
    {
        return self::base()
            ->label('Pausar loja no app')
            ->authorize('update')
            ->visible(fn (CanalIntegracao $record): bool => ! $record->trashed() && $record->ativo)
            ->modalHeading(fn (CanalIntegracao $record): string => "Pausar a loja em {$record->nome}")
            ->schema([self::campoDuracao()])
            ->action(fn (CanalIntegracao $record, array $data) => self::pausar(new Collection([$record]), $data['duracao']));
    }

    /** Fim da pausa para a opção escolhida. */
    public static function fimDaPausa(string $duracao): CarbonInterface
    {
        if ($duracao === self::FIM_DO_EXPEDIENTE) {
            return HorarioFuncionamento::fechamentoCorrente() ?? Carbon::today()->endOfDay();
        }

        return Carbon::now()->addMinutes((int) $duracao);
    }

    /** "21:30", "o fim do dia" (23:59:59 de hoje) ou "13/12 01:30" (outro dia). */
    public static function horario(CarbonInterface $fim): string
    {
        if (! $fim->isToday()) {
            return $fim->format('d/m H:i');
        }

        return $fim->format('H:i:s') === '23:59:59' ? 'o fim do dia' : $fim->format('H:i');
    }

    private static function base(): Action
    {
        return Action::make('pausarApps')
            ->icon(Heroicon::OutlinedPauseCircle)
            ->color('warning')
            ->modalDescription('Enquanto pausada, a loja aparece fechada no app e pedidos novos são recusados. Os pedidos já recebidos seguem normalmente.')
            ->modalSubmitActionLabel('Pausar')
            ->modalWidth('md');
    }

    private static function campoDuracao(): Select
    {
        return Select::make('duracao')
            ->label('Por quanto tempo')
            ->options(self::DURACOES)
            ->default('30')
            ->selectablePlaceholder(false)
            ->required();
    }

    /** @param  Collection<int, CanalIntegracao>  $canais */
    private static function pausar(Collection $canais, string $duracao, ?string $titulo = null): void
    {
        if ($canais->isEmpty()) {
            Notification::make()->warning()->title('Nenhum app ativo para pausar')->send();

            return;
        }

        $fim = self::fimDaPausa($duracao);
        app(PausaDosApps::class)->pausar($canais, $fim);

        $titulo ??= $canais->count() === 1 ? "{$canais->first()->nome} pausado" : 'Apps pausados';

        Notification::make()
            ->success()
            ->title("{$titulo} até ".self::horario($fim))
            ->body('A loja aparece fechada no app e pedidos novos são recusados até lá.')
            ->send();
    }
}

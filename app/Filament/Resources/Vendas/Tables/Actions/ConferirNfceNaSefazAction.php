<?php

namespace App\Filament\Resources\Vendas\Tables\Actions;

use App\Exceptions\NfeIoException;
use App\Models\NfEmissao;
use App\Services\Nfe\ConferenciaSefazNfceService;
use Closure;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

/**
 * "Conferir na SEFAZ": para NFC-e não autorizada aqui, consulta na SEFAZ as
 * chaves de todas as tentativas com o mesmo número. Se uma estiver
 * autorizada, oferece registrá-la na venda em vez de emitir outra nota.
 * Usada na tabela de vendas e no resource de notas fiscais.
 */
class ConferirNfceNaSefazAction
{
    public const NAME = 'conferirNfceNaSefaz';

    /** Status em que o número ainda não foi confirmado aqui. */
    private const STATUS_CONFERIVEIS = [...NfEmissao::STATUS_COM_ERRO, 'Processing', 'Created', 'None', NfEmissao::STATUS_FALHA_ENVIO];

    /** @var array<int, array<string, mixed>> resultado por emissão, para não consultar de novo no mesmo request */
    private static array $conferencias = [];

    /**
     * @param  Closure(Model): ?NfEmissao  $emissaoDoRegistro
     */
    public static function make(Closure $emissaoDoRegistro): Action
    {
        return Action::make(self::NAME)
            ->label('Conferir na SEFAZ')
            ->icon('heroicon-o-shield-check')
            ->color('warning')
            ->authorize(fn (): bool => self::podeEmitir())
            ->visible(fn (Model $record): bool => self::podeEmitir() && in_array($emissaoDoRegistro($record)?->status, self::STATUS_CONFERIVEIS, true))
            ->modalHeading(fn (Model $record): string => 'NFC-e nº '.$emissaoDoRegistro($record)?->numero.' na SEFAZ')
            ->modalContent(fn (Model $record): HtmlString => self::descricao($emissaoDoRegistro($record)))
            ->modalSubmitActionLabel('Registrar como autorizada')
            ->modalSubmitAction(fn (Model $record, Action $action): Action|false => self::conferir($emissaoDoRegistro($record))['autorizada'] ? $action : false)
            ->modalCancelActionLabel('Fechar')
            ->action(function (Model $record, ConferenciaSefazNfceService $servico) use ($emissaoDoRegistro): void {
                $emissao = $emissaoDoRegistro($record);
                $autorizada = $emissao ? $servico->conferir($emissao)['autorizada'] : null;

                try {
                    if ($autorizada === null) {
                        throw new NfeIoException('A SEFAZ não confirmou nenhuma nota autorizada com este número.');
                    }

                    $servico->registrarAutorizada($emissao, $autorizada);
                } catch (NfeIoException $e) {
                    Notification::make()->title('Nota não registrada')->body($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()
                    ->title("NFC-e nº {$emissao->numero} registrada como autorizada")
                    ->body("Chave {$autorizada['chave']}".($autorizada['protocolo'] ? " · protocolo {$autorizada['protocolo']}" : ''))
                    ->success()
                    ->send();
            });
    }

    /** @return array<string, mixed> */
    private static function conferir(?NfEmissao $emissao): array
    {
        if ($emissao === null) {
            return ['autorizada' => null, 'consultas' => [], 'erro' => 'Venda sem NFC-e.'];
        }

        return self::$conferencias[$emissao->id] ??= app(ConferenciaSefazNfceService::class)->conferir($emissao);
    }

    private static function descricao(?NfEmissao $emissao): HtmlString
    {
        $resultado = self::conferir($emissao);
        $moeda = fn (?float $valor): string => $valor === null ? '—' : 'R$ '.number_format($valor, 2, ',', '.');
        $html = '';

        if ($resultado['consultas'] !== []) {
            $html .= '<table class="w-full text-xs"><thead><tr class="text-left text-gray-500"><th class="py-1">Chave</th><th>SEFAZ</th><th>NFe.io</th><th class="text-right">Valor</th></tr></thead><tbody>';

            foreach ($resultado['consultas'] as $consulta) {
                $html .= '<tr class="border-t border-gray-200 dark:border-white/10"><td class="py-1 font-mono break-all pr-2">'.e($consulta['chave']).'</td>'
                    .'<td class="pr-2">'.e($consulta['cstat'].' '.$consulta['motivo']).'</td>'
                    .'<td class="pr-2">'.e($consulta['nfeio_status'] ?? '—').'</td>'
                    .'<td class="text-right">'.e($moeda($consulta['valor'])).'</td></tr>';
            }

            $html .= '</tbody></table>';
        }

        $paragrafos = [];

        if ($resultado['erro']) {
            $paragrafos[] = '<span class="text-danger-600">'.e($resultado['erro']).'</span>';
        }

        if ($autorizada = $resultado['autorizada']) {
            $valorVenda = (float) $emissao?->venda?->venda_valor_total;
            $paragrafos[] = '<strong>A SEFAZ autorizou esta NFC-e</strong> (chave '.e($autorizada['chave']).($autorizada['protocolo'] ? ', protocolo '.e($autorizada['protocolo']) : '').'), mas aqui ela não ficou registrada.';

            if ($autorizada['valor'] !== null && abs($autorizada['valor'] - $valorVenda) > 0.01) {
                $paragrafos[] = '<span class="text-danger-600">Atenção: o valor da nota ('.e($moeda($autorizada['valor'])).') é diferente do valor da venda ('.e($moeda($valorVenda)).').</span>';
            }

            $paragrafos[] = 'Ao registrar, a venda fica com essa nota autorizada e nenhuma nota nova é emitida. Não use "Reenviar" nem "Reemitir com novo número": sairia uma segunda NFC-e para a mesma venda.';
        } elseif (! $resultado['erro']) {
            $paragrafos[] = 'Nenhuma tentativa com este número está autorizada na SEFAZ: o número continua livre. Corrija o que a rejeição aponta e use "Reenviar NFC-e", que reaproveita o mesmo número.';
        }

        return new HtmlString($html.implode('', array_map(fn (string $p): string => '<p class="mt-3 text-sm">'.$p.'</p>', $paragrafos)));
    }

    private static function podeEmitir(): bool
    {
        return auth()->user()?->can('emitir:nfe') ?? false;
    }
}

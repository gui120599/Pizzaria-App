<?php

namespace App\Filament\Resources\MensagensIntegracao\Schemas;

use App\Enums\DirecaoMensagemEnum;
use App\Enums\EventoIntegracaoEnum;
use App\Enums\StatusMensagemEnum;
use App\Models\IntegracaoMensagem;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

class IntegracaoMensagemInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Mensagem')
                ->icon('heroicon-o-inbox-stack')
                ->columns(4)
                ->columnSpanFull()
                ->schema([
                    TextEntry::make('canal.nome')
                        ->label('Canal')
                        ->placeholder('Sem canal'),

                    TextEntry::make('direcao')
                        ->label('Direção')
                        ->badge()
                        ->color(fn (DirecaoMensagemEnum $state): string => $state === DirecaoMensagemEnum::SAIDA ? 'info' : 'gray')
                        ->formatStateUsing(fn (DirecaoMensagemEnum $state): string => $state->label()),

                    TextEntry::make('tipo')
                        ->label('Tipo')
                        ->formatStateUsing(fn (string $state): string => self::tipo($state))
                        ->helperText(fn (string $state): ?string => EventoIntegracaoEnum::tryFrom($state) !== null ? $state : null),

                    TextEntry::make('status')
                        ->label('Status')
                        ->badge()
                        ->color(fn (StatusMensagemEnum $state): string => $state->cor())
                        ->formatStateUsing(fn (StatusMensagemEnum $state): string => $state->label()),

                    TextEntry::make('created_at')
                        ->label('Criada em')
                        ->dateTime('d/m/Y H:i:s'),

                    TextEntry::make('enviado_em')
                        ->label('Enviada em')
                        ->dateTime('d/m/Y H:i:s')
                        ->placeholder('—'),

                    TextEntry::make('proxima_tentativa_em')
                        ->label('Próxima tentativa')
                        ->dateTime('d/m/Y H:i:s')
                        ->placeholder('—'),

                    TextEntry::make('tentativas')
                        ->label('Tentativas'),

                    TextEntry::make('http_status')
                        ->label('HTTP')
                        ->placeholder('—'),

                    TextEntry::make('id_evento')
                        ->label('id_evento')
                        ->state(fn (IntegracaoMensagem $record): ?string => $record->payload['id_evento'] ?? null)
                        ->fontFamily('mono')
                        ->copyable()
                        ->placeholder('—'),

                    TextEntry::make('pedido_id')
                        ->label('Pedido')
                        ->formatStateUsing(fn (int $state): string => "#{$state}")
                        ->placeholder('—'),

                    TextEntry::make('rota')
                        ->label('Requisição')
                        ->state(fn (IntegracaoMensagem $record): ?string => $record->rota !== null ? trim("{$record->metodo} /{$record->rota}") : null)
                        ->fontFamily('mono')
                        ->placeholder('—'),

                    TextEntry::make('ip')
                        ->label('IP')
                        ->placeholder('—'),
                ]),

            Section::make('Último erro')
                ->icon('heroicon-o-exclamation-triangle')
                ->columnSpanFull()
                ->visible(fn (IntegracaoMensagem $record): bool => filled($record->ultimo_erro))
                ->schema([
                    TextEntry::make('ultimo_erro')
                        ->hiddenLabel()
                        ->color('danger'),
                ]),

            Section::make('Payload')
                ->description('Corpo enviado ao app (saída) ou recebido dele (entrada).')
                ->icon('heroicon-o-code-bracket')
                ->columnSpanFull()
                ->collapsible()
                ->schema([
                    TextEntry::make('payload')
                        ->hiddenLabel()
                        ->state(fn (IntegracaoMensagem $record): ?HtmlString => self::json($record->payload))
                        ->placeholder('Sem corpo.'),
                ]),

            Section::make('Resposta')
                ->description('O que o app respondeu (saída) ou o que a API respondeu (entrada).')
                ->icon('heroicon-o-arrow-uturn-left')
                ->columnSpanFull()
                ->collapsible()
                ->schema([
                    TextEntry::make('resposta')
                        ->hiddenLabel()
                        ->state(fn (IntegracaoMensagem $record): ?HtmlString => self::json($record->resposta))
                        ->placeholder('Sem corpo.'),
                ]),
        ]);
    }

    /** Rótulo do evento de saída ou o próprio tipo da entrada (nome da rota). */
    public static function tipo(string $tipo): string
    {
        return EventoIntegracaoEnum::tryFrom($tipo)?->label() ?? $tipo;
    }

    /**
     * JSON formatado (indentado) para exibir; também usado no "Ver" dos
     * pedidos de teste do canal.
     *
     * @param  array<array-key, mixed>|null  $conteudo
     */
    public static function json(?array $conteudo): ?HtmlString
    {
        if ($conteudo === null) {
            return null;
        }

        return new HtmlString(
            '<pre class="text-xs whitespace-pre-wrap break-all font-mono bg-gray-50 dark:bg-white/5 rounded-lg p-3">'
            .e((string) json_encode($conteudo, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))
            .'</pre>'
        );
    }
}

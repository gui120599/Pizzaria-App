<?php

namespace App\Filament\Resources\CanaisIntegracao\Schemas;

use App\Enums\ConectorCanalEnum;
use App\Models\CanalIntegracao;
use App\Models\OpcoesPagamento;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;

class CanalIntegracaoForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Canal')
                ->icon('heroicon-o-arrows-right-left')
                ->columns(2)
                ->columnSpanFull()
                ->schema([
                    TextInput::make('nome')
                        ->label('Nome')
                        ->required()
                        ->maxLength(100)
                        ->placeholder('Ex.: App Parceiro'),

                    TextInput::make('slug')
                        ->label('Identificador')
                        ->maxLength(60)
                        ->alphaDash()
                        ->unique(ignoreRecord: true)
                        ->required(fn (string $operation): bool => $operation === 'edit')
                        ->helperText('Usado nos registros de mensagens. Em branco, é gerado a partir do nome.'),

                    Select::make('conector')
                        ->label('Formato da API')
                        ->options(collect(ConectorCanalEnum::cases())
                            ->mapWithKeys(fn (ConectorCanalEnum $conector): array => [$conector->value => $conector->label()])
                            ->all())
                        ->disableOptionWhen(fn (string $value): bool => $value !== ConectorCanalEnum::API_PROPRIA->value)
                        ->default(ConectorCanalEnum::API_PROPRIA->value)
                        ->selectablePlaceholder(false)
                        ->required()
                        ->helperText('Open Delivery ainda não está disponível.'),

                    Select::make('forma_pagamento_id')
                        ->label('Forma de pagamento dos pedidos')
                        ->relationship(
                            'formaPagamento',
                            'opcaopag_nome',
                            modifyQueryUsing: fn (Builder $query, ?CanalIntegracao $record): Builder => $query->where(fn (Builder $formas): Builder => $formas
                                ->doCanalDeApp()
                                ->when($record?->forma_pagamento_id, fn (Builder $atual, int|string $id): Builder => $atual->orWhere($formas->qualifyColumn('id'), $id))),
                        )
                        ->searchable()
                        ->preload()
                        ->rule(fn (): Closure => self::regraFormaDoCanal())
                        ->helperText('Usada nos pedidos que chegarem por este canal. Só aparecem formas "fora do caixa" e sem envio automático de NFC-e (a nota é do app). Use "Criar forma do canal" se não houver nenhuma.'),

                    TextInput::make('tempo_preparo_minutos')
                        ->label('Tempo estimado')
                        ->numeric()
                        ->integer()
                        ->minValue(1)
                        ->maxValue(600)
                        ->default(40)
                        ->suffix('min')
                        ->required()
                        ->helperText('Informado ao app na situação da loja.'),

                    TextInput::make('minutos_alerta_aceite')
                        ->label('Alerta de pedido sem aceite')
                        ->numeric()
                        ->integer()
                        ->minValue(1)
                        ->maxValue(120)
                        ->default(5)
                        ->suffix('min')
                        ->required(),

                    TextInput::make('percentual_acrescimo_opcoes')
                        ->label('Acréscimo em adicionais e opções')
                        ->numeric()
                        ->minValue(0)
                        ->maxValue(999.99)
                        ->step(0.01)
                        ->default(0)
                        ->suffix('%')
                        ->required()
                        ->helperText('Aplicado ao valor de adicionais e opções de perguntas (ex.: borda) no catálogo do canal. Os produtos têm preço próprio na aba Produtos.'),

                    Toggle::make('ativo')
                        ->label('Ativo')
                        ->default(false)
                        ->helperText('Desativado, o token deixa de funcionar e o app não acessa a API.'),

                    Toggle::make('modo_teste')
                        ->label('Modo teste')
                        ->default(true)
                        ->helperText('Para homologação com o parceiro.'),
                ]),

            Section::make('Webhook')
                ->description('Endereço para avisar o app sobre pedidos, catálogo e loja. Use "Enviar evento de teste" para conferir.')
                ->icon('heroicon-o-bell-alert')
                ->columns(2)
                ->columnSpanFull()
                ->collapsible()
                ->collapsed()
                ->schema([
                    TextInput::make('webhook_url')
                        ->label('URL do webhook')
                        ->url()
                        ->maxLength(255)
                        ->rule(fn (Get $get): Closure => self::regraWebhookHttps((bool) $get('modo_teste')))
                        ->helperText('Precisa ser https://. http:// só é aceito com o canal em modo teste.'),

                    TextInput::make('webhook_segredo')
                        ->label('Segredo do webhook')
                        ->password()
                        ->revealable()
                        // O segredo não volta para a tela (fica oculto no model): em branco mantém o atual.
                        ->dehydrated(fn (?string $state): bool => filled($state))
                        ->helperText('Em branco mantém o segredo atual.'),
                ]),
        ]);
    }

    /**
     * D43: a URL do webhook precisa ser `https://`, exceto com o canal em
     * modo teste (a homologação pode usar `http`).
     */
    public static function regraWebhookHttps(bool $modoTeste): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($modoTeste): void {
            if (blank($value) || $modoTeste) {
                return;
            }

            if (! str_starts_with(mb_strtolower((string) $value), 'https://')) {
                $fail('A URL do webhook precisa começar com https://. http:// só é aceito com o canal em modo teste.');
            }
        };
    }

    /**
     * Validação no servidor da forma do canal: só forma fora do caixa e sem
     * envio automático de NFC-e (OpcoesPagamento::serveParaCanalDeApp). A
     * forma já vinculada que não cumpre continua visível no select, mas o
     * canal só salva depois de trocá-la.
     */
    public static function regraFormaDoCanal(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (blank($value)) {
                return;
            }

            $forma = OpcoesPagamento::find($value);

            if ($forma === null || ! $forma->serveParaCanalDeApp()) {
                $fail('A forma de pagamento do canal precisa ser "fora do caixa" e sem envio automático de NFC-e: a nota do pedido de app é do app.');
            }
        };
    }
}

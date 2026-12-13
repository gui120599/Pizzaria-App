<?php

namespace App\Services\Integracao;

use App\Enums\DirecaoMensagemEnum;
use App\Enums\StatusMensagemEnum;
use App\Models\CanalIntegracao;
use App\Models\IntegracaoMensagem;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Grava em integracao_mensagens o que os apps parceiros mandam para a API.
 * Quais requisições entram (D11) é decisão do RegistraMensagemIntegracao;
 * aqui só se monta e grava a linha.
 */
class RegistroMensagensService
{
    /** Acima disso (bytes) o corpo vira só um marcador {"truncado": true, "bytes": N}. */
    public const LIMITE_BYTES = 65536;

    /** Prefixo dos nomes das rotas da API de parceiros, tirado do `tipo`. */
    private const PREFIXO_ROTA = 'parceiros.v1.';

    /** Requisição recebida de um app (direção entrada), ligada ao pedido quando a requisição é de um. */
    public function entrada(Request $request, Response $response, ?CanalIntegracao $canal, ?int $pedidoId = null): IntegracaoMensagem
    {
        $httpStatus = $response->getStatusCode();

        // Sem canal autenticado, ou barrado pelo limite, o corpo enviado não é
        // confiável nem útil: grava só os metadados.
        $guardarCorpo = $canal !== null && $httpStatus !== Response::HTTP_TOO_MANY_REQUESTS;

        return IntegracaoMensagem::create([
            'canal_id' => $canal?->id,
            'pedido_id' => $pedidoId,
            'direcao' => DirecaoMensagemEnum::ENTRADA,
            'tipo' => $this->tipo($request, $canal),
            'metodo' => $request->method(),
            'rota' => Str::limit($request->path(), 255, ''),
            'payload' => $guardarCorpo ? $this->corpo((string) $request->getContent()) : null,
            'resposta' => $this->corpo((string) $response->getContent()),
            'status' => $httpStatus >= 400 ? StatusMensagemEnum::REJEITADO : StatusMensagemEnum::RECEBIDO,
            'http_status' => $httpStatus,
            'ip' => $request->ip(),
        ]);
    }

    /**
     * Valores possíveis do `tipo` das mensagens de entrada: os nomes das rotas
     * da API de parceiros sem o prefixo, mais `autenticacao.falhou`. Lidos das
     * rotas registradas (filtro da tela de mensagens), sem consultar a tabela.
     *
     * @return list<string>
     */
    public static function tiposDeEntrada(): array
    {
        $tipos = collect(Route::getRoutes()->getRoutes())
            ->map(fn (RouteDefinition $rota): ?string => $rota->getName())
            ->filter(fn (?string $nome): bool => $nome !== null && str_starts_with($nome, self::PREFIXO_ROTA))
            ->map(fn (string $nome): string => Str::after($nome, self::PREFIXO_ROTA))
            ->push('autenticacao.falhou')
            ->unique()
            ->sort()
            ->values()
            ->all();

        return $tipos;
    }

    /** Nome da rota sem o prefixo (ex.: `loja`); `autenticacao.falhou` quando não houve canal. */
    private function tipo(Request $request, ?CanalIntegracao $canal): string
    {
        if ($canal === null) {
            return 'autenticacao.falhou';
        }

        $nome = Str::after((string) $request->route()?->getName(), self::PREFIXO_ROTA);

        return Str::limit($nome !== '' ? $nome : 'desconhecido', 60, '');
    }

    /**
     * Corpo decodificado do JSON; texto que não é JSON fica em `bruto`. Acima
     * de LIMITE_BYTES guarda só o marcador com o tamanho. Também usado pelo
     * EnviadorDeWebhook para gravar a resposta do app (D33).
     *
     * @return array<array-key, mixed>|null
     */
    public function corpo(string $conteudo): ?array
    {
        if ($conteudo === '') {
            return null;
        }

        $bytes = strlen($conteudo);

        if ($bytes > self::LIMITE_BYTES) {
            return ['truncado' => true, 'bytes' => $bytes];
        }

        $json = json_decode($conteudo, true);

        if (is_array($json)) {
            return $json;
        }

        return json_last_error() === JSON_ERROR_NONE ? ['valor' => $json] : ['bruto' => mb_convert_encoding($conteudo, 'UTF-8', 'UTF-8')];
    }
}

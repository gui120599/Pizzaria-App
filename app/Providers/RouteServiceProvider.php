<?php

namespace App\Providers;

use App\Http\Controllers\MesaClienteController;
use App\Http\Middleware\AutenticaCanalIntegracao;
use App\Models\CanalIntegracao;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to your application's "home" route.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/dashboard';

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     */
    public function boot(): void
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // Página do QR da mesa: por celular identificado (ou IP + mesa, antes de
        // se identificar). O polling consome 4/min; sobra folga para os toques.
        RateLimiter::for('mesa-cliente', function (Request $request) {
            $token = $request->cookie(MesaClienteController::COOKIE);

            // O throttle roda antes do route model binding: aqui {mesa} ainda é o código do QR.
            return Limit::perMinute(60)->by($token ? 'mp:'.sha1($token) : 'ip:'.$request->ip().'|'.$request->route()?->originalParameter('mesa'));
        });

        // Identificação e pedido de abertura: por IP, contra cadastro em massa.
        RateLimiter::for('mesa-cliente-entrada', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));

        // Cupom do cardápio: tentativas por IP, contra adivinhação de códigos.
        RateLimiter::for('cardapio-cupom', fn (Request $request) => Limit::perMinute(10)->by('cupom:'.$request->ip()));

        // Prévia da sacola (promoção combo): chamada a cada mudança do carrinho.
        RateLimiter::for('cardapio-carrinho', fn (Request $request) => Limit::perMinute(120)->by('carrinho:'.$request->ip()));

        // Link rastreável do influenciador: por IP, contra inflar cliques.
        RateLimiter::for('referencia-influenciador', fn (Request $request) => Limit::perMinute(30)->by('ref:'.$request->ip()));

        // Busca do cliente pelo WhatsApp: devolve nome e endereço, então limita
        // quem tenta números em sequência. Logado (telas internas que usam a
        // mesma rota), o limite é por usuário e mais folgado.
        RateLimiter::for('cardapio-lookup-cliente', fn (Request $request) => $request->user()
            ? Limit::perMinute(120)->by('lookup-cliente:user:'.$request->user()->id)
            : [
                Limit::perMinute(10)->by('lookup-cliente:min:'.$request->ip()),
                Limit::perHour(60)->by('lookup-cliente:hora:'.$request->ip()),
            ]);

        // Checkout público: por IP, contra pedido em massa.
        RateLimiter::for('cardapio-checkout', fn (Request $request) => Limit::perMinute(20)->by('checkout:'.$request->ip()));

        // API de parceiros (apps de delivery): por canal, já autenticado pelo
        // parceiro.canal. Resposta no formato de erro do contrato.
        RateLimiter::for('parceiros', function (Request $request) {
            $canal = $request->attributes->get(AutenticaCanalIntegracao::ATRIBUTO);

            return Limit::perMinute((int) config('pizzaria.integracao.limite_por_minuto'))
                ->by($canal instanceof CanalIntegracao ? 'canal:'.$canal->id : 'ip:'.$request->ip())
                ->response(fn (Request $request, array $headers) => response()->json([
                    'erro' => 'limite_excedido',
                    'mensagem' => 'Limite de requisições por minuto excedido. Tente novamente em instantes.',
                ], 429, $headers));
        });

        $this->routes(function () {
            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));
        });
    }
}

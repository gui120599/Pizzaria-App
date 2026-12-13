<?php

use App\Http\Controllers\Api\Parceiros\CatalogoController;
use App\Http\Controllers\Api\Parceiros\DocumentacaoOpenApiController;
use App\Http\Controllers\Api\Parceiros\LojaController;
use App\Http\Controllers\Api\Parceiros\PedidosController;
use App\Http\Controllers\NfeWebhookController;
use App\Http\Controllers\StoneWebhookController;
use App\Http\Middleware\VerifyNfeIoSignature;
use App\Http\Middleware\VerifyStoneWebhookAuth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});

Route::post('/webhook/nfe-status', [NfeWebhookController::class, 'handle'])
    ->middleware(VerifyNfeIoSignature::class);

Route::post('/webhook/stone-connect', [StoneWebhookController::class, 'handle'])
    ->middleware(VerifyStoneWebhookAuth::class);

/*
| API dos apps de delivery parceiros (docs/planos/integracao-apps-delivery-fase1.md).
| Ordem: registro (vê inclusive 401 e 429) → token do canal → limite por canal.
| O throttle:api do grupo (60/min por IP) sai: o limite do contrato é por canal.
*/
Route::prefix('parceiros/v1')
    ->name('parceiros.v1.')
    ->middleware(['parceiro.registro', 'parceiro.canal', 'throttle:parceiros'])
    ->withoutMiddleware('throttle:api')
    ->group(function () {
        Route::get('/loja', LojaController::class)->name('loja');
        Route::get('/catalogo', [CatalogoController::class, 'index'])->name('catalogo');
        Route::get('/catalogo/versao', [CatalogoController::class, 'versao'])->name('catalogo.versao');
        Route::post('/pedidos', [PedidosController::class, 'store'])->name('pedidos.store');
        Route::get('/pedidos/{idExterno}', [PedidosController::class, 'show'])->name('pedidos.show');
        Route::post('/pedidos/{idExterno}/cancelamento', [PedidosController::class, 'cancelar'])->name('pedidos.cancelar');
    });

/*
| Contrato da API de parceiros em OpenAPI (D52 da Fase 4): público, sem token e
| sem registro de mensagem, para o parceiro ler antes de ter o canal. A página
| que o renderiza é a parceiros.api.docs (routes/web.php).
*/
Route::get('/parceiros/v1/openapi.yaml', DocumentacaoOpenApiController::class)->name('parceiros.openapi');

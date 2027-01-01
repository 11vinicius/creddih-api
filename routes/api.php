<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ClienteController;
use App\Http\Controllers\Api\EmprestimoController;
use App\Http\Controllers\Api\EmprestimoParcelaController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\GerenteController;
use App\Http\Controllers\Api\ClienteLinkController;
use App\Http\Controllers\Api\UserContactController;
use App\Http\Controllers\Api\UserPixKeyController;
use App\Http\Controllers\Api\LineController;
use App\Http\Controllers\Api\WhatsAppAutomacaoController;

use Illuminate\Support\Facades\Route;

Route::prefix('auth')->group(function () {

    // Rotas públicas
    Route::post('register', [AuthController::class, 'register']);
    Route::post('login', [AuthController::class, 'login'])
        ->middleware('throttle:10,1');

    // Rotas protegidas
    Route::middleware('auth:api')->group(function () {

        Route::get('me', [AuthController::class, 'me']);
        Route::post('refresh', [AuthController::class, 'refresh']);
        Route::post('logout', [AuthController::class, 'logout']);
        Route::get('me/completo', [AuthController::class, 'meCompleto']);
        Route::patch('me', [AuthController::class, 'updateMe']);

    });
});

// ======================================
// ROTAS PROTEGIDAS DO SISTEMA
// ======================================

Route::middleware('auth:api')->group(function () {

    Route::apiResource('clientes', ClienteController::class);
    Route::post('clientes/link-cadastro', [ClienteLinkController::class, 'gerar']);

    Route::apiResource('emprestimos', EmprestimoController::class);
    Route::patch('parcelas/{parcela}/baixar', [EmprestimoParcelaController::class, 'baixar']);
    Route::get('parcelas/pagamentos-do-dia', [EmprestimoParcelaController::class, 'pagamentosDoDia']);
    Route::apiResource('parcelas', EmprestimoParcelaController::class);
    Route::get('/dashboard', [DashboardController::class, 'index']);
    Route::apiResource('gerentes', GerenteController::class);
    Route::post('/emprestimos/{id}/reparcelar', [EmprestimoController::class, 'reparcelar']);
    Route::post(
        '/parcelas/{parcela}/baixar-com-desconto',
        [EmprestimoParcelaController::class, 'baixarComDesconto']
    );

    Route::get('parcelas', [EmprestimoParcelaController::class, 'index']);

    Route::apiResource('user-contacts', UserContactController::class)
        ->parameters(['user-contacts' => 'contact']);

    Route::apiResource('pix-keys', UserPixKeyController::class)
        ->parameters(['pix-keys' => 'pixKey']);

    Route::get('/lines', [LineController::class, 'index']);
    Route::post('/lines', [LineController::class, 'store']);
    Route::get('/lines/data', [LineController::class, 'listData']);
    Route::get('/lines/{line}', [LineController::class, 'show']);
    Route::post('/lines/{line}/connect', [LineController::class, 'connect']);
    Route::post('/lines/{line}/logout', [LineController::class, 'logout']);
    Route::get('/lines/{line}/status', [LineController::class, 'status']);
    Route::delete('/lines/{line}', [LineController::class, 'destroy']);

    Route::prefix('whatsapp/automacao')->group(function () {
        Route::post('/disparar', [WhatsAppAutomacaoController::class, 'disparar']);
        Route::get('/logs', [WhatsAppAutomacaoController::class, 'logs']);
        Route::get('/mensagens-enviadas', [WhatsAppAutomacaoController::class, 'mensagensEnviadas']);

    });
});

Route::middleware('throttle:30,1')->group(function () {
    Route::get('/cadastro-cliente/{token}', [ClienteLinkController::class, 'validar']);
    Route::post('/cadastro-cliente/{token}', [ClienteLinkController::class, 'cadastrarPublico']);
});
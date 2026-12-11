<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\ConfirmablePasswordController;
use App\Http\Controllers\Auth\DoisFatoresController;
use App\Http\Controllers\Auth\EmailVerificationNotificationController;
use App\Http\Controllers\Auth\EmailVerificationPromptController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\Auth\VerifyEmailController;
use App\Http\Controllers\DoisFatoresDoPerfilController;
use Illuminate\Support\Facades\Route;

// Sem cadastro aberto: os usuários nascem pelo `php artisan usuario:criar`,
// pela aba Usuários ou pelo primeiro master da plataforma. Cadastro público
// aqui seria porta destrancada para um sistema que emite documento fiscal em
// nome da empresa.
Route::middleware('guest')->group(function () {
    Route::get('login', [AuthenticatedSessionController::class, 'create'])
        ->name('login');

    Route::post('login', [AuthenticatedSessionController::class, 'store']);

    // A segunda etapa: quem acertou a senha ainda não está autenticado
    // (LoginPendente), por isso estas ficam com as de visitante.
    Route::get('login/codigo', [DoisFatoresController::class, 'codigo'])->name('login.codigo');
    Route::post('login/codigo', [DoisFatoresController::class, 'conferir']);
    Route::get('login/dois-fatores', [DoisFatoresController::class, 'configurar'])->name('login.dois-fatores');
    Route::post('login/dois-fatores', [DoisFatoresController::class, 'confirmar']);

    Route::get('forgot-password', [PasswordResetLinkController::class, 'create'])
        ->name('password.request');

    Route::post('forgot-password', [PasswordResetLinkController::class, 'store'])
        ->name('password.email');

    Route::get('reset-password/{token}', [NewPasswordController::class, 'create'])
        ->name('password.reset');

    Route::post('reset-password', [NewPasswordController::class, 'store'])
        ->name('password.store');
});

Route::middleware('auth')->group(function () {
    Route::get('verify-email', EmailVerificationPromptController::class)
        ->name('verification.notice');

    Route::get('verify-email/{id}/{hash}', VerifyEmailController::class)
        ->middleware(['signed', 'throttle:6,1'])
        ->name('verification.verify');

    Route::post('email/verification-notification', [EmailVerificationNotificationController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('verification.send');

    Route::get('confirm-password', [ConfirmablePasswordController::class, 'show'])
        ->name('password.confirm');

    Route::post('confirm-password', [ConfirmablePasswordController::class, 'store']);

    Route::put('password', [PasswordController::class, 'update'])->name('password.update');

    Route::post('logout', [AuthenticatedSessionController::class, 'destroy'])
        ->name('logout');

    // Os códigos de recuperação aparecem uma vez, logo depois de sair (sem
    // pedir a senha de novo: quem acabou de ligar o aplicativo entrou agora).
    Route::get('dois-fatores/codigos', [DoisFatoresDoPerfilController::class, 'codigos'])->name('dois-fatores.codigos');

    Route::middleware('password.confirm')->group(function () {
        Route::get('dois-fatores', [DoisFatoresDoPerfilController::class, 'index'])->name('dois-fatores.index');
        Route::post('dois-fatores/codigos', [DoisFatoresDoPerfilController::class, 'novosCodigos'])->name('dois-fatores.novos-codigos');
        Route::get('dois-fatores/trocar', [DoisFatoresDoPerfilController::class, 'trocar'])->name('dois-fatores.trocar');
        Route::post('dois-fatores/trocar', [DoisFatoresDoPerfilController::class, 'confirmarTroca']);
    });
});

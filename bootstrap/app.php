<?php

use App\Http\Middleware\BarraUsuarioDesativado;
use App\Http\Middleware\CabecalhosDeSeguranca;
use App\Http\Middleware\ExigeDoisFatores;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // A senha do certificado A1 vai como foi digitada: espaço nas pontas
        // faz parte dela, e aparado o .pfx não abriria.
        $middleware->trimStrings(except: ['senha_do_certificado']);

        $middleware->web(append: [BarraUsuarioDesativado::class, ExigeDoisFatores::class]);
        $middleware->append(CabecalhosDeSeguranca::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A senha do certificado A1 nunca volta para a sessão com o resto do
        // formulário depois de um erro de validação.
        $exceptions->dontFlash(['senha_do_certificado']);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();

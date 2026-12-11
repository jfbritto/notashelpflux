<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * O HSTS (11/12/2026): o navegador que já abriu o notas por HTTPS não volta
 * a tentar por HTTP durante um ano, nem num Wi-Fi que intercepte a primeira
 * requisição. Até então só o nginx mandava cabeçalhos de segurança
 * (X-Frame-Options e nosniff), e o HSTS não estava entre eles.
 *
 * Vai também em produção sem o HTTPS no pedido: o navegador ignora o
 * cabeçalho que chega por HTTP, e assim ele não depende do nginx passar o
 * HTTPS ao PHP.
 */
class CabecalhosDeSeguranca
{
    public function handle(Request $request, Closure $next): Response
    {
        $resposta = $next($request);

        if ($request->isSecure() || app()->isProduction()) {
            $resposta->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        return $resposta;
    }
}

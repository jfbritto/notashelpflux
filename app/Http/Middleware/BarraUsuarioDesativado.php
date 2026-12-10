<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Quem foi desativado sai na próxima tela, mesmo com a sessão aberta ou o
 * "lembrar de mim" ligado (10/12/2026). O login já recusa (LoginRequest);
 * isto cobre quem estava dentro na hora da desativação.
 */
class BarraUsuarioDesativado
{
    public const MENSAGEM = 'Este acesso está desativado. Fale com o administrador da plataforma.';

    public function handle(Request $request, Closure $next): Response
    {
        $usuario = $request->user();

        if ($usuario !== null && ! $usuario->estaAtivo()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->withErrors(['email' => self::MENSAGEM]);
        }

        return $next($request);
    }
}

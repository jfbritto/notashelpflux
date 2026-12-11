<?php

namespace App\Http\Middleware;

use App\Services\DoisFatores;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sessão aberta só vale com o código do aplicativo (11/12/2026). O login
 * grava na sessão a marca do segundo fator (DoisFatores::marca); sem ela, ou
 * com uma marca velha, a pessoa sai e entra de novo.
 *
 * Isto cobre três casos: as sessões e os "lembrar de mim" de antes do 2FA,
 * a sessão de outro aparelho depois de trocar o autenticador, e a de quem
 * teve a verificação zerada pelo master ou pelo comando.
 */
class ExigeDoisFatores
{
    public const MENSAGEM = 'A sessão terminou. Entre de novo com a senha e o código do aplicativo autenticador.';

    public function handle(Request $request, Closure $next): Response
    {
        $usuario = $request->user();

        if ($usuario !== null) {
            $marca = DoisFatores::marca($usuario);
            $daSessao = $request->session()->get(DoisFatores::CHAVE_DA_SESSAO);

            if ($marca === null || ! is_string($daSessao) || ! hash_equals($marca, $daSessao)) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                // Na tela que não pede login (o link assinado do DANFSe, o
                // próprio login) a pessoa segue como visitante.
                if (! $this->exigeLogin($request)) {
                    return $next($request);
                }

                return redirect()->route('login')->with('status', self::MENSAGEM);
            }
        }

        return $next($request);
    }

    private function exigeLogin(Request $request): bool
    {
        foreach ($request->route()?->gatherMiddleware() ?? [] as $middleware) {
            if ($middleware === 'auth' || (is_string($middleware) && str_starts_with($middleware, 'auth:'))) {
                return true;
            }
        }

        return false;
    }
}

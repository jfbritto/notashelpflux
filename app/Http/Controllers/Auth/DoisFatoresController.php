<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Acesso;
use App\Models\User;
use App\Services\DoisFatores;
use App\Support\LoginPendente;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * A segunda etapa do login (11/12/2026): o código do aplicativo, ou ligar o
 * aplicativo para quem ainda não ligou. Obrigatória para todos: qualquer
 * usuário, até o emissor, emite nota no nome da empresa.
 *
 * Ligar o aplicativo no primeiro login só pede a senha. É o mesmo que já
 * valia antes do 2FA, e acaba quando a pessoa liga.
 */
class DoisFatoresController extends Controller
{
    public function codigo(Request $request): View|RedirectResponse
    {
        $usuario = LoginPendente::usuario($request);

        return match (true) {
            $usuario === null => $this->deVoltaAoLogin(),
            LoginPendente::bloqueado($usuario) => $this->bloqueado($request, $usuario),
            ! $usuario->temDoisFatores() => redirect()->route('login.dois-fatores'),
            default => view('auth.dois-fatores-codigo'),
        };
    }

    public function conferir(Request $request): RedirectResponse
    {
        $usuario = LoginPendente::usuario($request);

        if ($usuario === null) {
            return $this->deVoltaAoLogin();
        }
        if (LoginPendente::bloqueado($usuario)) {
            return $this->bloqueado($request, $usuario);
        }
        if (! $usuario->temDoisFatores()) {
            return redirect()->route('login.dois-fatores');
        }

        $request->validate(['codigo' => ['required', 'string', 'max:20']], ['codigo.required' => 'Digite o código.']);

        if (! LoginPendente::tentar($usuario)) {
            return $this->bloqueado($request, $usuario);
        }

        $como = DoisFatores::conferir($usuario, (string) $request->input('codigo'));

        if ($como === null) {
            // Senha certa e código errado: alguém pode ter a senha. Fica no
            // histórico, que o perfil mostra.
            Acesso::registrar($usuario, $request, 'codigo_errado');

            return $this->errou($request, $usuario);
        }

        $usuario = $usuario->fresh();

        if ($como === 'aplicativo') {
            return $this->entrar($request, $usuario, 'entrou');
        }

        $restantes = count($usuario->dois_fatores_recuperacao ?? []);

        return $this->entrar($request, $usuario, 'entrou_com_recuperacao')->with('aviso_de_acesso',
            "Você entrou com um código de recuperação, que agora não vale mais (sobram {$restantes}). "
            .'Se perdeu o celular, troque o aparelho no seu perfil.');
    }

    public function configurar(Request $request): View|RedirectResponse
    {
        $usuario = LoginPendente::usuario($request);

        if ($usuario === null) {
            return $this->deVoltaAoLogin();
        }
        if ($usuario->temDoisFatores()) {
            return redirect()->route('login.codigo');
        }
        if (LoginPendente::bloqueado($usuario)) {
            return $this->bloqueado($request, $usuario);
        }

        $segredo = LoginPendente::segredoNovo($request, DoisFatores::novoSegredo(...));

        return view('auth.dois-fatores-configurar', [
            'qrCode' => DoisFatores::qrCode($usuario, $segredo),
            'segredo' => DoisFatores::segredoLegivel($segredo),
        ]);
    }

    public function confirmar(Request $request): RedirectResponse
    {
        $usuario = LoginPendente::usuario($request);

        if ($usuario === null) {
            return $this->deVoltaAoLogin();
        }
        if ($usuario->temDoisFatores()) {
            return redirect()->route('login.codigo');
        }
        if (LoginPendente::bloqueado($usuario)) {
            return $this->bloqueado($request, $usuario);
        }

        $request->validate(['codigo' => ['required', 'string', 'max:20']], ['codigo.required' => 'Digite o código.']);

        if (! LoginPendente::tentar($usuario)) {
            return $this->bloqueado($request, $usuario);
        }

        $segredo = LoginPendente::segredoNovo($request, DoisFatores::novoSegredo(...));
        $codigos = DoisFatores::ligar($usuario, $segredo, (string) $request->input('codigo'));

        if ($codigos === null) {
            return $this->errou($request, $usuario);
        }

        return $this->entrar($request, $usuario, 'ligou_dois_fatores', route('dois-fatores.codigos'))
            ->with(DoisFatores::CODIGOS_NA_SESSAO, DoisFatores::cifrarCodigos($codigos));
    }

    /**
     * Abre a sessão, sem "lembrar de mim": o cookie dele entraria depois
     * sem o código. A marca na sessão é o que o ExigeDoisFatores confere.
     */
    private function entrar(Request $request, User $usuario, string $evento, ?string $destino = null): RedirectResponse
    {
        LoginPendente::liberar($usuario);

        Auth::guard('web')->login($usuario);
        $request->session()->regenerate();
        LoginPendente::esquecer($request);
        $request->session()->put(DoisFatores::CHAVE_DA_SESSAO, DoisFatores::marca($usuario));

        Acesso::registrar($usuario, $request, $evento);

        return $destino !== null
            ? redirect()->to($destino)
            // Direto ao painel, e não ao /dashboard: o redirecionamento a mais
            // gastaria o aviso do código de recuperação no caminho.
            : redirect()->intended(route('painel', absolute: false));
    }

    /** A tentativa já foi contada (LoginPendente::tentar). */
    private function errou(Request $request, User $usuario): RedirectResponse
    {
        if (LoginPendente::bloqueado($usuario)) {
            return $this->bloqueado($request, $usuario);
        }

        return back()->withErrors(['codigo' => 'Esse código não confere. Confira o aplicativo e digite o código que aparece agora.']);
    }

    private function bloqueado(Request $request, User $usuario): RedirectResponse
    {
        LoginPendente::esquecer($request);

        return redirect()->route('login')->withErrors(['email' => LoginPendente::mensagemDeBloqueio($usuario)]);
    }

    private function deVoltaAoLogin(): RedirectResponse
    {
        return redirect()->route('login')->with('status', 'Entre de novo com o e-mail e a senha.');
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Acesso;
use App\Services\DoisFatores;
use App\Support\LoginPendente;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\View\View;

/**
 * O autenticador de quem já entrou (11/12/2026): ver os códigos de
 * recuperação uma vez, gerar outros e trocar de aparelho.
 *
 * Gerar e trocar pedem a senha confirmada e também o código atual (do
 * aplicativo ou um de recuperação), com o mesmo limite do login: a senha
 * confirmada vale 3 h na sessão, e uma sessão roubada nesse meio poderia
 * pôr o segundo fator no aparelho de outro (revisão de 11/12/2026).
 */
class DoisFatoresDoPerfilController extends Controller
{
    private const SEGREDO_NOVO = 'dois_fatores_novo_segredo';

    private const CODIGO_NOVO_ERRADO = 'Esse código não confere. Leia o QR code novo no aplicativo e digite o código que aparece agora.';

    private const CODIGO_ATUAL_ERRADO = 'Esse código não confere. Digite o código que o aplicativo atual mostra agora, ou um dos seus códigos de recuperação.';

    /** Os códigos que acabaram de sair, uma vez só. */
    public function codigos(Request $request): View|RedirectResponse
    {
        $codigos = DoisFatores::decifrarCodigos($request->session()->get(DoisFatores::CODIGOS_NA_SESSAO));

        if ($codigos === null) {
            return redirect()->route('dois-fatores.index');
        }

        return view('dois-fatores.codigos', ['codigos' => $codigos]);
    }

    public function index(Request $request): View
    {
        return view('dois-fatores.index', ['usuario' => $request->user()]);
    }

    public function novosCodigos(Request $request): RedirectResponse
    {
        if (($erro = $this->conferirCodigoAtual($request)) !== null) {
            return $erro;
        }

        $codigos = DoisFatores::trocarCodigos($request->user());

        return redirect()->route('dois-fatores.codigos')
            ->with(DoisFatores::CODIGOS_NA_SESSAO, DoisFatores::cifrarCodigos($codigos));
    }

    public function trocar(Request $request): View
    {
        $cifrado = $request->session()->get(self::SEGREDO_NOVO);
        $segredo = is_string($cifrado) ? Crypt::decryptString($cifrado) : DoisFatores::novoSegredo();
        $request->session()->put(self::SEGREDO_NOVO, Crypt::encryptString($segredo));

        return view('dois-fatores.trocar', [
            'qrCode' => DoisFatores::qrCode($request->user(), $segredo),
            'segredo' => DoisFatores::segredoLegivel($segredo),
        ]);
    }

    public function confirmarTroca(Request $request): RedirectResponse
    {
        $request->validate(['codigo' => ['required', 'string', 'max:20']], ['codigo.required' => 'Digite o código do aplicativo novo.']);

        $cifrado = $request->session()->get(self::SEGREDO_NOVO);
        if (! is_string($cifrado)) {
            return redirect()->route('dois-fatores.trocar');
        }
        $segredo = Crypt::decryptString($cifrado);

        // O código do aparelho novo primeiro: errar ele não gasta o código
        // atual (nem um de recuperação).
        if (DoisFatores::passoDoCodigo($segredo, (string) $request->input('codigo')) === null) {
            return back()->withErrors(['codigo' => self::CODIGO_NOVO_ERRADO]);
        }

        if (($erro = $this->conferirCodigoAtual($request)) !== null) {
            return $erro;
        }

        $usuario = $request->user();
        $codigos = DoisFatores::ligar($usuario, $segredo, (string) $request->input('codigo'), trocando: true);

        if ($codigos === null) {
            return back()->withErrors(['codigo' => self::CODIGO_NOVO_ERRADO]);
        }

        // A marca muda com o segredo: esta sessão segue, as dos outros
        // aparelhos saem na tela seguinte.
        $request->session()->forget(self::SEGREDO_NOVO);
        DoisFatores::marcarSessao($request, $usuario);
        Acesso::registrar($usuario, $request, 'trocou_aparelho');

        return redirect()->route('dois-fatores.codigos')
            ->with(DoisFatores::CODIGOS_NA_SESSAO, DoisFatores::cifrarCodigos($codigos));
    }

    /**
     * O código do aplicativo atual, ou um de recuperação, contado antes no
     * limite do login. Devolve a resposta de erro, ou null se confere.
     */
    private function conferirCodigoAtual(Request $request): ?RedirectResponse
    {
        $request->validate(['codigo_atual' => ['required', 'string', 'max:20']], [
            'codigo_atual.required' => 'Digite o código do aplicativo atual, ou um dos seus códigos de recuperação.',
        ]);

        $usuario = $request->user();

        if (! LoginPendente::tentar($usuario)) {
            return back()->withErrors(['codigo_atual' => LoginPendente::mensagemDeBloqueio($usuario)]);
        }

        if (DoisFatores::conferir($usuario, (string) $request->input('codigo_atual')) === null) {
            Acesso::registrar($usuario, $request, 'codigo_errado');

            return back()->withErrors(['codigo_atual' => LoginPendente::bloqueado($usuario)
                ? LoginPendente::mensagemDeBloqueio($usuario)
                : self::CODIGO_ATUAL_ERRADO]);
        }

        LoginPendente::liberar($usuario);
        // O conferir anda o último código do usuário; quem chamou segue com
        // ele como ficou no banco.
        $usuario->refresh();

        return null;
    }
}

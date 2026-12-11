<?php

namespace App\Http\Controllers;

use App\Models\Acesso;
use App\Services\DoisFatores;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\View\View;

/**
 * O autenticador de quem já entrou (11/12/2026): ver os códigos de
 * recuperação uma vez, gerar outros e trocar de aparelho. Tudo com a senha
 * confirmada: uma sessão esquecida aberta não leva a um segundo fator novo.
 */
class DoisFatoresDoPerfilController extends Controller
{
    private const SEGREDO_NOVO = 'dois_fatores_novo_segredo';

    /** Os códigos que acabaram de sair, uma vez só. */
    public function codigos(Request $request): View|RedirectResponse
    {
        $codigos = $request->session()->get('codigos_de_recuperacao');

        if (! is_array($codigos) || $codigos === []) {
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
        return redirect()->route('dois-fatores.codigos')
            ->with('codigos_de_recuperacao', DoisFatores::trocarCodigos($request->user()));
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
        $request->validate(['codigo' => ['required', 'string', 'max:20']], ['codigo.required' => 'Digite o código.']);

        $cifrado = $request->session()->get(self::SEGREDO_NOVO);
        if (! is_string($cifrado)) {
            return redirect()->route('dois-fatores.trocar');
        }

        $usuario = $request->user();
        $codigos = DoisFatores::ligar($usuario, Crypt::decryptString($cifrado), (string) $request->input('codigo'));

        if ($codigos === null) {
            return back()->withErrors(['codigo' => 'Esse código não confere. Leia o QR code novo no aplicativo e digite o código que aparece agora.']);
        }

        // A marca muda com o segredo: esta sessão segue, as dos outros
        // aparelhos saem na tela seguinte.
        $request->session()->forget(self::SEGREDO_NOVO);
        $request->session()->put(DoisFatores::CHAVE_DA_SESSAO, DoisFatores::marca($usuario));
        Acesso::registrar($usuario, $request, 'trocou_aparelho');

        return redirect()->route('dois-fatores.codigos')->with('codigos_de_recuperacao', $codigos);
    }
}

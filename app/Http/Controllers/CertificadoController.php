<?php

namespace App\Http\Controllers;

use App\Console\Commands\AvisarCertificadoCommand;
use App\Models\CertificadoA1;
use App\Models\User;
use App\Services\Emissor\Nacional\Certificado;
use App\Services\Emissor\Nacional\CertificadoIndisponivel;
use App\Services\Emissor\Nacional\CertificadoRecusado;
use App\Services\Emissor\Nacional\ConferenciaNaSefin;
use App\Services\Emissor\Nacional\SituacaoDoCertificado;
use App\Services\Emissor\Nacional\TrocarCertificado;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * A aba Certificado (09/12/2026): ver o A1 em uso, trocá-lo pela tela e
 * conferir com a Sefin. Antes, a troca de todo ano dependia de alguém no
 * servidor (docs/deploy.md). Só o admin, com a senha do login confirmada
 * (routes/web.php).
 */
class CertificadoController extends Controller
{
    public function index(Request $request): View
    {
        return view('certificado.index', [
            'situacao' => SituacaoDoCertificado::da($request->user()->empresa),
            'historico' => CertificadoA1::whereNotNull('substituido_em')->with('enviadoPor')->latest('id')->limit(10)->get(),
            'destinatarios' => User::where('papel', 'admin')->pluck('email'),
            'emailLigado' => ! in_array(config('mail.default'), ['log', 'array'], true),
            'diasDeAviso' => AvisarCertificadoCommand::DIAS_DE_AVISO,
        ]);
    }

    public function store(Request $request, TrocarCertificado $trocar): RedirectResponse
    {
        $request->validate([
            // Um A1 tem poucos KB; o teto barra arquivo errado antes do OpenSSL.
            'certificado' => ['required', 'file', 'extensions:pfx,p12', 'max:64'],
            'senha_do_certificado' => ['required', 'string', 'max:255'],
        ], [
            'certificado.required' => 'Escolha o arquivo do certificado (.pfx ou .p12).',
            'certificado.extensions' => 'O certificado A1 vem num arquivo .pfx ou .p12.',
            'certificado.max' => 'Esse arquivo é grande demais para um certificado A1.',
            'senha_do_certificado.required' => 'Informe a senha do certificado.',
        ]);

        try {
            $registro = $trocar->trocar(
                (string) file_get_contents($request->file('certificado')->getRealPath()),
                (string) $request->input('senha_do_certificado'),
                $request->user(),
            );
        } catch (CertificadoRecusado $e) {
            // Sem withInput: a senha não volta para a sessão.
            return back()->withErrors(['certificado' => $e->getMessage()]);
        }

        return redirect()->route('certificado.index')->with('sucesso',
            'Certificado trocado. O Portal Nacional já usa o novo, válido até '
            .$registro->valido_ate->setTimezone('America/Sao_Paulo')->format('d/m/Y').'.');
    }

    /** A mesma conferência da troca, com o certificado em uso. */
    public function conferir(Request $request): RedirectResponse
    {
        $empresa = $request->user()->empresa;

        try {
            $problema = ConferenciaNaSefin::conferir(Certificado::ativo($empresa), $empresa);
        } catch (CertificadoIndisponivel $e) {
            $problema = $e->getMessage();
        }

        return redirect()->route('certificado.index')->with(
            $problema ? 'erro' : 'sucesso',
            $problema ?? 'A Sefin aceitou o certificado em uso ('.config('fiscal.nacional.ambiente').').',
        );
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Nota;
use App\Services\Emissor\Nacional\DocumentosDaNota;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * O XML e o DANFSe de uma nota do Portal Nacional, pelo link assinado que
 * vai em `xml_url` e `pdf_url` (DocumentosDaNota). Sem login: quem tem o
 * link é quem recebeu a nota, como nos links da Notaas.
 *
 * A assinatura é a autorização, e não a empresa de quem abre: a nota é
 * achada sem o escopo de PertenceAEmpresa. Com ele, quem estivesse logado
 * noutra empresa e abrisse o link do cliente receberia 404.
 */
class DocumentoController extends Controller
{
    public function __invoke(string $nota, string $tipo): Response
    {
        $nota = Nota::withoutGlobalScope('empresa')->findOrFail($nota);
        abort_unless(isset(DocumentosDaNota::TIPOS[$tipo]) && DocumentosDaNota::existe($nota, $tipo), 404);

        $nome = 'nfse-'.($nota->numero ?: $nota->id).'.'.$tipo;

        return Storage::disk('local')->response(DocumentosDaNota::caminho($nota, $tipo), $nome, [
            'Content-Type' => DocumentosDaNota::TIPOS[$tipo],
            'Cache-Control' => 'private, max-age=3600',
            'X-Robots-Tag' => 'noindex',
        ], $tipo === 'pdf' ? 'inline' : 'attachment');
    }
}

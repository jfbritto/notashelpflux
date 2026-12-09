<?php

namespace App\Services\Emissor\Nacional;

use App\Models\Nota;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * O XML e o DANFSe das notas do Portal Nacional, guardados aqui.
 *
 * Na Notaas os links eram dela; no nacional não há quem guarde os arquivos
 * por nós. Ficam no disco privado e saem por uma rota assinada SEM validade
 * (notas.documento): os SaaS mandam o link do PDF por e-mail ao cliente, e
 * link que expira seria e-mail com link quebrado. A assinatura impede que
 * alguém chegue à nota de outro trocando o id na URL.
 */
final class DocumentosDaNota
{
    public const TIPOS = ['xml' => 'application/xml', 'pdf' => 'application/pdf'];

    public static function caminho(Nota $nota, string $tipo): string
    {
        return "nfse/{$nota->id}.{$tipo}";
    }

    /** Guarda o arquivo e devolve o link assinado para `xml_url` ou `pdf_url`. */
    public static function guardar(Nota $nota, string $tipo, string $conteudo): string
    {
        Storage::disk('local')->put(self::caminho($nota, $tipo), $conteudo);

        return self::link($nota, $tipo);
    }

    /**
     * Guarda sem link: o XML do evento de cancelamento é registro nosso, não
     * documento que alguém baixe.
     */
    public static function arquivar(Nota $nota, string $nome, string $conteudo): void
    {
        Storage::disk('local')->put("nfse/{$nota->id}.{$nome}", $conteudo);
    }

    public static function link(Nota $nota, string $tipo): string
    {
        return URL::signedRoute('notas.documento', ['nota' => $nota->id, 'tipo' => $tipo]);
    }

    public static function existe(Nota $nota, string $tipo): bool
    {
        return Storage::disk('local')->exists(self::caminho($nota, $tipo));
    }
}

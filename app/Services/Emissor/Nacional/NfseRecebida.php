<?php

namespace App\Services\Emissor\Nacional;

use App\Support\ChaveDeAcesso;
use DOMDocument;
use DOMXPath;

/**
 * O que importa da NFS-e que a Sefin devolve: a chave e o número.
 *
 * A chave é o Id do `infNFSe` sem o prefixo "NFS". O número do DANFSe é o
 * `nNFSe` (o "3" da nº 32 era a terceira nota daquele contribuinte no
 * ambiente nacional); se ele faltar, sai de dentro da chave
 * (ChaveDeAcesso), como na Notaas.
 */
final class NfseRecebida
{
    private function __construct(public readonly string $xml, public readonly ?string $chave, public readonly ?string $numero) {}

    public static function doXml(string $xml): ?self
    {
        $documento = new DOMDocument;
        if (! @$documento->loadXML($xml, LIBXML_NONET)) {
            return null;
        }

        $xpath = new DOMXPath($documento);
        $xpath->registerNamespace('n', DpsNacional::NAMESPACE);

        $id = (string) $xpath->evaluate('string(/n:NFSe/n:infNFSe/@Id)');
        // Com letras desde o 1.02 (ChaveDeAcesso).
        $chave = preg_match('/^NFS([0-9A-Z]{50})$/', $id, $partes) ? $partes[1] : null;
        $numero = ltrim((string) $xpath->evaluate('string(/n:NFSe/n:infNFSe/n:nNFSe)'), '0');

        return new self($xml, $chave, $numero !== '' ? $numero : ChaveDeAcesso::numero($chave));
    }
}

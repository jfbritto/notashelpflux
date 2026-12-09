<?php

namespace App\Services\Emissor\Nacional;

use DOMDocument;
use DOMElement;

/**
 * Assinatura XMLDSig envelopada, no formato que a Sefin Nacional aceita.
 *
 * Copiado da assinatura da NFS-e real nº 32 (11/08/2026), que a Sefin
 * processou: C14N inclusiva (REC-xml-c14n-20010315), RSA-SHA256, digest
 * SHA-256, referência ao Id do elemento assinado e o certificado em
 * KeyInfo/X509Data. A `Signature` entra como a última filha da raiz, irmã do
 * elemento assinado, e SEM prefixo de namespace: prefixo faz a Sefin recusar
 * a mensagem inteira (E1228).
 */
final class AssinaturaXml
{
    public const DSIG = 'http://www.w3.org/2000/09/xmldsig#';

    private const C14N = 'http://www.w3.org/TR/2001/REC-xml-c14n-20010315';

    /** @param  string  $elemento  a tag do elemento com o Id (infDPS, infPedReg) */
    public static function assinar(string $xml, string $elemento, Certificado $certificado): string
    {
        $documento = new DOMDocument('1.0', 'UTF-8');
        $documento->preserveWhiteSpace = false;
        $documento->loadXML($xml, LIBXML_NONET);

        $alvo = $documento->getElementsByTagName($elemento)->item(0);

        if (! $alvo instanceof DOMElement || $alvo->getAttribute('Id') === '') {
            throw new \InvalidArgumentException("O XML não tem o elemento {$elemento} com Id para assinar.");
        }

        $digest = base64_encode(hash('sha256', $alvo->C14N(false, false), true));

        $assinatura = $documento->createElementNS(self::DSIG, 'Signature');
        $documento->documentElement->appendChild($assinatura);

        $info = self::filho($assinatura, 'SignedInfo');
        self::filho($info, 'CanonicalizationMethod')->setAttribute('Algorithm', self::C14N);
        self::filho($info, 'SignatureMethod')->setAttribute('Algorithm', 'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256');
        $referencia = self::filho($info, 'Reference');
        $referencia->setAttribute('URI', '#'.$alvo->getAttribute('Id'));
        $transformacoes = self::filho($referencia, 'Transforms');
        self::filho($transformacoes, 'Transform')->setAttribute('Algorithm', self::DSIG.'enveloped-signature');
        self::filho($transformacoes, 'Transform')->setAttribute('Algorithm', self::C14N);
        self::filho($referencia, 'DigestMethod')->setAttribute('Algorithm', 'http://www.w3.org/2001/04/xmlenc#sha256');
        self::filho($referencia, 'DigestValue', $digest);

        // O SignedInfo é canonicalizado já dentro da Signature, que lhe dá o
        // namespace: é assim que quem confere a assinatura o reconstrói.
        self::filho($assinatura, 'SignatureValue', base64_encode($certificado->assinar($info->C14N(false, false))));
        self::filho(self::filho(self::filho($assinatura, 'KeyInfo'), 'X509Data'), 'X509Certificate', $certificado->base64());

        return $documento->saveXML();
    }

    private static function filho(DOMElement $pai, string $nome, ?string $texto = null): DOMElement
    {
        $filho = $pai->ownerDocument->createElementNS(self::DSIG, $nome);

        if ($texto !== null) {
            $filho->appendChild($pai->ownerDocument->createTextNode($texto));
        }

        $pai->appendChild($filho);

        return $filho;
    }
}

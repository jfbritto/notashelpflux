<?php

namespace App\Services\Emissor\Nacional;

use DOMDocument;

/**
 * Valida um XML contra o esquema oficial do leiaute da DPS
 * (DpsNacional::VERSAO), copiado sem mudança em resources/nacional/xsd.
 *
 * Usado pelos testes e pelo `nacional:testar`, e não antes de cada envio:
 * a Sefin valida pelo mesmo esquema e responde com o erro, e um remendo
 * nosso que divergisse do dela não pode travar a emissão.
 */
final class EsquemaNacional
{
    public const DPS = 'DPS_v'.DpsNacional::VERSAO.'.xsd';

    public const PEDIDO_DE_EVENTO = 'pedRegEvento_v'.DpsNacional::VERSAO.'.xsd';

    /** @return list<string> os erros, vazio quando o XML é válido */
    public static function erros(string $xml, string $esquema): array
    {
        $antes = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $documento = new DOMDocument;

            if ($documento->loadXML($xml, LIBXML_NONET)) {
                $documento->schemaValidate(resource_path('nacional/xsd/'.DpsNacional::VERSAO."/{$esquema}"), LIBXML_NONET);
            }

            return array_values(array_map(fn ($erro) => "linha {$erro->line}: ".trim($erro->message), libxml_get_errors()));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($antes);
        }
    }
}

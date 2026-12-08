<?php

namespace App\Support;

/**
 * A chave de acesso da NFS-e nacional, 50 posições:
 *
 *   município (7) · ambiente (1) · tipo de inscrição (1) · inscrição (14)
 *   · NÚMERO DA NFS-e (13) · ano e mês (4) · código numérico (9) · DV (1)
 *
 * O "Número da NFS-e" que o DANFSe mostra (69, por exemplo) está nas
 * posições 24 a 36, com zeros à esquerda. Conferido em DANFSe reais de
 * dezembro de 2026. A inscrição aceita letras por causa do CNPJ
 * alfanumérico (IN RFB 2.229/2024).
 */
final class ChaveDeAcesso
{
    private const NACIONAL = '/^\d{9}[0-9A-Z]{14}(\d{13})\d{14}$/';

    /** O número da nota sem os zeros, ou null se não for uma chave nacional. */
    public static function numero(?string $chave): ?string
    {
        if ($chave === null || ! preg_match(self::NACIONAL, $chave, $partes)) {
            return null;
        }

        return ltrim($partes[1], '0') ?: null;
    }
}

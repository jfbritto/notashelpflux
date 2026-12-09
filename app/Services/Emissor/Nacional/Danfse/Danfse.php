<?php

namespace App\Services\Emissor\Nacional\Danfse;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

/**
 * O DANFSe gerado aqui, a partir do XML da NFS-e.
 *
 * Desde a NT 008 v1.02 (03/08/2026) a API de DANFSe do ADN está suspensa e
 * quem emite gera o próprio documento auxiliar. A Notaas gera o dela com
 * o pacote danfse-viewer dela (MIT); este é o mesmo DANFSe, com os mesmos
 * campos e regras (DadosDoDanfse) e o mesmo desenho (DesenhoDoDanfse), para
 * a nota que sai pelo Portal Nacional ficar igual à que sai pela Notaas.
 */
final class Danfse
{
    public const CANCELADA = 'cancelada';

    public const SUBSTITUIDA = 'substituida';

    private const CONSULTA_PUBLICA = 'https://www.nfse.gov.br/ConsultaPublica/?tpc=1&chave=';

    /**
     * @param  array<string, array{0: string, 1: string}>  $municipios  código IBGE => [nome, UF]
     *                                                                  dos municípios que não estão na tabela do IBGE (o
     *                                                                  do tomador, como a Notaas recebe na emissão)
     * @param  string|null  $situacao  cancelada ou substituida, para a marca d'água
     */
    public static function gerar(string $xml, array $municipios = [], ?string $situacao = null): string
    {
        $dados = DadosDoDanfse::doXml($xml, $municipios);

        $marca = match ($situacao) {
            self::CANCELADA => 'CANCELADA',
            self::SUBSTITUIDA => 'SUBSTITUÍDA',
            default => null,
        };

        return (new DesenhoDoDanfse($dados, self::qr($dados['chaveAcesso']), $marca))->pdf();
    }

    /**
     * O QR da consulta pública, módulo a módulo, igual ao da Notaas: nível M,
     * o endereço em bytes e a chave em dígitos (versão 5 com a chave de 50
     * dígitos). A chave do leiaute 1.02 pode ter letras, e aí vai como
     * alfanumérica.
     *
     * @return list<list<bool>>
     */
    public static function qr(string $chave): array
    {
        $codigo = new QRCode(new QROptions(['eccLevel' => EccLevel::M, 'addQuietzone' => false]));
        $codigo->addByteSegment(self::CONSULTA_PUBLICA);
        ctype_digit($chave) ? $codigo->addNumericSegment($chave) : $codigo->addAlphaNumSegment($chave);

        $matriz = $codigo->getQRMatrix();
        $tamanho = $matriz->getSize();
        $linhas = [];
        for ($y = 0; $y < $tamanho; $y++) {
            $linha = [];
            for ($x = 0; $x < $tamanho; $x++) {
                $linha[] = $matriz->check($x, $y);
            }
            $linhas[] = $linha;
        }

        return $linhas;
    }
}

<?php

namespace App\Services\Emissor\Nacional;

use App\Models\Empresa;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DOMDocument;
use DOMElement;

/**
 * O pedido de registro do evento 101101 (cancelamento pelo emitente), no
 * leiaute da nota (1.02, ou o 1.01 da reserva), ainda sem assinatura.
 *
 * O id é "PRE" + chave de acesso (50) + código do evento (6), e o motivo
 * tem de 15 a 255 caracteres (TSMotivo). O código do motivo vai 9
 * ("Outros"), com o texto que quem cancelou escreveu: escolher "erro na
 * emissão" ou "serviço não prestado" por ele seria afirmar um fato fiscal
 * que ninguém afirmou.
 */
final class PedidoDeCancelamento
{
    public const EVENTO = '101101';

    public const MOTIVO_OUTROS = '9';

    public const MOTIVO_MINIMO = 15;

    /** O autor do evento é a empresa emitente da nota. */
    public function montar(Empresa $empresa, string $chave, string $motivo, int $ambiente, CarbonInterface $agora, string $versao = DpsNacional::VERSAO): string
    {
        $documento = new DOMDocument('1.0', 'UTF-8');
        $pedido = $documento->createElementNS(DpsNacional::NAMESPACE, 'pedRegEvento');
        $pedido->setAttribute('versao', $versao);
        $documento->appendChild($pedido);

        $inf = $this->filho($pedido, 'infPedReg');
        $inf->setAttribute('Id', 'PRE'.$chave.self::EVENTO);
        $this->filho($inf, 'tpAmb', (string) $ambiente);
        $this->filho($inf, 'verAplic', DpsNacional::APLICATIVO);
        // Um minuto antes, pelo mesmo motivo do dhEmi da DPS (relógio).
        $this->filho($inf, 'dhEvento', CarbonImmutable::instance($agora)->setTimezone(DpsNacional::FUSO)->subMinute()->format('Y-m-d\TH:i:sP'));
        $this->filho($inf, 'CNPJAutor', $empresa->cnpj);
        $this->filho($inf, 'chNFSe', $chave);

        $evento = $this->filho($inf, 'e'.self::EVENTO);
        $this->filho($evento, 'xDesc', 'Cancelamento de NFS-e');
        $this->filho($evento, 'cMotivo', self::MOTIVO_OUTROS);
        $this->filho($evento, 'xMotivo', mb_substr(trim($motivo), 0, 255));

        return $documento->saveXML();
    }

    private function filho(DOMElement $pai, string $nome, ?string $texto = null): DOMElement
    {
        $filho = $pai->ownerDocument->createElementNS(DpsNacional::NAMESPACE, $nome);

        if ($texto !== null) {
            $filho->appendChild($pai->ownerDocument->createTextNode($texto));
        }

        $pai->appendChild($filho);

        return $filho;
    }
}

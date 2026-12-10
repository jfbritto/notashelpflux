<?php

namespace App\Services\Emissor\Nacional;

use App\Support\EmpresaAtual;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Str;

/**
 * O certificado aceito pela Sefin, conferido sem emitir nada.
 *
 * Pergunta por uma DPS que não existe (`GET /dps/{id}`, a mesma consulta do
 * reenvio; a resposta esperada é 404). Toda chamada à Sefin passa pelo TLS
 * mútuo: qualquer resposta da aplicação quer dizer que o certificado foi
 * aceito na conexão.
 * 401 e 403 são recusa do certificado. Sem resposta não se sabe, e a troca
 * não acontece: o certificado que está em uso continua.
 *
 * É a diferença entre descobrir na troca, com o antigo ainda valendo, e na
 * primeira nota do dia seguinte.
 */
final class ConferenciaNaSefin
{
    /** Uma DPS que não existe: o último número da série. */
    private const NUMERO = 999999999999999;

    /** @return string|null o problema; nulo quando a Sefin aceitou */
    public static function conferir(Certificado $certificado): ?string
    {
        $sefin = new SefinNacional($certificado, (string) config('fiscal.nacional.ambiente'));

        try {
            $resposta = $sefin->consultarDps(DpsNacional::id(EmpresaAtual::ouPrincipal(), (string) config('fiscal.nacional.serie'), self::NUMERO));
        } catch (ConnectionException $e) {
            return 'Sem resposta da Sefin, ou conexão recusada: '.Str::limit($e->getMessage(), 200);
        }

        return match (true) {
            in_array($resposta->status(), [401, 403, 495, 496], true) => "A Sefin recusou o certificado (HTTP {$resposta->status()}).",
            $resposta->serverError() => "A Sefin respondeu com erro (HTTP {$resposta->status()}). Tente de novo em alguns minutos.",
            default => null,
        };
    }
}

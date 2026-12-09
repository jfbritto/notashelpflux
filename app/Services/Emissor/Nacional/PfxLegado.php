<?php

namespace App\Services\Emissor\Nacional;

/**
 * O .pfx cifrado com algoritmo antigo (RC2-40), lido pela linha de comando.
 *
 * O OpenSSL 3 do PHP recusa esse formato ("unsupported"), e muita autoridade
 * certificadora ICP-Brasil ainda entrega o A1 assim. O `openssl pkcs12
 * -legacy` lê: o Ubuntu 22.04 traz o provedor legado no libssl3. Sem isso,
 * quem troca o certificado pela tela teria de reexportá-lo num terminal.
 *
 * A senha vai por um descritor próprio (`-passin fd:3`), nem na linha de
 * comando (que o `ps` mostra) nem no ambiente. O .pfx entra pela entrada
 * padrão, e a chave sai pela saída padrão direto para a memória: nada vai
 * para o disco.
 */
final class PfxLegado
{
    /**
     * @return array{cert: string, pkey: string, extracerts: list<string>}|null no formato de openssl_pkcs12_read
     */
    public static function ler(string $pfx, string $senha): ?array
    {
        if (! function_exists('proc_open')) {
            return null;
        }

        $comando = [(string) config('fiscal.nacional.openssl', 'openssl'), 'pkcs12', '-legacy', '-nodes', '-passin', 'fd:3'];
        $processo = @proc_open($comando, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'], 3 => ['pipe', 'r']], $canos);

        if (! is_resource($processo)) {
            return null;
        }

        fwrite($canos[3], $senha."\n");
        fclose($canos[3]);
        fwrite($canos[0], $pfx);
        fclose($canos[0]);
        $pem = (string) stream_get_contents($canos[1]);
        fclose($canos[1]);
        stream_get_contents($canos[2]);
        fclose($canos[2]);

        if (proc_close($processo) !== 0) {
            return null;
        }

        return self::partes($pem);
    }

    /** @return array{cert: string, pkey: string, extracerts: list<string>}|null */
    private static function partes(string $pem): ?array
    {
        preg_match('/-----BEGIN (?:RSA |EC )?PRIVATE KEY-----.+?-----END (?:RSA |EC )?PRIVATE KEY-----/s', $pem, $chave);
        preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $pem, $certificados);

        $privada = isset($chave[0]) ? openssl_pkey_get_private($chave[0]) : false;
        if ($privada === false) {
            return null;
        }

        // O do titular é o que fecha com a chave; os outros são a cadeia.
        $doTitular = null;
        $cadeia = [];
        foreach ($certificados[0] as $certificado) {
            if ($doTitular === null && openssl_x509_check_private_key($certificado, $privada)) {
                $doTitular = $certificado;
            } else {
                $cadeia[] = $certificado."\n";
            }
        }

        return $doTitular === null ? null : ['cert' => $doTitular."\n", 'pkey' => $chave[0]."\n", 'extracerts' => $cadeia];
    }
}

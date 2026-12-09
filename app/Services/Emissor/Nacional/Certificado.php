<?php

namespace App\Services\Emissor\Nacional;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * O certificado A1 da HelpFlux (ICP-Brasil, e-CNPJ), lido do .pfx.
 *
 * Assina a DPS e o pedido de cancelamento e autentica a conexão com a Sefin
 * (TLS mútuo). A chave privada não sai deste objeto, a não ser no arquivo
 * temporário que a conexão TLS exige, cifrado com uma senha descartável
 * (comoArquivosPem): a senha do .pfx nunca vai para o disco.
 */
final class Certificado
{
    /**
     * @param  array<string, mixed>  $dados  openssl_x509_parse
     * @param  list<string>  $cadeia  as autoridades intermediárias do .pfx, em PEM
     */
    private function __construct(
        private readonly \OpenSSLCertificate $certificado,
        private readonly \OpenSSLAsymmetricKey $chave,
        private readonly array $dados,
        private readonly array $cadeia = [],
    ) {}

    /** O do .env (NACIONAL_CERTIFICADO e NACIONAL_CERTIFICADO_SENHA). */
    public static function doConfig(): self
    {
        $arquivo = (string) config('fiscal.nacional.certificado');

        if ($arquivo === '') {
            throw new CertificadoIndisponivel('Certificado A1 não configurado (NACIONAL_CERTIFICADO).');
        }

        if (! is_file($arquivo) || ! is_readable($arquivo)) {
            throw new CertificadoIndisponivel('O arquivo do certificado A1 não existe ou não pode ser lido pelo usuário do app.');
        }

        return self::doPfx((string) file_get_contents($arquivo), (string) config('fiscal.nacional.certificado_senha'));
    }

    public static function doPfx(string $pfx, string $senha): self
    {
        if (! openssl_pkcs12_read($pfx, $partes, $senha)) {
            // O texto do OpenSSL não traz a senha. "unsupported" é o .pfx
            // cifrado com algoritmo antigo (RC2), que o OpenSSL 3 só lê com o
            // provedor legado: reexporte com `openssl pkcs12 -legacy`.
            $erros = [];
            while ($erro = openssl_error_string()) {
                $erros[] = $erro;
            }

            throw new CertificadoIndisponivel(
                'Não foi possível abrir o certificado A1: senha errada ou .pfx em formato antigo. '
                .Str::limit(implode(' ', $erros), 300)
            );
        }

        $certificado = openssl_x509_read($partes['cert']);
        $chave = openssl_pkey_get_private($partes['pkey']);

        if ($certificado === false || $chave === false || ! openssl_x509_check_private_key($certificado, $chave)) {
            throw new CertificadoIndisponivel('O .pfx não traz um certificado com a chave privada correspondente.');
        }

        return new self($certificado, $chave, openssl_x509_parse($certificado) ?: [], array_values($partes['extracerts'] ?? []));
    }

    /**
     * O CNPJ do titular. No e-CNPJ da ICP-Brasil ele vem no fim do nome
     * comum, depois de dois-pontos ("HELPFLUX SOLUCOES ...:58063432000121").
     */
    public function cnpj(): ?string
    {
        $nome = (string) ($this->dados['subject']['CN'] ?? '');

        return preg_match('/:([0-9A-Z]{12}\d{2})$/', $nome, $partes) ? $partes[1] : null;
    }

    public function titular(): string
    {
        return (string) ($this->dados['subject']['CN'] ?? '');
    }

    public function validoAte(): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestamp((int) ($this->dados['validTo_time_t'] ?? 0));
    }

    public function vencido(): bool
    {
        return $this->validoAte()->isPast();
    }

    /** O certificado em DER e base64, para o X509Certificate da assinatura. */
    public function base64(): string
    {
        openssl_x509_export($this->certificado, $pem);

        return preg_replace('/-----[A-Z ]+-----|\s+/', '', $pem);
    }

    /** RSA com SHA-256, como a assinatura da NFS-e real nº 32. */
    public function assinar(string $dados): string
    {
        if (! openssl_sign($dados, $assinatura, $this->chave, OPENSSL_ALGO_SHA256)) {
            throw new CertificadoIndisponivel('O OpenSSL não conseguiu assinar com o certificado A1.');
        }

        return $assinatura;
    }

    /**
     * O certificado e a chave em dois arquivos PEM temporários, para o TLS
     * mútuo: o curl só lê certificado de arquivo. A chave sai cifrada com uma
     * senha sorteada, e quem chama apaga os arquivos (apagarArquivos).
     *
     * @return array{certificado: string, chave: string, senha: string}
     */
    public function comoArquivosPem(): array
    {
        $senha = Str::random(40);
        openssl_x509_export($this->certificado, $certificadoPem);
        openssl_pkey_export($this->chave, $chavePem, $senha);

        // O certificado e, logo depois, as intermediárias que vieram no .pfx:
        // o servidor que não as conhece recusaria só o certificado.
        $certificadoPem = rtrim($certificadoPem)."\n".implode('', array_map(fn ($pem) => rtrim($pem)."\n", $this->cadeia));

        $arquivos = ['certificado' => $this->temporario($certificadoPem), 'chave' => $this->temporario($chavePem)];

        return $arquivos + ['senha' => $senha];
    }

    /** @param  array{certificado: string, chave: string, senha: string}  $arquivos */
    public static function apagarArquivos(array $arquivos): void
    {
        foreach (['certificado', 'chave'] as $qual) {
            if (is_file($arquivos[$qual])) {
                @unlink($arquivos[$qual]);
            }
        }
    }

    private function temporario(string $conteudo): string
    {
        $arquivo = tempnam(sys_get_temp_dir(), 'nfse-');
        chmod($arquivo, 0600);
        file_put_contents($arquivo, $conteudo);

        return $arquivo;
    }
}

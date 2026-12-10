<?php

namespace App\Services\Emissor\Nacional;

use App\Models\CertificadoA1;
use App\Models\Empresa;
use App\Support\EmpresaAtual;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\QueryException;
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
    /** O enviado pela tela, quando é ele o em uso; nulo para o do .env. */
    private ?CertificadoA1 $registro = null;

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

    /**
     * O certificado em uso: o enviado pela tela do admin (CertificadoA1,
     * desde 09/12/2026) ou, sem ele, o arquivo do .env. Com o da tela, o do
     * .env não é mais lido.
     */
    public static function ativo(): self
    {
        $registro = self::registroEmUso();

        if ($registro === null) {
            if (! self::daHelpflux()) {
                throw new CertificadoIndisponivel('Esta empresa ainda não tem certificado A1: envie o dela na aba Certificado.');
            }

            return self::doConfig();
        }

        try {
            $pfx = base64_decode((string) $registro->pfx, true);
            $senha = (string) $registro->senha;
        } catch (DecryptException) {
            throw new CertificadoIndisponivel('O certificado guardado não pôde ser decifrado: a APP_KEY do servidor mudou. Envie o certificado de novo na aba Certificado.');
        }

        $certificado = self::doPfx((string) $pfx, $senha);
        $certificado->registro = $registro;

        return $certificado;
    }

    /** Há certificado para o Portal Nacional, da tela ou do .env (sem abrir o arquivo). */
    public static function configurado(): bool
    {
        return self::registroEmUso() !== null || (self::daHelpflux() && filled(config('fiscal.nacional.certificado')));
    }

    /** O enviado pela tela que está em uso, se houver. */
    public static function registroEmUso(): ?CertificadoA1
    {
        try {
            // O da empresa atual, dito aqui e não deixado ao escopo: sem
            // empresa atual (comando, fila) o escopo não filtraria, e até a
            // fase 2 do multiempresa o certificado sem dono é o da HelpFlux.
            return CertificadoA1::withoutGlobalScope('empresa')->emUso()
                ->where('empresa_id', EmpresaAtual::id() ?? Empresa::PRINCIPAL)
                ->latest('id')->first();
        } catch (QueryException) {
            // Sem banco, ou antes da migração: o nacional:testar roda assim
            // num Mac (PR #24). Aí vale o do .env.
            return null;
        }
    }

    /**
     * O arquivo do .env é o certificado da HelpFlux, e de mais ninguém: só
     * ela cai nele quando não há um enviado pela tela.
     */
    private static function daHelpflux(): bool
    {
        return (EmpresaAtual::id() ?? Empresa::PRINCIPAL) === Empresa::PRINCIPAL;
    }

    /** O registro da tela, quando ele é a origem deste certificado. */
    public function registro(): ?CertificadoA1
    {
        return $this->registro;
    }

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
            // cifrado com algoritmo antigo (RC2), que o OpenSSL 3 do PHP não
            // lê, e muita autoridade certificadora ainda entrega assim. A
            // linha de comando lê com -legacy (PfxLegado). Senha errada dá
            // "mac verify failure" e não chega lá.
            $erros = [];
            while ($erro = openssl_error_string()) {
                $erros[] = $erro;
            }
            $erros = implode(' ', $erros);

            $partes = str_contains($erros, 'unsupported') ? PfxLegado::ler($pfx, $senha) : null;

            if ($partes === null) {
                throw new CertificadoIndisponivel(
                    str_contains($erros, 'mac verify failure')
                        ? 'Não foi possível abrir o certificado A1: a senha não confere.'
                        : 'Não foi possível abrir o certificado A1: senha errada ou .pfx em formato que o servidor não lê. '.Str::limit($erros, 300)
                );
            }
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

    public function validoDesde(): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestamp((int) ($this->dados['validFrom_time_t'] ?? 0));
    }

    /** A autoridade certificadora que emitiu (o nome comum dela). */
    public function emitidoPor(): ?string
    {
        return isset($this->dados['issuer']['CN']) ? (string) $this->dados['issuer']['CN'] : null;
    }

    /** SHA-256 do certificado, em hexadecimal: o que separa um do outro. */
    public function impressaoDigital(): string
    {
        return (string) openssl_x509_fingerprint($this->certificado, 'sha256');
    }

    /** Dias inteiros até vencer; negativo depois do vencimento. */
    public function diasParaVencer(): int
    {
        return (int) floor(now()->diffInDays($this->validoAte(), false));
    }

    /**
     * O .pfx de novo, com a mesma senha, no formato atual (AES-256): é o que
     * se guarda. O .pfx antigo enviado pela tela passa a ser lido sem a
     * linha de comando.
     */
    public function comoPfx(string $senha): string
    {
        if (! openssl_pkcs12_export($this->certificado, $pfx, $this->chave, $senha, ['extracerts' => $this->cadeia])) {
            throw new CertificadoIndisponivel('O OpenSSL não conseguiu regravar o certificado A1.');
        }

        return $pfx;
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

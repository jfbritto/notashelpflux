<?php

namespace Tests\Feature\Nacional;

use App\Services\Emissor\Nacional\Certificado;
use App\Services\Emissor\Nacional\CertificadoIndisponivel;
use Tests\TestCase;

/**
 * O certificado A1 lido do .pfx, e os arquivos temporários do TLS mútuo.
 */
class CertificadoTest extends TestCase
{
    public function test_le_cnpj_titular_e_validade_do_e_cnpj(): void
    {
        [$pfx] = $this->pfxComCadeia('58063432000121');

        $certificado = Certificado::doPfx($pfx, 'x');

        $this->assertSame('58063432000121', $certificado->cnpj());
        $this->assertSame('EMPRESA DE TESTE VELUNORA LTDA:58063432000121', $certificado->titular());
        $this->assertFalse($certificado->vencido());
        $this->assertTrue($certificado->validoAte()->isAfter(now()->addDays(29)));
    }

    public function test_senha_errada_nao_vaza_no_erro(): void
    {
        [$pfx] = $this->pfxComCadeia('58063432000121');

        try {
            Certificado::doPfx($pfx, 'senha-errada-123');
            $this->fail('Abriu com a senha errada.');
        } catch (CertificadoIndisponivel $e) {
            $this->assertStringContainsString('a senha não confere', $e->getMessage());
            $this->assertStringNotContainsString('senha-errada-123', $e->getMessage());
        }
    }

    /**
     * O certificado vai com as intermediárias do .pfx, e a chave sai cifrada
     * com uma senha descartável, em arquivos só do dono e apagados depois.
     */
    public function test_os_arquivos_do_tls_levam_a_cadeia_e_a_chave_cifrada(): void
    {
        [$pfx, $intermediaria] = $this->pfxComCadeia('58063432000121');

        $arquivos = Certificado::doPfx($pfx, 'x')->comoArquivosPem();

        try {
            $certificados = file_get_contents($arquivos['certificado']);
            $this->assertSame(2, substr_count($certificados, '-----BEGIN CERTIFICATE-----'));
            $this->assertStringContainsString(preg_replace('/\s+/', '', explode('-----', $intermediaria)[2]), preg_replace('/\s+/', '', $certificados));
            $this->assertStringContainsString('ENCRYPTED', file_get_contents($arquivos['chave']));
            $this->assertNotFalse(openssl_pkey_get_private(file_get_contents($arquivos['chave']), $arquivos['senha']));
            $this->assertSame('0600', substr(sprintf('%o', fileperms($arquivos['chave'])), -4));
            $this->assertSame('0600', substr(sprintf('%o', fileperms($arquivos['certificado'])), -4));
        } finally {
            Certificado::apagarArquivos($arquivos);
        }

        $this->assertFileDoesNotExist($arquivos['certificado']);
        $this->assertFileDoesNotExist($arquivos['chave']);
    }

    /** @return array{0: string, 1: string} o .pfx (senha "x") e a intermediária em PEM */
    private function pfxComCadeia(string $cnpj): array
    {
        $opcoes = ['digest_alg' => 'sha256'];
        $chaveDaAc = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $ac = openssl_csr_sign(openssl_csr_new(['commonName' => 'AC DE TESTE VELUNORA'], $chaveDaAc, $opcoes), null, $chaveDaAc, 60, $opcoes);

        $chave = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $pedido = openssl_csr_new(['commonName' => "EMPRESA DE TESTE VELUNORA LTDA:{$cnpj}"], $chave, $opcoes);
        $certificado = openssl_csr_sign($pedido, $ac, $chaveDaAc, 30, $opcoes);

        openssl_x509_export($ac, $acPem);
        openssl_pkcs12_export($certificado, $pfx, $chave, 'x', ['extracerts' => [$acPem]]);

        return [$pfx, $acPem];
    }
}

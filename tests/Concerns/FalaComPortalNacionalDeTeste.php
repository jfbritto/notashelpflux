<?php

namespace Tests\Concerns;

use App\Models\Empresa;
use App\Services\Emissor\Nacional\DpsNacional;
use App\Services\Emissor\Nacional\EsquemaNacional;
use App\Services\Emissor\Nacional\SefinNacional;
use Illuminate\Support\Facades\Http;

/**
 * O Portal Nacional dos testes: certificado autoassinado gerado na hora,
 * endereços que não existem e nenhuma requisição sem resposta simulada.
 *
 * Teste que emite nota de verdade é problema fiscal: nada aqui chega perto
 * da Sefin, nem da produção restrita.
 */
trait FalaComPortalNacionalDeTeste
{
    /** @var array<string, string> o .pfx de cada CNPJ, gerado uma vez por rodada */
    private static array $pfxDeTeste = [];

    public const SENHA_DE_TESTE = 'senha-de-teste';

    public const CHAVE_DE_TESTE = '32045592258063432000121000000000000726121234567890';

    public const ADN_DE_TESTE = 'https://adn.nacional.test/parametrizacao';

    protected function ligarPortalNacionalDeTeste(?string $cnpj = null): void
    {
        Http::preventStrayRequests();

        config([
            'fiscal.nacional.ambiente' => 'producao_restrita',
            'fiscal.nacional.serie' => '00001',
            'fiscal.nacional.enderecos.producao_restrita' => [
                'sefin' => 'https://sefin.nacional.test/SefinNacional',
            ],
        ]);

        $this->usarCertificadoDeTeste($cnpj ?? Empresa::principal()->cnpj);
    }

    /** Um e-CNPJ autoassinado, com o CNPJ no fim do nome comum, como os da ICP-Brasil. */
    protected function usarCertificadoDeTeste(string $cnpj, int $dias = 365): string
    {
        $arquivo = tempnam(sys_get_temp_dir(), 'pfx-de-teste-');
        file_put_contents($arquivo, $this->pfxDeTeste($cnpj, $dias));
        $this->beforeApplicationDestroyed(fn () => @unlink($arquivo));

        config(['fiscal.nacional.certificado' => $arquivo, 'fiscal.nacional.certificado_senha' => self::SENHA_DE_TESTE]);

        return $arquivo;
    }

    /**
     * O .pfx de um e-CNPJ autoassinado, em memória, com SENHA_DE_TESTE ou a
     * senha pedida. A chave RSA custa: o de cada CNPJ e validade é gerado uma
     * vez por rodada.
     */
    protected function pfxDeTeste(string $cnpj, int $dias = 365, string $senha = self::SENHA_DE_TESTE): string
    {
        $chaveDoCache = $cnpj.':'.$dias;

        if (! isset(self::$pfxDeTeste[$chaveDoCache])) {
            $chave = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            $pedido = openssl_csr_new(['commonName' => "EMPRESA DE TESTE VELUNORA LTDA:{$cnpj}", 'countryName' => 'BR'], $chave, ['digest_alg' => 'sha256']);
            $certificado = openssl_csr_sign($pedido, null, $chave, $dias, ['digest_alg' => 'sha256']);
            openssl_pkcs12_export($certificado, $pfx, $chave, self::SENHA_DE_TESTE);
            self::$pfxDeTeste[$chaveDoCache] = $pfx;
        }

        if ($senha === self::SENHA_DE_TESTE) {
            return self::$pfxDeTeste[$chaveDoCache];
        }

        openssl_pkcs12_read(self::$pfxDeTeste[$chaveDoCache], $partes, self::SENHA_DE_TESTE);
        openssl_pkcs12_export($partes['cert'], $pfx, $partes['pkey'], $senha);

        return $pfx;
    }

    /** A NFS-e que a Sefin devolve, só com o que lemos dela. */
    protected function nfseDeTeste(string $chave = self::CHAVE_DE_TESTE, string $numero = '7'): string
    {
        return '<?xml version="1.0" encoding="utf-8"?><NFSe xmlns="'.DpsNacional::NAMESPACE.'" versao="'.DpsNacional::VERSAO.'">'
            .'<infNFSe Id="NFS'.$chave.'"><xLocEmi>Santa Maria de Jetibá</xLocEmi><nNFSe>'.$numero.'</nNFSe>'
            .'<cStat>100</cStat></infNFSe></NFSe>';
    }

    /** @return array<string, mixed> o corpo do 201 do POST /nfse */
    protected function respostaDeEmissao(string $chave = self::CHAVE_DE_TESTE, string $numero = '7'): array
    {
        return [
            'tipoAmbiente' => 2,
            'versaoAplicativo' => 'SefinNacional_1.6.0',
            'dataHoraProcessamento' => '2026-12-09T10:00:00-03:00',
            'idDps' => 'DPS...',
            'chaveAcesso' => $chave,
            'nfseXmlGZipB64' => SefinNacional::compactar($this->nfseDeTeste($chave, $numero)),
        ];
    }

    /** @return array<string, mixed> o corpo do 400 do POST /nfse */
    protected function respostaDeRecusa(string $codigo, string $descricao): array
    {
        return [
            'tipoAmbiente' => 2,
            'erros' => [['codigo' => $codigo, 'descricao' => $descricao, 'complemento' => null]],
        ];
    }

    protected function pdfDeTeste(): string
    {
        return "%PDF-1.4\n% DANFSe de teste\n";
    }

    /**
     * A parametrização dos municípios no ADN dos testes: endereço que não
     * existe e o certificado autoassinado da HelpFlux, que é com o que a
     * plataforma consulta.
     */
    protected function ligarAdnDeTeste(): void
    {
        Http::preventStrayRequests();
        config([
            'fiscal.nacional.ambiente' => 'producao',
            'fiscal.nacional.enderecos.producao.parametrizacao' => self::ADN_DE_TESTE,
        ]);
        $this->usarCertificadoDeTeste(Empresa::principal()->cnpj);
    }

    /**
     * O corpo de `GET /{município}/{competência}/servicos`, no formato real
     * (lido em 11/12/2026), com os códigos pedidos.
     *
     * @param  list<string>  $codigos
     * @return array<string, mixed>
     */
    protected function servicosDoMunicipio(string $municipio, array $codigos): array
    {
        return [
            'codigoMunicipio' => (int) $municipio,
            'competencia' => now('America/Sao_Paulo')->format('Y-m-d'),
            'servicos' => array_map(fn ($codigo) => [
                'codigoTributacaoNacional' => $codigo, 'codigoTributacaoMunicipal' => '000',
                'descricao' => "Serviço {$codigo}.", 'aliquota' => 3,
            ], $codigos),
        ];
    }

    /**
     * O corpo de `GET /{município}/convenio`: o real de Santa Maria de
     * Jetibá em 11/12/2026, com as adesões pedidas.
     *
     * @return array<string, mixed>
     */
    protected function convenioDoMunicipio(int $ambiente = 1, int $emissor = 1): array
    {
        return ['parametrosConvenio' => [
            'aderenteAmbienteNacional' => $ambiente, 'aderenteEmissorNacional' => $emissor,
            'situacaoEmissaoPadraoContribuintesRFB' => 1, 'aderenteMAN' => 1, 'permiteAproveitametoDeCreditos' => true,
        ], 'mensagem' => 'Parâmetros do convênio recuperados com sucesso.'];
    }

    /** Valida contra o XSD oficial do leiaute e devolve os erros (vazio = válido). */
    protected function errosDoEsquema(string $xml, string $esquema): array
    {
        return EsquemaNacional::erros($xml, $esquema);
    }
}

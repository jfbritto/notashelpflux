<?php

namespace Tests\Feature\Nacional;

use App\Models\Empresa;
use App\Models\Nota;
use App\Services\Emissor\Nacional\AssinaturaXml;
use App\Services\Emissor\Nacional\Certificado;
use App\Services\Emissor\Nacional\DpsNacional;
use App\Services\Emissor\Nacional\EsquemaNacional;
use App\Services\Emissor\Nacional\PedidoDeCancelamento;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\FalaComPortalNacionalDeTeste;
use Tests\TestCase;

/**
 * A DPS e o pedido de cancelamento do Portal Nacional, validados contra o
 * XSD oficial (1.02) antes de qualquer envio, e a assinatura conferida.
 */
class DpsNacionalTest extends TestCase
{
    use FalaComPortalNacionalDeTeste;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ligarPortalNacionalDeTeste();
    }

    /** O id da DPS reproduz o da NFS-e real nº 32 (série 01608 da Notaas, DPS 5). */
    public function test_o_id_da_dps_segue_a_regra_de_formacao(): void
    {
        $this->assertSame('DPS320455925806343200012101608000000000000005', DpsNacional::id(Empresa::principal(), '01608', 5));
        $this->assertSame('DPS320455925806343200012100001000000000000123', DpsNacional::id(Empresa::principal(), '1', 123));
    }

    public function test_a_dps_de_software_assinada_passa_no_esquema_oficial(): void
    {
        $xml = $this->dpsAssinada(Nota::factory()->create([
            'origem' => 'treinaedu', 'referencia_externa' => 'inv-1', 'perfil' => 'software',
            'descricao' => 'Assinatura mensal & suporte <plano anual>',
        ]));

        $this->assertSame([], $this->errosDoEsquema($xml, EsquemaNacional::DPS));
    }

    /** Paciente PF sem endereço (a nº 26): a DPS sai sem `end`, como no portal. */
    public function test_tomador_pf_sem_endereco_sai_sem_o_grupo_de_endereco(): void
    {
        $xml = $this->dpsAssinada(Nota::factory()->create([
            'tomador_tipo' => 'pf', 'tomador_documento' => '52998224725', 'tomador_nome' => 'Paciente Velunora',
            'tomador_cep' => null, 'tomador_logradouro' => null, 'tomador_numero' => null,
            'tomador_bairro' => null, 'tomador_ibge' => null, 'tomador_email' => null,
        ]));

        $this->assertSame([], $this->errosDoEsquema($xml, EsquemaNacional::DPS));
        $this->assertSame('52998224725', $this->valor($xml, '//n:toma/n:CPF'));
        $this->assertSame(0, $this->contar($xml, '//n:toma/n:end'));
    }

    public function test_endereco_sem_numero_vai_com_s_n(): void
    {
        $xml = $this->dpsAssinada(Nota::factory()->create(['tomador_numero' => null, 'tomador_complemento' => 'Sala 2']));

        $this->assertSame([], $this->errosDoEsquema($xml, EsquemaNacional::DPS));
        $this->assertSame('S/N', $this->valor($xml, '//n:toma/n:end/n:nro'));
        $this->assertSame('Sala 2', $this->valor($xml, '//n:toma/n:end/n:xCpl'));
    }

    /**
     * Sem `pAliq` (E0625: ME/EPP no Simples, convênio ativo, ISS não
     * retido), com o NBS só em dígitos e a tupla IBS/CBS do perfil.
     */
    public function test_a_tributacao_segue_o_simples_e_o_perfil(): void
    {
        $xml = $this->dpsAssinada(Nota::factory()->create(['perfil' => 'nutricao', 'valor' => 1234.5]));

        $this->assertSame(0, $this->contar($xml, '//n:pAliq'));
        $this->assertSame('1234.50', $this->valor($xml, '//n:vServPrest/n:vServ'));
        $this->assertSame('041001', $this->valor($xml, '//n:cServ/n:cTribNac'));
        $this->assertSame('123019900', $this->valor($xml, '//n:cServ/n:cNBS'));
        $this->assertSame('3', $this->valor($xml, '//n:prest/n:regTrib/n:opSimpNac'));
        $this->assertSame('1', $this->valor($xml, '//n:prest/n:regTrib/n:regApTribSN'));
        $this->assertSame('200', $this->valor($xml, '//n:IBSCBS//n:CST'));
        $this->assertSame('200029', $this->valor($xml, '//n:IBSCBS//n:cClassTrib'));
        $this->assertSame('030101', $this->valor($xml, '//n:IBSCBS/n:cIndOp'));
        $this->assertSame('3205309', $this->valor($xml, '//n:serv/n:locPrest/n:cLocPrestacao'));
    }

    /**
     * O que mudou do 1.01 para o 1.02 (NT 009): finalidade e destinatário
     * no infDPS, o NBS antes da descrição e CST e classificação direto no
     * `trib` do grupo IBS/CBS.
     */
    public function test_a_dps_segue_a_ordem_do_leiaute_1_02(): void
    {
        $xml = $this->dpsAssinada(Nota::factory()->create(['perfil' => 'nutricao']));

        $this->assertSame('1.02', $this->valor($xml, '/n:DPS/@versao'));
        $this->assertSame('0', $this->valor($xml, '/n:DPS/n:infDPS/n:finNFSe'));
        $this->assertSame('0', $this->valor($xml, '/n:DPS/n:infDPS/n:indDest'));
        $this->assertSame('cNBS', $this->valor($xml, 'local-name(//n:cServ/n:xDescServ/preceding-sibling::*[1])'));
        $this->assertSame('200', $this->valor($xml, '//n:IBSCBS/n:valores/n:trib/n:CST'));
        $this->assertSame('0', $this->valor($xml, '//n:IBSCBS/n:indFinal'));
        $this->assertSame(0, $this->contar($xml, '//n:IBSCBS/n:finNFSe | //n:IBSCBS/n:indDest | //n:gIBSCBS'));
    }

    /**
     * A DPS da reserva do E0657 (10/12/2026) no leiaute 1.01: passa no XSD
     * dele e tem os campos na mesma sequência da NFS-e nº 56 (Notaas,
     * 10/11/2026, software para CNPJ com endereço e e-mail), que a Sefin
     * aceitou com o ISS não retido.
     */
    public function test_a_dps_de_reserva_segue_o_leiaute_1_01_da_nota_56(): void
    {
        $nota = Nota::factory()->create([
            'origem' => 'treinaedu', 'referencia_externa' => 'inv-56', 'perfil' => 'software',
            'tomador_tipo' => 'pj', 'tomador_documento' => '11222333000181', 'tomador_complemento' => null,
            'tomador_email' => 'financeiro@velunora.test',
        ]);
        $dps = (new DpsNacional)->montar($nota, '1', 42, 2, now(), DpsNacional::RESERVA);
        $xml = AssinaturaXml::assinar($dps, 'infDPS', Certificado::doConfig());

        $this->assertSame([], EsquemaNacional::erros($xml, EsquemaNacional::DPS, DpsNacional::RESERVA));
        $this->assertSame('1.01', $this->valor($xml, '/n:DPS/@versao'));
        $this->assertSame('1', $this->valor($xml, '//n:tribMun/n:tpRetISSQN'));
        $this->assertSame([
            'DPS', 'infDPS', 'tpAmb', 'dhEmi', 'verAplic', 'serie', 'nDPS', 'dCompet', 'tpEmit', 'cLocEmi',
            'prest', 'CNPJ', 'regTrib', 'opSimpNac', 'regApTribSN', 'regEspTrib',
            'toma', 'CNPJ', 'xNome', 'end', 'endNac', 'cMun', 'CEP', 'xLgr', 'nro', 'xBairro', 'email',
            'serv', 'locPrest', 'cLocPrestacao', 'cServ', 'cTribNac', 'xDescServ', 'cNBS',
            'valores', 'vServPrest', 'vServ', 'trib', 'tribMun', 'tribISSQN', 'tpRetISSQN', 'totTrib', 'pTotTribSN',
            'IBSCBS', 'finNFSe', 'indFinal', 'cIndOp', 'indDest', 'valores', 'trib', 'gIBSCBS', 'CST', 'cClassTrib',
        ], $this->sequencia($dps));
    }

    public function test_a_dps_de_reserva_de_nutricao_passa_no_esquema_do_1_01(): void
    {
        $xml = AssinaturaXml::assinar(
            (new DpsNacional)->montar(Nota::factory()->create(['perfil' => 'nutricao']), '1', 43, 2, now(), DpsNacional::RESERVA),
            'infDPS',
            Certificado::doConfig(),
        );

        $this->assertSame([], EsquemaNacional::erros($xml, EsquemaNacional::DPS, DpsNacional::RESERVA));
        $this->assertSame('200', $this->valor($xml, '//n:IBSCBS/n:valores/n:trib/n:gIBSCBS/n:CST'));
    }

    public function test_o_pedido_de_cancelamento_do_1_01_passa_no_esquema_dele(): void
    {
        $pedido = AssinaturaXml::assinar(
            (new PedidoDeCancelamento)->montar(Empresa::principal(), self::CHAVE_DE_TESTE, 'Valor cobrado em duplicidade', 2, now(), DpsNacional::RESERVA),
            'infPedReg',
            Certificado::doConfig(),
        );

        $this->assertSame([], EsquemaNacional::erros($pedido, EsquemaNacional::PEDIDO_DE_EVENTO, DpsNacional::RESERVA));
        $this->assertSame('1.01', $this->valor($pedido, '/n:pedRegEvento/@versao'));
    }

    /** O 1.02 aceita o CNPJ alfanumérico do tomador. */
    public function test_cnpj_alfanumerico_passa_no_esquema(): void
    {
        $xml = $this->dpsAssinada(Nota::factory()->create(['tomador_documento' => '12ABC34501DE35']));

        $this->assertSame([], $this->errosDoEsquema($xml, EsquemaNacional::DPS));
        $this->assertSame('12ABC34501DE35', $this->valor($xml, '//n:toma/n:CNPJ'));
    }

    /** A competência é um mês; a DPS leva o dia da emissão, ou o último dia de mês anterior. */
    public function test_a_data_de_competencia_nunca_passa_da_emissao(): void
    {
        $agora = CarbonImmutable::parse('2026-12-09 10:00:00', 'America/Sao_Paulo');

        $doMes = (new DpsNacional)->montar(Nota::factory()->create(['competencia' => '2026-12']), '1', 1, 2, $agora);
        $anterior = (new DpsNacional)->montar(Nota::factory()->create(['competencia' => '2026-11']), '1', 2, 2, $agora);
        $futura = (new DpsNacional)->montar(Nota::factory()->create(['competencia' => '2027-01']), '1', 3, 2, $agora);

        $this->assertSame('2026-12-09', $this->valor($doMes, '//n:dCompet'));
        $this->assertSame('2026-11-30', $this->valor($anterior, '//n:dCompet'));
        $this->assertSame('2026-12-09', $this->valor($futura, '//n:dCompet'));
        // Um minuto antes, no fuso do prestador (E0008).
        $this->assertSame('2026-12-09T09:59:00-03:00', $this->valor($doMes, '//n:dhEmi'));
    }

    /**
     * A assinatura no formato da NFS-e nº 32: sem prefixo (E1228), última
     * filha da DPS, digest do infDPS e SignedInfo assinado com o certificado.
     */
    public function test_a_assinatura_confere_e_nao_usa_prefixo(): void
    {
        $xml = $this->dpsAssinada(Nota::factory()->create());

        $this->assertStringNotContainsString('<ds:', $xml);
        $documento = new DOMDocument;
        $documento->loadXML($xml);
        $dps = $documento->documentElement;
        $assinatura = $dps->lastChild;
        $this->assertSame('Signature', $assinatura->localName);
        $this->assertSame(AssinaturaXml::DSIG, $assinatura->namespaceURI);

        $inf = $documento->getElementsByTagName('infDPS')->item(0);
        $digest = $assinatura->getElementsByTagName('DigestValue')->item(0)->textContent;
        $this->assertSame(base64_encode(hash('sha256', $inf->C14N(false, false), true)), $digest);
        $this->assertSame('#'.$inf->getAttribute('Id'), $assinatura->getElementsByTagName('Reference')->item(0)->getAttribute('URI'));

        $certificado = "-----BEGIN CERTIFICATE-----\n"
            .chunk_split($assinatura->getElementsByTagName('X509Certificate')->item(0)->textContent, 64)
            ."-----END CERTIFICATE-----\n";
        $valor = base64_decode($assinatura->getElementsByTagName('SignatureValue')->item(0)->textContent);
        $info = $assinatura->getElementsByTagName('SignedInfo')->item(0);
        $this->assertSame(1, openssl_verify($info->C14N(false, false), $valor, $certificado, OPENSSL_ALGO_SHA256));
    }

    public function test_o_pedido_de_cancelamento_assinado_passa_no_esquema_oficial(): void
    {
        $pedido = AssinaturaXml::assinar(
            (new PedidoDeCancelamento)->montar(Empresa::principal(), self::CHAVE_DE_TESTE, 'Valor cobrado em duplicidade', 2, now()),
            'infPedReg',
            Certificado::doConfig(),
        );

        $this->assertSame([], $this->errosDoEsquema($pedido, EsquemaNacional::PEDIDO_DE_EVENTO));
        $this->assertSame('PRE'.self::CHAVE_DE_TESTE.'101101', $this->valor($pedido, '//n:infPedReg/@Id'));
        $this->assertSame('9', $this->valor($pedido, '//n:e101101/n:cMotivo'));
    }

    private function dpsAssinada(Nota $nota): string
    {
        return AssinaturaXml::assinar((new DpsNacional)->montar($nota, '1', 42, 2, now()), 'infDPS', Certificado::doConfig());
    }

    private function valor(string $xml, string $caminho): string
    {
        return (string) $this->xpath($xml)->evaluate("string({$caminho})");
    }

    /** @return list<string> os nomes dos elementos, na ordem do documento */
    private function sequencia(string $xml): array
    {
        $nomes = [];
        foreach ($this->xpath($xml)->query('//*') as $elemento) {
            $nomes[] = $elemento->localName;
        }

        return $nomes;
    }

    private function contar(string $xml, string $caminho): int
    {
        return $this->xpath($xml)->query($caminho)->length;
    }

    private function xpath(string $xml): DOMXPath
    {
        $documento = new DOMDocument;
        $documento->loadXML($xml);
        $xpath = new DOMXPath($documento);
        $xpath->registerNamespace('n', DpsNacional::NAMESPACE);

        return $xpath;
    }
}

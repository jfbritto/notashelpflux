<?php

namespace Tests\Feature\Nacional;

use App\Services\Emissor\Nacional\Danfse\DadosDoDanfse;
use App\Services\Emissor\Nacional\Danfse\Danfse;
use App\Services\Emissor\Nacional\Danfse\DesenhoDoDanfse;
use App\Services\Emissor\Nacional\Danfse\TextoDoDanfse;
use Tests\TestCase;

/**
 * O DANFSe gerado aqui, do XML da NFS-e, igual ao da Notaas. A NFS-e de
 * teste (tests/Fixtures/nfse-nutricao.xml) tem a estrutura da nota 73 da
 * HelpFlux, com o tomador trocado por um fictício do mesmo tamanho; as
 * posições conferidas são as do PDF que a Notaas gerou para a 73.
 */
class DanfseTest extends TestCase
{
    public function test_o_leiaute_cai_nas_posicoes_do_danfse_da_notaas(): void
    {
        $textos = $this->textos($this->nfse());

        // Do PDF da nota 73 (Typst, 07/12/2026), em pontos a partir do topo.
        $this->assertPosicao($textos, 'DANFSe v2.0', 247.168, 33.833);
        $this->assertPosicao($textos, 'Município: Santa Maria de Jetibá / ES', 400.134, 30.214);
        $this->assertPosicao($textos, 'CHAVE DE ACESSO DA NFS-E', 23.760, 61.789);
        $this->assertPosicao($textos, 'chave de acesso no portal nacional da NFS-e', 444.218, 132.681);
        $this->assertPosicao($textos, 'PRESTADOR / FORNECEDOR', 23.760, 147.024);
        $this->assertPosicao($textos, 'HOSPITALIDADE CAPIXABA', 23.760, 245.710);
        $this->assertPosicao($textos, 'O DESTINATÁRIO É O PRÓPRIO TOMADOR/ADQUIRENTE DA OPERAÇÃO', 183.753, 274.141);
        $this->assertPosicao($textos, 'Atendimentos nutricionais', 23.760, 331.281);
        $this->assertPosicao($textos, 'CBS', 300.138, 493.868);
        $this->assertPosicao($textos, 'INFORMAÇÕES COMPLEMENTARES', 23.760, 580.605);
        $this->assertPosicao($textos, '**** DATA CIENTIFICAÇÃO:', 26.260, 663.529);
    }

    /** A linha quebrada num espaço fica com ele no fim, como o Typst escreve. */
    public function test_o_nome_longo_quebra_como_no_typst(): void
    {
        $linhas = array_values(array_filter($this->textos($this->nfse()), fn ($t) => str_starts_with($t['texto'], 'VELUNORA')));

        $this->assertSame('VELUNORA HOTEIS E TURISMO - CENTRO DE TREINAMENTO EM ', $linhas[0]['texto']);
        $this->assertEqualsWithDelta(236.691, $linhas[0]['y'], 0.001);
    }

    public function test_os_campos_saem_do_xml_formatados(): void
    {
        $dados = DadosDoDanfse::doXml($this->nfse());

        $this->assertSame('42', $dados['nNFSe']);
        $this->assertSame('07/12/2026', $dados['dCompet']);
        $this->assertSame('11.222.333/0001-81', $dados['tomador']['doc']);
        $this->assertSame('VITÓRIA / ES', $dados['tomador']['municipioUf']);
        $this->assertSame('Vitória / ES / BR', $dados['localPrestacao']);
        $this->assertSame("R$\u{00A0}350,00", $dados['vServ']);
        $this->assertSame('200 / 200029', $dados['cstClass']);
        $this->assertSame('60,00% / 60,00% / 60,00%', $dados['redAliq']);
        $this->assertSame('42 / 32045592258063432000121000000000004226120000000429', $dados['canhotNumChave']);
        $this->assertFalse($dados['homologacao']);
    }

    /**
     * O XML só traz o código do município do tomador; o nome vem da nota,
     * como a Notaas faz com o que recebe na emissão.
     */
    public function test_o_municipio_do_tomador_vem_de_fora_quando_o_xml_so_tem_o_codigo(): void
    {
        $xml = str_replace(
            ['<xLocPrestacao>Vitória</xLocPrestacao>', '<cLocPrestacao>3205309</cLocPrestacao>'],
            ['<xLocPrestacao>Santa Maria de Jetibá</xLocPrestacao>', '<cLocPrestacao>3204559</cLocPrestacao>'],
            $this->nfse(),
        );

        $this->assertSame('3205309 / ES', DadosDoDanfse::doXml($xml)['tomador']['municipioUf']);
        $this->assertSame('Vitória / ES', DadosDoDanfse::doXml($xml, ['3205309' => ['Vitória', 'ES']])['tomador']['municipioUf']);
    }

    public function test_gera_um_pdf_de_uma_pagina(): void
    {
        $pdf = Danfse::gerar($this->nfse());

        $this->assertStringStartsWith('%PDF-1.4', $pdf);
        $this->assertStringEndsWith("%%EOF\n", $pdf);
        $this->assertSame(1, preg_match_all('#/Type /Page\b(?!s)#', $pdf));
        // Sem marca d'água, nenhuma transparência.
        $this->assertStringNotContainsString('/ExtGState', $pdf);
    }

    public function test_a_nota_cancelada_leva_a_marca_dagua(): void
    {
        $this->assertStringContainsString('/ExtGState', Danfse::gerar($this->nfse(), [], Danfse::CANCELADA));
        $this->assertStringContainsString('/ExtGState', Danfse::gerar($this->nfse(), [], Danfse::SUBSTITUIDA));
    }

    public function test_a_homologacao_avisa_que_nao_tem_validade(): void
    {
        $xml = str_replace('<tpAmb>1</tpAmb>', '<tpAmb>2</tpAmb>', $this->nfse());

        $titulos = array_column($this->textos($xml), 'texto');

        $this->assertContains('NFS-e SEM VALIDADE JURÍDICA', $titulos);
        $this->assertContains('Tipo de Ambiente: Homologação', $titulos);
        $this->assertStringStartsWith('%PDF-1.4', Danfse::gerar($xml));
    }

    /** Versão 5 (37 módulos) com a chave de 50 dígitos, como o QR da Notaas. */
    public function test_o_qr_da_chave_de_digitos_e_o_da_notaas(): void
    {
        $qr = Danfse::qr('32045592258063432000121000000000004226120000000429');

        $this->assertCount(37, $qr);
        $this->assertCount(37, $qr[0]);
    }

    /** A chave do 1.02 tem letras: vai como alfanumérica, sem quebrar o QR. */
    public function test_o_qr_aceita_a_chave_com_letras_do_1_02(): void
    {
        $qr = Danfse::qr('320455922580634320001210000000000001261200001S8802');

        $this->assertSame(count($qr), count($qr[0]));
        $this->assertGreaterThanOrEqual(37, count($qr));
    }

    /**
     * Sem letra no texto, sem kerning: o trecho fica na escrita comum, em
     * que a Liberation Sans não tem pares. O "11" do NBS 111032200 sai sem o
     * par, como no PDF da Notaas; numa linha com letras, o mesmo "11" fecha.
     */
    public function test_o_kerning_so_vale_para_texto_com_letra(): void
    {
        $digito = 1139 / 2048 * 7;

        $this->assertEqualsWithDelta(9 * $digito, TextoDoDanfse::largura('111032200', TextoDoDanfse::REGULAR, 7), 0.0001);
        $this->assertLessThan(
            TextoDoDanfse::largura('A 11', TextoDoDanfse::REGULAR, 7, kerning: false),
            TextoDoDanfse::largura('A 11', TextoDoDanfse::REGULAR, 7),
        );
    }

    /**
     * O espaçamento da chave vai entre os glifos (-40 milésimos a 7,5 pt),
     * nunca depois do último, e as larguras da fonte vão com casas, como no
     * PDF do Typst: com 556 no lugar de 556,15, o poppler desloca a chave.
     */
    public function test_a_chave_e_as_larguras_vao_como_no_typst(): void
    {
        $tj = TextoDoDanfse::tj('3204', TextoDoDanfse::REGULAR, 7.5, espacamento: 0.3);

        $this->assertEqualsWithDelta([-40.0, -40.0, -40.0], array_values(array_filter($tj, 'is_float')), 0.0001);
        $this->assertSame('4', end($tj));
        $this->assertStringContainsString('556.15234', Danfse::gerar($this->nfse()));
    }

    private function nfse(): string
    {
        return (string) file_get_contents(base_path('tests/Fixtures/nfse-nutricao.xml'));
    }

    /** @return list<array{texto: string, x: float, y: float, estilo: string, tamanho: float}> */
    private function textos(string $xml): array
    {
        $dados = DadosDoDanfse::doXml($xml);

        return (new DesenhoDoDanfse($dados, Danfse::qr($dados['chaveAcesso'])))->textos();
    }

    /** @param  list<array{texto: string, x: float, y: float}>  $textos */
    private function assertPosicao(array $textos, string $texto, float $x, float $y): void
    {
        $achados = array_values(array_filter($textos, fn ($t) => rtrim($t['texto'], ' ') === $texto));

        $this->assertNotEmpty($achados, "Sem a linha \"{$texto}\".");
        $this->assertEqualsWithDelta($x, $achados[0]['x'], 0.001, "x de \"{$texto}\"");
        $this->assertEqualsWithDelta($y, $achados[0]['y'], 0.001, "y de \"{$texto}\"");
    }
}

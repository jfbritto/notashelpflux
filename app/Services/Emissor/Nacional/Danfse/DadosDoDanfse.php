<?php

namespace App\Services\Emissor\Nacional\Danfse;

use DOMDocument;
use DOMElement;
use InvalidArgumentException;

/**
 * Os campos do DANFSe v2.0 (NT 008 v1.02), tirados do XML da NFS-e.
 *
 * Desde 03/08/2026 a API do DANFSe do ADN está suspensa (NT 008), e cada
 * emissor gera o seu a partir do XML autorizado. Este é o porte para PHP do
 * parser do @notaas/danfse-viewer 1.0.13 (MIT,
 * resources/danfse/LICENSE-danfse-viewer), o que a Notaas usa nos PDFs dela:
 * de onde vem cada campo, quando ele vira "-" e como é formatado seguem o
 * original, para a nossa nota sair igual à que a Notaas emitia (pedido do
 * João em 09/12/2026). Os nomes das chaves são os do original, para conferir
 * um contra o outro.
 *
 * Duas diferenças, de propósito:
 * - cancelada e substituída não saem do XML. O original marca como cancelada
 *   a nota de decisão judicial (cStat 102) e como substituída a nota que
 *   substitui outra; o estado vem de quem chama (Danfse::gerar).
 * - o QR sai como URL, e o desenho fica com o DesenhoDoDanfse.
 */
final class DadosDoDanfse
{
    private const TRACO = '-';

    private const NBSP = "\u{00A0}";

    private const CSTAT = ['100' => 'NFS-e Gerada', '102' => 'NFS-e de Decisão Judicial', '103' => 'NFS-e Avulsa', '107' => 'NFS-e MEI'];

    private const FINALIDADE = ['0' => 'NFS-e regular'];

    private const AMBIENTE_GERADOR = ['1' => 'Prefeitura', '2' => 'Sistema Nacional da NFS-e'];

    private const TIPO_DE_AMBIENTE = ['1' => 'Produção', '2' => 'Homologação'];

    private const EMITENTE = ['1' => 'Prestador', '2' => 'Tomador', '3' => 'Intermediário'];

    private const TRIBUTACAO_ISSQN = ['1' => 'Operação Tributável', '2' => 'Imunidade', '3' => 'Exportação de Serviço', '4' => 'Não Incidência'];

    private const RETENCAO_ISSQN = ['1' => 'Não Retido', '2' => 'Retido pelo Tomador', '3' => 'Retido pelo Intermediário'];

    private const SIMPLES_NACIONAL = [
        '1' => 'Não Optante',
        '2' => 'Optante - Microempreendedor Individual (MEI)',
        '3' => 'Optante - Microempresa ou Empresa de Pequeno Porte (ME/EPP)',
    ];

    private const APURACAO_SN = [
        '1' => 'Tributos federais e municipal pelo SN',
        '2' => 'Tributos federais pelo SN, ISSQN por fora',
        '3' => 'Tributos federais e municipal por fora do SN',
    ];

    private const REGIME_ESPECIAL = [
        '0' => 'Nenhum', '1' => 'Ato Cooperado (Cooperativa)', '2' => 'Estimativa', '3' => 'Microempresa Municipal',
        '4' => 'Notário ou Registrador', '5' => 'Profissional Autônomo', '6' => 'Sociedade de Profissionais', '9' => 'Outros',
    ];

    private const IMUNIDADE = [
        '0' => 'Imunidade (tipo não informado na nota de origem)',
        '1' => 'Patrimônio, renda ou serviço, uns dos outros',
        '2' => 'Templos de qualquer culto',
        '3' => 'Patrimônio, renda ou serviço dos partidos políticos',
        '4' => 'Livros, jornais, periódicos e papel destinado à sua impressão',
        '5' => 'Fonogramas e videofonogramas musicais',
    ];

    private const BENEFICIO_MUNICIPAL = ['1' => 'Isenção', '2' => 'Redução da BC em %', '3' => 'Redução da BC em R$', '4' => 'Alíquota Diferenciada'];

    private const SUSPENSAO = ['1' => 'Exigibilidade Suspensa por Decisão Judicial', '2' => 'Exigibilidade Suspensa por Processo Administrativo'];

    private const RETENCAO_PIS_COFINS = [
        '0' => 'PIS/COFINS/CSLL Não Retidos', '1' => 'PIS/COFINS Retidos', '2' => 'PIS/COFINS Não Retidos',
        '3' => 'PIS/COFINS/CSLL Retidos', '4' => 'PIS/COFINS Retidos, CSLL Não Retido', '5' => 'PIS Retido, COFINS/CSLL Não Retido',
        '6' => 'COFINS Retido, PIS/CSLL Não Retido', '7' => 'PIS Não Retido, COFINS/CSLL Retidos', '8' => 'PIS/COFINS Não Retidos, CSLL Retido',
        '9' => 'COFINS Não Retido, PIS/CSLL Retidos',
    ];

    private const UF_DO_CODIGO = [
        '11' => 'RO', '12' => 'AC', '13' => 'AM', '14' => 'RR', '15' => 'PA', '16' => 'AP', '17' => 'TO',
        '21' => 'MA', '22' => 'PI', '23' => 'CE', '24' => 'RN', '25' => 'PB', '26' => 'PE', '27' => 'AL', '28' => 'SE', '29' => 'BA',
        '31' => 'MG', '32' => 'ES', '33' => 'RJ', '35' => 'SP', '41' => 'PR', '42' => 'SC', '43' => 'RS',
        '50' => 'MS', '51' => 'MT', '52' => 'GO', '53' => 'DF',
    ];

    /** @var array<string, array{0: string, 1: string}> */
    private static ?array $tabelaIbge = null;

    /** @var array<string, array{xMun: string, uf: string}> */
    private array $municipios = [];

    /**
     * @param  array<string, array{0: string, 1: string}>  $municipios  nomes que o XML não traz, código IBGE => [nome, UF].
     *                                                                  É o `ibgeLookup` do original: a Notaas passa a cidade do tomador que
     *                                                                  recebeu no pedido, e por isso Guarulhos sai "Guarulhos" e não
     *                                                                  "GUARULHOS", que é como está na tabela do IBGE.
     * @return array<string, mixed>
     */
    public static function doXml(string $xml, array $municipios = []): array
    {
        return (new self)->ler($xml, $municipios);
    }

    /**
     * @param  array<string, array{0: string, 1: string}>  $extras
     * @return array<string, mixed>
     */
    private function ler(string $xml, array $extras): array
    {
        $raiz = $this->paraArray($xml);
        $nfse = $raiz['NFSe'] ?? $raiz['retNFSe']['NFSe'] ?? $raiz['NFSeProc']['NFSe'] ?? $raiz;
        $infNFSe = $nfse['infNFSe'] ?? $nfse;

        $chave = (string) ($infNFSe['@_Id'] ?? $infNFSe['id'] ?? '');
        if (str_starts_with($chave, 'NFS')) {
            $chave = substr($chave, 3);
        }
        if (strlen($chave) !== 50) {
            $chave = self::str($chave);
        }

        $dps = self::grupo($infNFSe, 'DPS');
        $infDPS = isset($dps['infDPS']) ? self::grupo($dps, 'infDPS') : $dps;
        $emit = self::grupo($infNFSe, 'emit');

        $this->montarMunicipios($infNFSe, $infDPS, $emit);
        foreach ($extras as $codigo => [$nome, $uf]) {
            $this->municipios[(string) $codigo] ??= ['xMun' => (string) $nome, 'uf' => (string) $uf];
        }

        $prest = self::grupo($infDPS, 'prest');
        $regTrib = self::grupo($prest, 'regTrib');
        $enderecoDoPrestador = $this->endereco(isset($prest['end']) ? $prest : $emit);
        $caepf = $prest['CAEPF'] ?? $emit['CAEPF'] ?? null;
        $caepf = $caepf !== null ? self::caepf((string) $caepf) : null;

        $prestador = [
            'doc' => $this->documento(self::primeiro($prest['CNPJ'] ?? null, $prest['CPF'] ?? null) !== null ? $prest : $emit),
            'IM' => self::str(self::primeiro($prest['IM'] ?? null, $emit['IM'] ?? null)),
            'CAEPF' => $caepf,
            'fone' => self::str(self::primeiro($prest['fone'] ?? null, $emit['fone'] ?? null)),
            'xNome' => self::cortar(self::str(self::primeiro($prest['xNome'] ?? null, $emit['xNome'] ?? null)), 80),
            'municipioUf' => self::cortar($enderecoDoPrestador['municipioUf'], 37),
            'ibgeCep' => $enderecoDoPrestador['ibgeCep'],
            'endereco' => $enderecoDoPrestador['endereco'],
            'email' => self::cortar(self::str(self::primeiro($prest['email'] ?? null, $emit['email'] ?? null)), 80),
            'opSimpNac' => self::SIMPLES_NACIONAL[self::texto($regTrib['opSimpNac'] ?? null)] ?? self::str($regTrib['opSimpNac'] ?? null),
            'regApTribSN' => self::APURACAO_SN[self::texto($regTrib['regApTribSN'] ?? null)] ?? self::str($regTrib['regApTribSN'] ?? null),
        ];

        $toma = isset($infDPS['toma']) ? self::grupo($infDPS, 'toma') : null;
        $tomador = $this->pessoa($toma);

        // A NFS-e autorizada traz dois blocos IBSCBS: o de infNFSe, que a
        // Sefin calcula (base, alíquotas efetivas, totais), e o que veio na
        // DPS (finalidade, indicador de operação, CST). O DANFSe mostra os
        // dois juntos, então os dois se juntam aqui, como no original.
        $ibscbsNfse = self::grupo($infNFSe, 'IBSCBS');
        $ibscbsDps = self::grupo($infDPS, 'IBSCBS');
        $ibscbs = array_merge($ibscbsNfse, $ibscbsDps, [
            'valores' => array_merge(self::grupo($ibscbsNfse, 'valores'), self::grupo($ibscbsDps, 'valores')),
        ]);

        $dest = isset($ibscbs['dest']) ? self::grupo($ibscbs, 'dest') : null;
        $destinatario = $this->pessoa($dest);
        $destinatarioIgualTomador = false;
        if ($dest === null) {
            $destinatarioIgualTomador = true;
        } elseif ($toma !== null) {
            $documentoDoTomador = $this->documento($toma);
            $destinatarioIgualTomador = $documentoDoTomador !== self::TRACO && $documentoDoTomador === $this->documento($dest);
        }

        $intermediario = $this->pessoa(isset($infDPS['interm']) ? self::grupo($infDPS, 'interm') : null);

        $serv = self::grupo($infDPS, 'serv');
        $cServ = self::grupo($serv, 'cServ');
        $cTribNac = self::str($cServ['cTribNac'] ?? null);
        $cTribMun = self::str(self::primeiro($cServ['cTribMun'] ?? null, $infNFSe['cTribMun'] ?? null));
        $xTribNac = self::str($infNFSe['xTribNac'] ?? null);
        $xTribMun = self::str($infNFSe['xTribMun'] ?? null);

        $locPrest = self::grupo($serv, 'locPrest');
        $cLocPrestacao = self::texto($locPrest['cLocPrestacao'] ?? null);
        $paisDaPrestacao = self::str($locPrest['cPaisPrestacao'] ?? null);
        $localPrestacao = self::cortar(sprintf(
            '%s / %s / %s',
            self::str($infNFSe['xLocPrestacao'] ?? null),
            self::primeiro($this->municipios[$cLocPrestacao]['uf'] ?? null, self::uf($cLocPrestacao)) ?? '',
            $paisDaPrestacao !== self::TRACO ? $paisDaPrestacao : 'BR',
        ), 42);

        $valores = $infDPS['valores'] ?? $infNFSe['valores'] ?? [];
        $valores = is_array($valores) ? $valores : [];
        $trib = self::grupo($valores, 'trib');
        $tribMun = self::grupo($trib, 'tribMun');
        $tribISSQN = self::texto($tribMun['tribISSQN'] ?? null);
        $exigSusp = self::grupo($tribMun, 'exigSusp');
        $bm = self::grupo($tribMun, 'BM');
        $vDedRed = self::grupo($valores, 'vDedRed');
        $vAjusteBC = self::grupo($valores, 'vAjusteBC');
        $tribFed = self::grupo($trib, 'tribFed');
        $pisCofins = isset($tribFed['piscofins']) ? self::grupo($tribFed, 'piscofins') : self::grupo($tribFed, 'pisCofins');

        // PIS e COFINS próprios só aparecem até a competência de 2026, como
        // no original (a CBS os substitui a partir de 2027).
        $anoDaCompetencia = (int) substr(self::texto($infDPS['dCompet'] ?? null), 0, 4);
        $exibirPisCofins = $anoDaCompetencia > 0 && $anoDaCompetencia <= 2026;

        $valoresIbsCbs = self::grupo($ibscbs, 'valores');
        $tribIbsCbs = self::grupo($valoresIbsCbs, 'trib');
        $gIBSCBS = self::grupo($tribIbsCbs, 'gIBSCBS');
        $ibsUf = self::grupo($valoresIbsCbs, 'uf');
        $ibsMun = self::grupo($valoresIbsCbs, 'mun');
        $ibsFed = self::grupo($valoresIbsCbs, 'fed');
        $totCIBS = self::grupo($ibscbs, 'totCIBS');
        $gIBS = self::grupo($totCIBS, 'gIBS');
        $gCBS = self::grupo($totCIBS, 'gCBS');

        $valoresNFSe = self::grupo($infNFSe, 'valores');
        $valoresDPS = self::grupo($infDPS, 'valores');
        $vServPrest = isset($valoresDPS['vServPrest']) ? self::grupo($valoresDPS, 'vServPrest') : self::grupo($valoresNFSe, 'vServPrest');
        $vDescCondIncond = isset($valoresDPS['vDescCondIncond']) ? self::grupo($valoresDPS, 'vDescCondIncond') : self::grupo($valoresNFSe, 'vDescCondIncond');

        $emitEnderNac = isset($emit['enderNac']) ? self::grupo($emit, 'enderNac') : self::grupo(self::grupo($emit, 'end'), 'endNac');
        $xLocEmi = self::texto(self::primeiro($infNFSe['xLocEmi'] ?? null, $emitEnderNac['xLocEmi'] ?? null, $emitEnderNac['xMun'] ?? null));
        $ufDoEmitente = self::texto(self::primeiro($emitEnderNac['UF'] ?? null, $emit['UF'] ?? null));

        $tpAmb = self::texto(self::primeiro($infDPS['tpAmb'] ?? null, $infNFSe['tpAmb'] ?? null, '1'));
        $cStat = self::texto($infNFSe['cStat'] ?? null);
        $nNFSe = self::str($infNFSe['nNFSe'] ?? null);

        $exclusoes = self::numero($vDescCondIncond['vDescIncond'] ?? null)
            + self::numero($valoresIbsCbs['vCalcReeRepRes'] ?? null)
            + self::numero($valoresNFSe['vISSQN'] ?? null)
            + self::numero(self::primeiro($pisCofins['vPIS'] ?? null, $pisCofins['vPis'] ?? null))
            + self::numero(self::primeiro($pisCofins['vCOFINS'] ?? null, $pisCofins['vCofins'] ?? null));

        // Dedução ou redução da base do ISSQN: a calculada pela Sefin, senão a
        // declarada na DPS, senão o ajuste da NT 009, sem somar as três.
        $deducoes = (self::opcional($valoresNFSe['vCalcDR'] ?? null)
            ?? self::opcional($vDedRed['vDR'] ?? null)
            ?? self::opcional($vAjusteBC['vAjusteBCISSQN'] ?? null)
            ?? 0.0) + self::numero($valoresIbsCbs['vCalcReeRepRes'] ?? null);

        // Retenção de PIS/COFINS (tpRetPisCofins 1): os dois vão para as
        // contribuições retidas e saem das linhas de débito próprio.
        $vRetCSLL = self::numero($tribFed['vRetCSLL'] ?? null);
        $vPis = self::numero(self::primeiro($pisCofins['vPis'] ?? null, $pisCofins['vPIS'] ?? null));
        $vCofins = self::numero(self::primeiro($pisCofins['vCofins'] ?? null, $pisCofins['vCOFINS'] ?? null));
        $retido = self::texto($pisCofins['tpRetPisCofins'] ?? null) === '1';

        return [
            'municipio' => $xLocEmi !== '' ? "Município: {$xLocEmi} / {$ufDoEmitente}" : self::TRACO,
            'cTribNac' => $cTribNac,
            'ambGer' => self::AMBIENTE_GERADOR[self::texto($infNFSe['ambGer'] ?? null)] ?? self::str($infNFSe['ambGer'] ?? null),
            'tpAmb' => self::TIPO_DE_AMBIENTE[$tpAmb] ?? $tpAmb,
            'qrUrl' => $chave !== self::TRACO ? 'https://www.nfse.gov.br/ConsultaPublica/?tpc=1&chave='.$chave : '',
            'chaveAcesso' => $chave,
            'nNFSe' => $nNFSe,
            'dCompet' => self::data($infDPS['dCompet'] ?? null),
            'dhProc' => self::dataHora($infNFSe['dhProc'] ?? null),
            'nDPS' => self::str($infDPS['nDPS'] ?? null),
            'serie' => self::str($infDPS['serie'] ?? null),
            'dhEmi' => self::dataHora($infDPS['dhEmi'] ?? null),
            'tpEmit' => self::EMITENTE[self::texto($infDPS['tpEmit'] ?? null)] ?? self::str($infDPS['tpEmit'] ?? null),
            'cStat' => self::CSTAT[$cStat] ?? $cStat,
            'finNFSe' => self::FINALIDADE[$f = self::str($ibscbs['finNFSe'] ?? $infDPS['finNFSe'] ?? null)] ?? $f,
            'prestador' => $prestador,
            'tomador' => $tomador,
            'destinatario' => $destinatarioIgualTomador ? null : $destinatario,
            'destinatarioIgualTomador' => $destinatarioIgualTomador,
            'intermediario' => $intermediario,
            'codTrib' => $cTribNac !== self::TRACO ? preg_replace('/(\d{2})(\d{2})(\d{2})/', '$1.$2.$3', $cTribNac, 1).' / '.$cTribMun : self::TRACO,
            'cNBS' => self::str($cServ['cNBS'] ?? null),
            'localPrestacao' => $localPrestacao,
            'descCodTrib' => self::cortar($xTribMun !== self::TRACO ? $xTribMun : $xTribNac, 170),
            'xDescServ' => self::cortar(self::str(self::primeiro($cServ['xDescServ'] ?? null, $serv['xDescServ'] ?? null)), 1300),
            'issqnNaoSujeito' => $tribISSQN === '4',
            'tribISSQN' => self::TRIBUTACAO_ISSQN[$tribISSQN] ?? self::str($tribISSQN),
            'localIncid' => $this->localDeIncidencia($infNFSe, $tribMun),
            'regEspTrib' => self::cortar(self::REGIME_ESPECIAL[self::texto($regTrib['regEspTrib'] ?? null)] ?? self::str($regTrib['regEspTrib'] ?? null), 27),
            'tpImunidade' => self::cortar(self::IMUNIDADE[self::texto($tribMun['tpImunidade'] ?? null)] ?? self::str($tribMun['tpImunidade'] ?? null), 40),
            'tpSusp' => self::cortar(self::SUSPENSAO[self::texto($exigSusp['tpSusp'] ?? null)] ?? self::str($exigSusp['tpSusp'] ?? null), 40),
            'nProcesso' => self::str($exigSusp['nProcesso'] ?? null),
            'tpBM' => self::cortar(self::BENEFICIO_MUNICIPAL[self::texto($valoresNFSe['tpBM'] ?? null)] ?? self::str($valoresNFSe['tpBM'] ?? null), 40),
            'calcBM' => self::reais(self::primeiro($valoresNFSe['vCalcBM'] ?? null, $bm['vRedBCBM'] ?? null)),
            'totDedRed' => self::reais($deducoes),
            'vDescIncondISSQN' => self::reais($vDescCondIncond['vDescIncond'] ?? null),
            'vBC' => self::reais($valoresNFSe['vBC'] ?? null),
            'pAliqAplic' => self::porcento($valoresNFSe['pAliqAplic'] ?? null),
            'tpRetISSQN' => self::RETENCAO_ISSQN[self::texto($tribMun['tpRetISSQN'] ?? null)] ?? self::str($tribMun['tpRetISSQN'] ?? null),
            'vISSQN' => self::reais($valoresNFSe['vISSQN'] ?? null),
            'vRetIRRF' => self::reais($tribFed['vRetIRRF'] ?? null),
            'vRetCP' => self::reais($tribFed['vRetCP'] ?? null),
            'vRetCSLL' => self::reais($retido ? $vRetCSLL + $vPis + $vCofins : $vRetCSLL),
            'vPis' => self::reais($retido ? 0 : $vPis),
            'vCofins' => self::reais($retido ? 0 : $vCofins),
            'exibirPisCofins' => $exibirPisCofins,
            'tpRetPisCofins' => self::cortar(self::RETENCAO_PIS_COFINS[self::texto($pisCofins['tpRetPisCofins'] ?? null)] ?? self::str($pisCofins['tpRetPisCofins'] ?? null), 35),
            'cstClass' => self::str($gIBSCBS['CST'] ?? $tribIbsCbs['CST'] ?? null).' / '.self::str($gIBSCBS['cClassTrib'] ?? $tribIbsCbs['cClassTrib'] ?? null),
            'indOpLocal' => self::cortar(self::str($ibscbs['cIndOp'] ?? null).' / '.self::str($ibscbs['cLocalidadeIncid'] ?? null).' / '.self::str($ibscbs['xLocalidadeIncid'] ?? null), 56),
            'exclRedBC' => self::reais($exclusoes),
            'vBCIbs' => self::reaisEstrito($valoresIbsCbs['vBC'] ?? null),
            'redAliq' => self::porcentoEstrito($ibsUf['pRedAliqUF'] ?? null).' / '.self::porcentoEstrito($ibsMun['pRedAliqMun'] ?? null).' / '.self::porcentoEstrito($ibsFed['pRedAliqCBS'] ?? null),
            'aliqIbs' => self::porcentoEstrito($ibsUf['pIBSUF'] ?? null).' / '.self::porcentoEstrito($ibsMun['pIBSMun'] ?? null),
            'pAliqEfetMun' => self::porcentoEstrito($ibsMun['pAliqEfetMun'] ?? null),
            'vIBSMun' => self::reaisEstrito(self::grupo($gIBS, 'gIBSMunTot')['vIBSMun'] ?? null),
            'pAliqEfetUF' => self::porcentoEstrito($ibsUf['pAliqEfetUF'] ?? null),
            'vIBSUF' => self::reaisEstrito(self::grupo($gIBS, 'gIBSUFTot')['vIBSUF'] ?? null),
            'vIBSTot' => self::reaisEstrito($gIBS['vIBSTot'] ?? null),
            'pCBS' => self::porcentoEstrito($ibsFed['pCBS'] ?? null),
            'pAliqEfetCBS' => self::porcentoEstrito($ibsFed['pAliqEfetCBS'] ?? null),
            'vCBS' => self::reaisEstrito($gCBS['vCBS'] ?? null),
            'vServ' => self::reais($vServPrest['vServ'] ?? null),
            'vDescIncond' => self::reais($vDescCondIncond['vDescIncond'] ?? null),
            'vDescCond' => self::reais($vDescCondIncond['vDescCond'] ?? null),
            'vTotalRet' => self::reais($valoresNFSe['vTotalRet'] ?? null),
            'vLiq' => self::reais($valoresNFSe['vLiq'] ?? null),
            'totIbsCbs' => self::reais(self::numero($gIBS['vIBSTot'] ?? null) + self::numero($gCBS['vCBS'] ?? null)),
            'vTotNF' => self::reais($totCIBS['vTotNF'] ?? null),
            'infoCompl' => self::cortar($this->informacoesComplementares($infNFSe, $infDPS, $serv, $ibscbs, $trib, $valoresNFSe), 2000),
            'canhotNumChave' => "{$nNFSe} / {$chave}",
            'homologacao' => $tpAmb === '2',
        ];
    }

    /**
     * O XML como arrays aninhados, do jeito do fast-xml-parser do original:
     * sem prefixo de namespace, atributos em "@_nome", textos sem espaços nas
     * pontas e sempre como string. Num nome repetido fica o primeiro.
     *
     * @return array<string, mixed>
     */
    private function paraArray(string $xml): array
    {
        // O original troca o "&" solto por "&amp;": há prefeitura que manda
        // XML assim.
        $xml = preg_replace('/&(?!amp;|lt;|gt;|quot;|apos;|#\d+;|#x[0-9a-fA-F]+;)/', '&amp;', $xml);

        $documento = new DOMDocument;
        if (trim((string) $xml) === '' || ! @$documento->loadXML((string) $xml, LIBXML_NONET) || ! $documento->documentElement) {
            throw new InvalidArgumentException('O XML da NFS-e não pôde ser lido.');
        }

        return [$documento->documentElement->localName => $this->elemento($documento->documentElement)];
    }

    /** @return array<string, mixed>|string */
    private function elemento(DOMElement $no): array|string
    {
        $filhos = [];
        foreach ($no->attributes ?? [] as $atributo) {
            $filhos['@_'.$atributo->localName] = $atributo->value;
        }

        $temElemento = false;
        foreach ($no->childNodes as $filho) {
            if ($filho instanceof DOMElement) {
                $temElemento = true;
                $filhos[$filho->localName] ??= $this->elemento($filho);
            }
        }

        if (! $temElemento) {
            $texto = trim($no->textContent);

            return $filhos === [] ? $texto : $filhos + ['#text' => $texto];
        }

        return $filhos;
    }

    /**
     * Os municípios que o XML nomeia, pelo código: o do emitente, o da
     * prestação e o de incidência. A tabela do IBGE vem antes do nome do XML,
     * como no original; por isso o prestador sai "SANTA MARIA DE JETIBÁ".
     *
     * @param  array<string, mixed>  $infNFSe
     * @param  array<string, mixed>  $infDPS
     * @param  array<string, mixed>  $emit
     */
    private function montarMunicipios(array $infNFSe, array $infDPS, array $emit): void
    {
        $resolver = function (string $codigo, string $nomeNoXml, string $ufNoXml = ''): array {
            $ibge = self::tabelaIbge()[$codigo] ?? null;

            return $ibge !== null && $ibge[0] !== ''
                ? ['xMun' => $ibge[0], 'uf' => $ibge[1]]
                : ['xMun' => $nomeNoXml, 'uf' => $ufNoXml !== '' ? $ufNoXml : self::uf($codigo)];
        };

        $enderecoDoEmitente = self::grupo($emit, 'enderNac');
        if (($codigo = self::texto($enderecoDoEmitente['cMun'] ?? null)) !== '') {
            $this->municipios[$codigo] = $resolver(
                $codigo,
                self::texto(self::primeiro($infNFSe['xLocEmi'] ?? null, $enderecoDoEmitente['xMun'] ?? null)),
                self::texto($enderecoDoEmitente['UF'] ?? null),
            );
        }

        $locPrest = self::grupo(self::grupo($infDPS, 'serv'), 'locPrest');
        if (($codigo = self::texto($locPrest['cLocPrestacao'] ?? null)) !== '') {
            $this->municipios[$codigo] = $resolver($codigo, self::texto($infNFSe['xLocPrestacao'] ?? null));
        }

        if (($codigo = self::texto($infNFSe['cLocIncid'] ?? null)) !== '') {
            $this->municipios[$codigo] = $resolver($codigo, self::texto($infNFSe['xLocIncid'] ?? null));
        }
    }

    /**
     * @param  array<string, mixed>  $pessoa
     * @return array{municipioUf: string, ibgeCep: string, endereco: string}
     */
    private function endereco(array $pessoa): array
    {
        $end = isset($pessoa['end']) ? self::grupo($pessoa, 'end') : null;
        $endNac = isset($end['endNac']) ? self::grupo($end, 'endNac') : (isset($pessoa['enderNac']) ? self::grupo($pessoa, 'enderNac') : null);
        $endExt = isset($end['endExt']) ? self::grupo($end, 'endExt') : null;

        $municipioUf = self::TRACO;
        $ibgeCep = self::TRACO;

        if ($endNac !== null) {
            $codigo = self::texto($endNac['cMun'] ?? null);
            $uf = self::primeiro(self::texto(self::primeiro($endNac['UF'] ?? null, $end['UF'] ?? null)), $this->municipios[$codigo]['uf'] ?? null, self::uf($codigo)) ?? '';
            $nome = self::primeiro($this->municipios[$codigo]['xMun'] ?? null, $endNac['xMun'] ?? null, $codigo) ?? '';
            if ($codigo !== '') {
                $cep = self::texto($endNac['CEP'] ?? null);
                $municipioUf = "{$nome} / {$uf}";
                $ibgeCep = "{$codigo} / ".($cep !== '' ? self::cep($cep) : self::TRACO);
            }
        } elseif ($endExt !== null) {
            $municipioUf = self::str($endExt['xCidade'] ?? null);
            $ibgeCep = self::str($endExt['cEndPost'] ?? null);
        }

        $fontes = array_filter([$end, $endNac, $endExt], fn ($fonte) => is_array($fonte) && $fonte !== []);
        $partes = [];
        foreach (['xLgr', 'nro', 'xCpl', 'xBairro'] as $campo) {
            foreach ($fontes as $fonte) {
                if (is_string($fonte[$campo] ?? null) && $fonte[$campo] !== '') {
                    $partes[] = $fonte[$campo];
                    break;
                }
            }
        }

        return [
            'municipioUf' => $municipioUf,
            'ibgeCep' => $ibgeCep,
            'endereco' => $partes !== [] ? self::cortar(implode(', ', $partes), 80) : self::TRACO,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $pessoa
     * @return array<string, string>|null
     */
    private function pessoa(?array $pessoa): ?array
    {
        if ($pessoa === null) {
            return null;
        }

        $endereco = $this->endereco($pessoa);

        return [
            'doc' => $this->documento($pessoa),
            'IM' => self::str($pessoa['IM'] ?? null),
            'fone' => self::str($pessoa['fone'] ?? null),
            'xNome' => self::cortar(self::str($pessoa['xNome'] ?? null), 80),
            'municipioUf' => self::cortar($endereco['municipioUf'], 37),
            'ibgeCep' => $endereco['ibgeCep'],
            'endereco' => $endereco['endereco'],
            'email' => self::cortar(self::str($pessoa['email'] ?? null), 80),
        ];
    }

    /** @param  array<string, mixed>  $pessoa */
    private function documento(array $pessoa): string
    {
        if (self::texto($pessoa['CNPJ'] ?? null) !== '') {
            return self::cnpj(self::texto($pessoa['CNPJ']));
        }
        if (self::texto($pessoa['CPF'] ?? null) !== '') {
            return self::cpf(self::texto($pessoa['CPF']));
        }

        return self::str($pessoa['NIF'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $infNFSe
     * @param  array<string, mixed>  $tribMun
     */
    private function localDeIncidencia(array $infNFSe, array $tribMun): string
    {
        $codigo = self::texto($infNFSe['cLocIncid'] ?? null);
        $nome = self::texto($infNFSe['xLocIncid'] ?? null);
        if ($nome === '' && $codigo !== '') {
            $nome = $this->municipios[$codigo]['xMun'] ?? '';
        }

        $partes = [$nome !== '' ? self::str($nome) : self::TRACO];
        if (($uf = self::primeiro($this->municipios[$codigo]['uf'] ?? null, self::uf($codigo))) !== null) {
            $partes[] = $uf;
        }
        if (($pais = self::texto($tribMun['cPaisResult'] ?? null)) !== '') {
            $partes[] = $pais;
        }

        return self::cortar(implode(' / ', $partes), 42);
    }

    /**
     * As informações complementares, na ordem e com os rótulos do original.
     *
     * @param  array<string, mixed>  $infNFSe
     * @param  array<string, mixed>  $infDPS
     * @param  array<string, mixed>  $serv
     * @param  array<string, mixed>  $ibscbs
     * @param  array<string, mixed>  $trib
     * @param  array<string, mixed>  $valoresNFSe
     */
    private function informacoesComplementares(array $infNFSe, array $infDPS, array $serv, array $ibscbs, array $trib, array $valoresNFSe): string
    {
        $infoCompl = isset($serv['infoCompl']) ? self::grupo($serv, 'infoCompl')
            : (isset(self::grupo($infNFSe, 'serv')['infoCompl']) ? self::grupo(self::grupo($infNFSe, 'serv'), 'infoCompl') : self::grupo($infNFSe, 'infoCompl'));

        $partes = [];
        $juntar = function (string $rotulo, mixed $valor) use (&$partes): void {
            if (($valor = self::str($valor)) !== self::TRACO) {
                $partes[] = "{$rotulo}: {$valor}";
            }
        };

        $juntar('Inf. Cont.', $infoCompl['xInfComp'] ?? null);
        $juntar('NFS-e Subst.', self::grupo($infDPS, 'subst')['chSubstda'] ?? null);
        $juntar('Doc. Ref.', $infDPS['docRef'] ?? null);
        $juntar('Cod. Obra', self::grupo($serv, 'obra')['cObra'] ?? null);
        $juntar('Insc. Imob.', self::grupo($ibscbs, 'imovel')['inscImobFisc'] ?? null);
        $juntar('Cod. Evt.', self::grupo($serv, 'atvEvento')['idAtvEvt'] ?? null);
        $juntar('Doc. Tec.', $infDPS['idDocTec'] ?? null);
        $juntar('Núm. Ped.', $infoCompl['xPed'] ?? null);
        $juntar('Item Ped.', $infoCompl['xItemPed'] ?? null);
        $juntar('Inf. A. T. Mun.', $infoCompl['xOutInf'] ?? null);

        $totTrib = isset($trib['totTrib']) ? self::grupo($trib, 'totTrib') : self::grupo(self::grupo($valoresNFSe, 'trib'), 'totTrib');
        $vTotTrib = self::grupo($totTrib, 'vTotTrib');
        $pTotTrib = self::grupo($totTrib, 'pTotTrib');
        if (self::primeiro($vTotTrib['vTotTribFed'] ?? null, $pTotTrib['pTotTribFed'] ?? null) !== null) {
            $total = fn (string $esfera) => self::texto($vTotTrib["vTotTrib{$esfera}"] ?? null) !== ''
                ? self::reaisEstrito($vTotTrib["vTotTrib{$esfera}"])
                : self::porcentoEstrito($pTotTrib["pTotTrib{$esfera}"] ?? null);
            $partes[] = sprintf('Totais Aproximados dos Tributos cfe. Lei nº 12.741/2012: Federais: %s ; Estaduais: %s ; Municipais: %s', $total('Fed'), $total('Est'), $total('Mun'));
        }

        return implode(' | ', $partes);
    }

    /** @return array<string, array{0: string, 1: string}> */
    private static function tabelaIbge(): array
    {
        return self::$tabelaIbge ??= require resource_path('danfse/municipios.php');
    }

    /**
     * Um grupo do XML, ou vazio se ausente ou se veio como texto.
     *
     * @param  array<string, mixed>  $pai
     * @return array<string, mixed>
     */
    private static function grupo(array $pai, string $nome): array
    {
        return is_array($pai[$nome] ?? null) ? $pai[$nome] : [];
    }

    /** O primeiro valor preenchido, como o `||` do original para textos. */
    private static function primeiro(mixed ...$valores): mixed
    {
        foreach ($valores as $valor) {
            if ($valor !== null && $valor !== '' && $valor !== []) {
                return $valor;
            }
        }

        return null;
    }

    private static function texto(mixed $valor): string
    {
        return is_string($valor) ? trim($valor) : (is_int($valor) || is_float($valor) ? (string) $valor : '');
    }

    private static function str(mixed $valor): string
    {
        $texto = self::texto($valor);

        return $texto !== '' ? $texto : self::TRACO;
    }

    private static function numero(mixed $valor): float
    {
        $texto = is_float($valor) || is_int($valor) ? (string) $valor : self::texto($valor);

        return is_numeric($texto) ? (float) $texto : 0.0;
    }

    private static function opcional(mixed $valor): ?float
    {
        $texto = self::texto($valor);

        return $texto !== '' && is_numeric($texto) ? (float) $texto : null;
    }

    /** Zero vira "-": nos campos somados, zero é "nada a mostrar". */
    private static function reais(mixed $valor): string
    {
        $numero = self::numero($valor);

        return $numero == 0 ? self::TRACO : self::moeda($numero);
    }

    /** Campo lido direto do XML: zero é valor de verdade, ausente é "-". */
    private static function reaisEstrito(mixed $valor): string
    {
        return self::texto($valor) === '' ? self::TRACO : self::moeda(self::numero($valor));
    }

    private static function porcento(mixed $valor): string
    {
        $numero = self::numero($valor);

        return $numero == 0 ? self::TRACO : self::decimal($numero).'%';
    }

    private static function porcentoEstrito(mixed $valor): string
    {
        return self::texto($valor) === '' ? self::TRACO : self::decimal(self::numero($valor)).'%';
    }

    /** "R$ 3.246,00", com o espaço não separável do toLocaleString pt-BR. */
    private static function moeda(float $numero): string
    {
        return ($numero < 0 ? '-' : '').'R$'.self::NBSP.number_format(abs($numero), 2, ',', '.');
    }

    /** De 2 a 4 casas, como o toLocaleString pt-BR do original. */
    private static function decimal(float $numero): string
    {
        [$inteiro, $fracao] = explode(',', number_format($numero, 4, ',', '.'));

        return $inteiro.','.str_pad(rtrim($fracao, '0'), 2, '0');
    }

    private static function cnpj(string $bruto): string
    {
        $limpo = strtoupper((string) preg_replace('/[^0-9A-Za-z]/', '', $bruto));

        return preg_match('/^[0-9A-Z]{12}\d{2}$/', $limpo)
            ? substr($limpo, 0, 2).'.'.substr($limpo, 2, 3).'.'.substr($limpo, 5, 3).'/'.substr($limpo, 8, 4).'-'.substr($limpo, 12)
            : $bruto;
    }

    private static function cpf(string $bruto): string
    {
        $digitos = (string) preg_replace('/\D/', '', $bruto);

        return strlen($digitos) === 11
            ? substr($digitos, 0, 3).'.'.substr($digitos, 3, 3).'.'.substr($digitos, 6, 3).'-'.substr($digitos, 9)
            : $bruto;
    }

    private static function caepf(string $bruto): ?string
    {
        $digitos = (string) preg_replace('/\D/', '', $bruto);

        return strlen($digitos) === 14
            ? substr($digitos, 0, 3).'.'.substr($digitos, 3, 3).'.'.substr($digitos, 6, 3).'/'.substr($digitos, 9, 3).'-'.substr($digitos, 12)
            : null;
    }

    private static function cep(string $bruto): string
    {
        $digitos = (string) preg_replace('/\D/', '', $bruto);

        return strlen($digitos) === 8 ? substr($digitos, 0, 2).'.'.substr($digitos, 2, 3).'-'.substr($digitos, 5) : $bruto;
    }

    private static function data(mixed $valor): string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})/', self::texto($valor), $m) ? "{$m[3]}/{$m[2]}/{$m[1]}" : self::str($valor);
    }

    private static function dataHora(mixed $valor): string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})T?(\d{2}):(\d{2}):(\d{2})/', self::texto($valor), $m)
            ? "{$m[3]}/{$m[2]}/{$m[1]} {$m[4]}:{$m[5]}:{$m[6]}"
            : self::str($valor);
    }

    private static function cortar(string $texto, int $maximo): string
    {
        return $texto === self::TRACO || mb_strlen($texto) <= $maximo ? $texto : mb_substr($texto, 0, $maximo - 3).'...';
    }

    private static function uf(string $codigo): ?string
    {
        return self::UF_DO_CODIGO[substr($codigo, 0, 2)] ?? null;
    }
}

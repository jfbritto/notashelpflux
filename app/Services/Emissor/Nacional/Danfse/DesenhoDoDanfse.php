<?php

namespace App\Services\Emissor\Nacional\Danfse;

use App\Services\Emissor\Nacional\Danfse\TextoDoDanfse as Texto;

/**
 * A página do DANFSe, no leiaute da Notaas (NT 008 v1.02, A4 retrato).
 *
 * As medidas saem dos PDFs que a Notaas gera desde 05/12/2026 (Typst e
 * Liberation Sans), conferidas nas notas 72 e 73 da HelpFlux: a mesma grade
 * de quatro colunas iguais, o mesmo recuo das células (2,5 pt dos lados e
 * 2 pt em cima e embaixo), 1,5 pt entre rótulo e valor e a entrelinha de
 * 0,35 em. A estrutura (blocos, rótulos, quando um bloco vira uma linha de
 * supressão) é a do builder.ts do @notaas/danfse-viewer, MIT. Onde as notas
 * de referência não mostram o caso (descrição longa, informações
 * complementares preenchidas, homologação, marca d'água), seguimos o mesmo
 * modelo e o CSS do builder.
 */
final class DesenhoDoDanfse
{
    private const MM = 72 / 25.4;

    private const FOLHA_LARGURA = 210 * self::MM;

    private const FOLHA_ALTURA = 297 * self::MM;

    /** A borda de 1 pt fica a 6 mm da beira da folha... */
    private const BORDA = 6 * self::MM;

    /** ...e o formulário começa 1,5 mm para dentro dela. */
    private const X0 = 7.5 * self::MM;

    private const X1 = self::FOLHA_LARGURA - self::X0;

    private const COLUNA = (self::X1 - self::X0) / 4;

    private const RECUO_X = 2.5;

    private const RECUO_Y = 2.0;

    /** Entre o rótulo e o valor da célula. */
    private const VAO = 1.5;

    /** Em em do tamanho do parágrafo; 2,45 pt quando o parágrafo mistura tamanhos. */
    private const ENTRELINHA = 0.35;

    private const ENTRELINHA_MISTA = 2.45;

    /** A faixa do cabeçalho tem 12 mm, mas o conteúdo centra 2,044 pt acima do meio dela. */
    private const CABECALHO = 12 * self::MM;

    private const CENTRO_DO_CABECALHO = (self::CABECALHO - 4.088) / 2;

    /** A linha de supressão ("... NÃO IDENTIFICADO NA NFS-e") tem altura fixa. */
    private const SUPRESSAO = 12.07085;

    /** Do fim das informações complementares ao canhoto. */
    private const ANTES_DO_CANHOTO = 17.26556;

    private const CINZA = [242 / 255, 242 / 255, 242 / 255];

    /** Preto num canal só: vai no espaço cinza do PDF, como o do Typst. */
    private const PRETO = [0];

    private const GRAFITE = [68 / 255, 68 / 255, 68 / 255];

    private const VERMELHO = [227 / 255, 6 / 255, 19 / 255];

    /**
     * O texto ao lado do QR, nas linhas da Notaas: o Typst quebra o texto
     * justificado pelo parágrafo inteiro e encolhe os espaços das duas
     * primeiras (a largura natural delas passa da coluna).
     */
    private const TEXTO_DO_QR = [
        'A autenticidade desta NFS-e pode ser verificada ',
        'pela leitura deste código QR ou pela consulta da ',
        'chave de acesso no portal nacional da NFS-e',
    ];

    private float $y = self::X0;

    private float $fim = 0.0;

    private float $linhaDoCabecalho = 0.0;

    /** @var array{0: float, 1: float, 2: float, 3: float} */
    private array $logo = [0, 0, 0, 0];

    /** @var array{0: float, 1: float, 2: float} */
    private array $posicaoDoQr = [0, 0, 0];

    /** @var list<array{0: float, 1: float, 2: float, 3: float, 4: array{0: float, 1: float, 2: float}}> */
    private array $fundos = [];

    /** @var list<float> */
    private array $linhasDeSecao = [];

    /** @var list<array{0: float, 1: float, 2: float, 3: float}> */
    private array $tracosDoCanhoto = [];

    /** @var list<array{0: float, 1: float, 2: string, 3: string, 4: float, 5: array{0: float, 1: float, 2: float}, 6: float, 7: float, 8: bool}> */
    private array $textos = [];

    /**
     * @param  array<string, mixed>  $dados  de DadosDoDanfse::doXml
     * @param  list<list<bool>>  $qr  a matriz do QR, linha a linha
     * @param  string|null  $marca  a marca d'água (CANCELADA, SUBSTITUÍDA)
     */
    public function __construct(
        private readonly array $dados,
        private readonly array $qr,
        private readonly ?string $marca = null,
    ) {}

    public function pdf(): string
    {
        $this->montar();

        return $this->desenhar();
    }

    /**
     * As linhas de texto já no lugar, na ordem em que vão para o PDF: para
     * conferir o leiaute sem abrir o PDF.
     *
     * @return list<array{texto: string, x: float, y: float, estilo: string, tamanho: float}>
     */
    public function textos(): array
    {
        $this->montar();

        return array_map(fn (array $t) => ['texto' => $t[2], 'x' => $t[0], 'y' => $t[1], 'estilo' => $t[3], 'tamanho' => $t[4]], $this->textos);
    }

    private function montar(): void
    {
        if ($this->fim > 0) {
            return;
        }

        $d = $this->dados;

        $this->cabecalho();
        $this->identificacao();
        $this->prestador();
        $this->pessoa('Tomador / Adquirente', $d['tomador'], 'TOMADOR/ADQUIRENTE DA OPERAÇÃO NÃO IDENTIFICADO NA NFS-e');
        if ($d['destinatarioIgualTomador']) {
            $this->supressao('O DESTINATÁRIO É O PRÓPRIO TOMADOR/ADQUIRENTE DA OPERAÇÃO');
        } else {
            $this->pessoa('Destinatário da Operação', $d['destinatario'], 'DESTINATÁRIO DA OPERAÇÃO NÃO IDENTIFICADO NA NFS-e', comInscricao: false);
        }
        $this->pessoa('Intermediário da Operação', $d['intermediario'], 'INTERMEDIÁRIO DA OPERAÇÃO NÃO IDENTIFICADO NA NFS-e');
        $this->servico();
        $this->issqn();
        $this->federal();
        $this->ibsCbs();
        $this->valorTotal();
        $this->informacoes();
        $this->canhoto();
    }

    private function cabecalho(): void
    {
        $d = $this->dados;
        $topo = $this->y;
        $centro = $topo + self::CENTRO_DO_CABECALHO;
        $largura = self::X1 - self::X0;
        $this->fundos[] = [self::X0, $topo, self::X1, $topo + self::CABECALHO, self::CINZA];

        // Três colunas de 25%, 43% e 32%, com 3 pt de recuo; o logo ocupa a
        // primeira inteira.
        $larguraDoLogo = self::COLUNA - 6;
        $alturaDoLogo = $larguraDoLogo * 389 / 1920;
        $this->logo = [self::X0 + 3, $centro - $alturaDoLogo / 2, $larguraDoLogo, $alturaDoLogo];

        $titulo = [['DANFSe v2.0', Texto::NEGRITO, 10, self::PRETO], ['Documento Auxiliar da NFS-e', Texto::REGULAR, 8, self::PRETO]];
        if ($d['homologacao']) {
            $titulo[] = ['NFS-e SEM VALIDADE JURÍDICA', Texto::NEGRITO, 9, self::VERMELHO];
        }
        $this->paragrafoMisto($titulo, self::X0 + 0.25 * $largura + 3, self::X0 + 0.68 * $largura - 3, $centro, centrado: true);

        $ambiente = [];
        if ($d['cTribNac'] !== '99') {
            $ambiente[] = [$d['municipio'], Texto::NEGRITO, 8, self::PRETO];
        }
        $ambiente[] = ['Ambiente Gerador: '.$d['ambGer'], Texto::REGULAR, 6, self::PRETO];
        $ambiente[] = ['Tipo de Ambiente: '.$d['tpAmb'], Texto::REGULAR, 6, self::PRETO];
        $this->paragrafoMisto($ambiente, self::X0 + 0.68 * $largura + 3, self::X1 - 3, $centro, centrado: false);

        $this->y = $this->linhaDoCabecalho = $topo + self::CABECALHO;
    }

    /**
     * A chave, os números e as datas, com o QR na quarta coluna ocupando as
     * quatro linhas; o que o QR passar delas vai para a última.
     */
    private function identificacao(): void
    {
        $d = $this->dados;
        $topo = $this->y;
        $campo = fn (int $coluna, string $rotulo, string $valor, string $estilo = Texto::REGULAR, bool $fundo = false) => $this->celula($coluna, 1, [[$rotulo, Texto::NEGRITO, 6.2], [$valor, $estilo, 7]], $fundo);

        $linhas = [
            [$this->celula(0, 3, [['CHAVE DE ACESSO DA NFS-E', Texto::NEGRITO, 6.2], [$d['chaveAcesso'], Texto::REGULAR, 7.5, 0.3]])],
            [$campo(0, 'NÚMERO DA NFS-E', $d['nNFSe']), $campo(1, 'COMPETÊNCIA DA NFS-E', $d['dCompet']), $campo(2, 'DATA E HORA DA EMISSÃO DA NFS-E', $d['dhProc'])],
            [$campo(0, 'NÚMERO DA DPS', $d['nDPS']), $campo(1, 'SÉRIE DA DPS', $d['serie']), $campo(2, 'DATA E HORA DA EMISSÃO DA DPS', $d['dhEmi'])],
            [$campo(0, 'EMITENTE DA NFS-E', $d['tpEmit'], Texto::NEGRITO, fundo: true), $campo(1, 'SITUAÇÃO DA NFS-E', $d['cStat']), $campo(2, 'FINALIDADE', $d['finNFSe'])],
        ];

        // A célula do QR: 3 mm, o QR de 15,2 mm, 1 mm e a entrelinha, o texto
        // de 6 pt justificado (a última linha centrada) e 1 mm.
        $lado = 15.2 * self::MM;
        $larguraDoTexto = self::COLUNA - 4 * self::MM;
        $textoDoQr = self::TEXTO_DO_QR;
        $alturaDoTexto = count($textoDoQr) * Texto::altura(Texto::REGULAR, 6) + (count($textoDoQr) - 1) * self::ENTRELINHA_MISTA;
        $alturaDoQr = 3 * self::MM + $lado + self::MM + self::ENTRELINHA_MISTA + $alturaDoTexto + self::MM;

        $alturas = array_map($this->alturaDaLinha(...), $linhas);
        $alturas[3] = max($alturas[3], $alturaDoQr - $alturas[0] - $alturas[1] - $alturas[2]);
        foreach ($linhas as $i => $linha) {
            $this->colocarLinha($linha, $alturas[$i]);
        }

        $esquerda = self::X0 + 3 * self::COLUNA;
        $meio = $esquerda + self::COLUNA / 2;
        $this->posicaoDoQr = [$meio - $lado / 2, $topo + 3 * self::MM, $lado];

        $base = $topo + 3 * self::MM + $lado + self::MM + self::ENTRELINHA_MISTA + Texto::ascendente(6);
        foreach ($textoDoQr as $i => $linha) {
            $medida = rtrim($linha, ' ');
            if ($i === count($textoDoQr) - 1) {
                $this->textos[] = [$meio - Texto::largura($medida, Texto::REGULAR, 6) / 2, $base, $linha, Texto::REGULAR, 6, self::PRETO, 0.0, 0.0, true];
            } else {
                $extra = ($larguraDoTexto - Texto::largura($medida, Texto::REGULAR, 6)) / max(1, substr_count($medida, ' '));
                $this->textos[] = [$esquerda + 2 * self::MM, $base, $linha, Texto::REGULAR, 6, self::PRETO, 0.0, $extra, true];
            }
            $base += Texto::passo(Texto::REGULAR, 6, self::ENTRELINHA_MISTA);
        }
    }

    private function prestador(): void
    {
        $p = $this->dados['prestador'];

        // Com CAEPF, ele divide a célula da inscrição municipal.
        $caepf = ($p['CAEPF'] ?? null) && $p['CAEPF'] !== '-' ? $p['CAEPF'] : '';
        $inscricao = $caepf === ''
            ? $this->campo(2, 1, 'Indicador Municipal (Inscrição)', $p['IM'])
            : $this->campo(2, 1, 'Indicador Municipal (Inscrição) / CAEPF', $p['IM'] && $p['IM'] !== '-' ? "{$p['IM']} · CAEPF: {$caepf}" : "CAEPF: {$caepf}");

        $this->colocarLinha([$this->titulo('Prestador / Fornecedor'), $this->campo(1, 1, 'CNPJ / CPF / NIF', $p['doc']), $inscricao, $this->campo(3, 1, 'Telefone', $p['fone'])], abreSecao: true);
        $this->colocarLinha([$this->campo(0, 2, 'Nome / Nome Empresarial', $p['xNome']), $this->campo(2, 1, 'Município / Sigla UF', $p['municipioUf']), $this->campo(3, 1, 'Código IBGE / CEP', $p['ibgeCep'])]);
        $this->colocarLinha([$this->campo(0, 2, 'Endereço', $p['endereco']), $this->campo(2, 2, 'E-mail', $p['email'])]);
        $this->colocarLinha([$this->campo(0, 2, 'Simples Nacional na Data de Competência', $p['opSimpNac']), $this->campo(2, 2, 'Regime de Apuração Tributária pelo SN', $p['regApTribSN'])]);
    }

    /** @param  array<string, string>|null  $pessoa */
    private function pessoa(string $titulo, ?array $pessoa, string $supressao, bool $comInscricao = true): void
    {
        if ($pessoa === null) {
            $this->supressao($supressao);

            return;
        }

        $this->colocarLinha([
            $this->titulo($titulo),
            $this->campo(1, 1, 'CNPJ / CPF / NIF', $pessoa['doc']),
            $comInscricao ? $this->campo(2, 1, 'Indicador Municipal (Inscrição)', $pessoa['IM']) : $this->celula(2, 1, []),
            $this->campo(3, 1, 'Telefone', $pessoa['fone']),
        ], abreSecao: true);
        $this->colocarLinha([$this->campo(0, 2, 'Nome / Nome Empresarial', $pessoa['xNome']), $this->campo(2, 1, 'Município / Sigla UF', $pessoa['municipioUf']), $this->campo(3, 1, 'Código IBGE / CEP', $pessoa['ibgeCep'])]);
        $this->colocarLinha([$this->campo(0, 2, 'Endereço', $pessoa['endereco']), $this->campo(2, 2, 'E-mail', $pessoa['email'])]);
    }

    private function servico(): void
    {
        $d = $this->dados;
        $this->colocarLinha([
            $this->titulo('Serviço Prestado'),
            $this->campo(1, 1, 'Código de Tributação Nacional / Municipal', $d['codTrib']),
            $this->campo(2, 1, 'Código da NBS', $d['cNBS']),
            $this->campo(3, 1, 'Local da Prestação / Sigla UF / País', $d['localPrestacao']),
        ], abreSecao: true);
        $this->colocarLinha([$this->celula(0, 4, [[$d['descCodTrib'], Texto::REGULAR, 6]])]);
        // A descrição leva 9 mm abaixo do texto, nas duas notas de referência.
        $this->colocarLinha([$this->celula(0, 4, [['Descrição do Serviço', Texto::NEGRITO, 6], [$d['xDescServ'], Texto::REGULAR, 6.5]], extra: 9 * self::MM)]);
    }

    private function issqn(): void
    {
        $d = $this->dados;
        if ($d['issqnNaoSujeito']) {
            $this->supressao('TRIBUTAÇÃO MUNICIPAL (ISSQN) - OPERAÇÃO NÃO SUJEITA AO ISSQN');

            return;
        }

        $this->colocarLinha([
            $this->titulo('Tributação Municipal (ISSQN)'),
            $this->campo(1, 1, 'Tipo de Tributação do ISSQN', $d['tribISSQN']),
            $this->campo(2, 2, 'Município / Sigla UF / País de Incidência do ISSQN', $d['localIncid']),
        ], abreSecao: true);
        $this->quatro(['Regime Especial de Tributação do ISSQN' => 'regEspTrib', 'Tipo de Imunidade do ISSQN' => 'tpImunidade', 'Suspensão da Exigibilidade do ISSQN' => 'tpSusp', 'Número Processo Suspensão' => 'nProcesso']);
        $this->quatro(['Benefício Municipal' => 'tpBM', 'Cálculo do BM' => 'calcBM', 'Total Deduções/Reduções' => 'totDedRed', 'Desconto Incondicionado' => 'vDescIncondISSQN']);
        $this->quatro(['BC ISSQN' => 'vBC', 'Alíquota Aplicada' => 'pAliqAplic', 'Retenção do ISSQN' => 'tpRetISSQN', 'ISSQN Apurado' => 'vISSQN']);
    }

    private function federal(): void
    {
        $d = $this->dados;
        $this->colocarLinha([
            $this->titulo('Tributação Federal (Exceto CBS)'),
            $this->campo(1, 1, 'IRRF', $d['vRetIRRF']),
            $this->campo(2, 1, 'Contribuição Previdenciária - Retida', $d['vRetCP']),
            $this->campo(3, 1, 'Contribuições Sociais - Retidas', $d['vRetCSLL']),
        ], abreSecao: true);
        if ($d['exibirPisCofins']) {
            $this->colocarLinha([
                $this->campo(0, 1, 'PIS - Débito Apuração Própria', $d['vPis']),
                $this->campo(1, 1, 'COFINS - Débito Apuração Própria', $d['vCofins']),
                $this->campo(2, 2, 'Descrição Contribuições Sociais - Retidas', $d['tpRetPisCofins']),
            ]);
        }
    }

    private function ibsCbs(): void
    {
        $d = $this->dados;
        $this->colocarLinha([
            $this->titulo('Tributação IBS / CBS'),
            $this->campo(1, 1, 'CST / cClassTrib', $d['cstClass']),
            $this->campo(2, 2, 'Indicador de Operação / Código IBGE Incidência / Município Incidência / UF', $d['indOpLocal']),
        ], abreSecao: true);
        $this->quatro(['Exclusões e Reduções da Base de Cálculo' => 'exclRedBC', 'Base de Cálculo Após Exclusões e Reduções' => 'vBCIbs', 'Reduções da Alíquota IBS / Reduções da Alíquota CBS' => 'redAliq', 'Alíquota IBS UF / IBS Municipal' => 'aliqIbs']);
        $this->quatro(['Alíquota Efetiva Municipal – IBS' => 'pAliqEfetMun', 'Valor Apurado Municipal – IBS' => 'vIBSMun', 'Alíquota Efetiva Estadual – IBS' => 'pAliqEfetUF', 'Valor Apurado Estadual – IBS' => 'vIBSUF']);
        $this->quatro(['Valor Total Apurado – IBS' => 'vIBSTot', 'Alíquota – CBS' => 'pCBS', 'Alíquota Efetiva – CBS' => 'pAliqEfetCBS', 'Valor Total Apurado – CBS' => 'vCBS']);
    }

    private function valorTotal(): void
    {
        $d = $this->dados;
        $this->colocarLinha([
            $this->titulo('Valor Total da NFS-e'),
            $this->campo(1, 1, 'Valor da Operação / Serviço', $d['vServ'], Texto::NEGRITO),
            $this->campo(2, 1, 'Desconto Incondicionado', $d['vDescIncond']),
            $this->campo(3, 1, 'Desconto Condicionado', $d['vDescCond']),
        ], abreSecao: true);
        $this->colocarLinha([
            $this->campo(0, 1, 'Total das Retenções (ISSQN / Federais)', $d['vTotalRet']),
            $this->campo(1, 1, 'Valor Líquido da NFS-e', $d['vLiq'], Texto::NEGRITO),
            $this->campo(2, 1, 'Total do IBS/CBS', $d['totIbsCbs']),
            $this->campo(3, 1, 'Valor Líquido + IBS/CBS', $d['vTotNF'], Texto::NEGRITO, fundo: true),
        ]);
    }

    /** O título numa linha cinza inteira e o texto com 20 mm no mínimo. */
    private function informacoes(): void
    {
        $this->colocarLinha([$this->celula(0, 4, [['INFORMAÇÕES COMPLEMENTARES', Texto::NEGRITO, 6.3]], fundo: true)], abreSecao: true);
        $texto = [$this->celula(0, 4, [[$this->dados['infoCompl'], Texto::REGULAR, 6.5]])];
        $this->colocarLinha($texto, max(20 * self::MM, $this->alturaDaLinha($texto)));
    }

    /** A tira de cientificação: 8 mm, colunas de 24%, 41% e 35%. */
    private function canhoto(): void
    {
        if ($this->dados['canhotNumChave'] === '') {
            $this->fim = $this->y + 1.5 * self::MM;

            return;
        }

        $topo = $this->y + self::ANTES_DO_CANHOTO;
        $base = $topo + 8 * self::MM;
        $esquerda = self::X0 + 2;
        $direita = self::X1 - 2;
        $largura = $direita - $esquerda;
        $divisas = [$esquerda, $esquerda + 0.24 * $largura, $esquerda + 0.65 * $largura, $direita];

        foreach ($divisas as $x) {
            $this->tracosDoCanhoto[] = [$x, $topo - 0.25, $x, $base + 0.25];
        }
        $this->tracosDoCanhoto[] = [$esquerda - 0.25, $topo, $direita + 0.25, $topo];
        $this->tracosDoCanhoto[] = [$esquerda - 0.25, $base, $direita + 0.25, $base];

        $rotulos = ['**** DATA CIENTIFICAÇÃO:', 'IDENTIFICAÇÃO E ASSINATURA', 'Nº NFS-E / CHAVE NFS-E'];
        $linhaDoRotulo = $topo + self::RECUO_Y + Texto::ascendente(5);
        foreach ($rotulos as $i => $rotulo) {
            $this->textos[] = [$divisas[$i] + 3, $linhaDoRotulo, $rotulo, Texto::NEGRITO, 5, self::PRETO, 0.0, 0.0, true];
        }
        // Rótulo e valor no mesmo parágrafo: a entrelinha é a mista.
        $linhaDoValor = $linhaDoRotulo + Texto::descendente(Texto::NEGRITO, 5) + self::ENTRELINHA_MISTA + Texto::ascendente(5.5);
        $chave = $this->dados['canhotNumChave'];
        $this->textos[] = [$divisas[2] + 3, $linhaDoValor, $chave, Texto::REGULAR, 5.5, self::PRETO, 0.0, 0.0, Texto::comKerning($chave)];

        $this->fim = $base + 2 + 1.5 * self::MM;
    }

    /** Uma linha de supressão: o bloco que não há, em itálico cinza, no meio. */
    private function supressao(string $texto): void
    {
        $topo = $this->y;
        $this->linhasDeSecao[] = $topo;
        $base = $topo + (self::SUPRESSAO - Texto::altura(Texto::ITALICO, 6.5)) / 2 + Texto::ascendente(6.5);
        $x = (self::X0 + self::X1) / 2 - Texto::largura($texto, Texto::ITALICO, 6.5) / 2;
        $this->textos[] = [$x, $base, $texto, Texto::ITALICO, 6.5, self::GRAFITE, 0.0, 0.0, true];
        $this->y = $topo + self::SUPRESSAO;
    }

    /** @param  array<string, string>  $campos  rótulo => chave em $dados */
    private function quatro(array $campos): void
    {
        $celulas = [];
        foreach (array_keys($campos) as $i => $rotulo) {
            $celulas[] = $this->campo($i, 1, $rotulo, $this->dados[$campos[$rotulo]]);
        }
        $this->colocarLinha($celulas);
    }

    /** @return array<string, mixed> */
    private function titulo(string $titulo): array
    {
        return $this->celula(0, 1, [[mb_strtoupper($titulo), Texto::NEGRITO, 6.3]], fundo: true, centrada: true);
    }

    /** @return array<string, mixed> */
    private function campo(int $coluna, int $colunas, string $rotulo, string $valor, string $estilo = Texto::REGULAR, bool $fundo = false): array
    {
        return $this->celula($coluna, $colunas, [[$rotulo, Texto::NEGRITO, 5.5], [$valor, $estilo, 7]], $fundo);
    }

    /**
     * Uma célula da grade, com os parágrafos já quebrados na largura dela.
     *
     * @param  list<array{0: string, 1: string, 2: float, 3?: float}>  $blocos  texto, estilo, tamanho e espaçamento entre letras
     * @return array<string, mixed>
     */
    private function celula(int $coluna, int $colunas, array $blocos, bool $fundo = false, bool $centrada = false, float $extra = 0.0): array
    {
        $largura = $colunas * self::COLUNA - 2 * self::RECUO_X;
        $paragrafos = [];
        $conteudo = 0.0;
        foreach ($blocos as $i => $bloco) {
            [$texto, $estilo, $tamanho] = $bloco;
            $linhas = $texto === '' ? [] : Texto::quebrar($texto, $estilo, $tamanho, $largura);
            $entrelinha = self::ENTRELINHA * $tamanho;
            $altura = count($linhas) * Texto::altura($estilo, $tamanho) + max(0, count($linhas) - 1) * $entrelinha;
            $paragrafos[] = [$linhas, $estilo, $tamanho, $bloco[3] ?? 0.0, $entrelinha, $altura, Texto::comKerning($texto)];
            $conteudo += $altura + ($i > 0 ? self::VAO : 0.0);
        }

        return compact('coluna', 'colunas', 'paragrafos', 'conteudo', 'fundo', 'centrada', 'extra');
    }

    /** @param  list<array<string, mixed>>  $celulas */
    private function alturaDaLinha(array $celulas): float
    {
        return max(array_map(fn (array $c) => $c['conteudo'] + 2 * self::RECUO_Y + $c['extra'], $celulas));
    }

    /**
     * Põe uma linha da grade em $this->y: os fundos e o texto de cada célula,
     * alinhado em cima (o título do bloco vai no meio).
     *
     * @param  list<array<string, mixed>>  $celulas
     */
    private function colocarLinha(array $celulas, ?float $altura = null, bool $abreSecao = false): void
    {
        $altura ??= $this->alturaDaLinha($celulas);
        $topo = $this->y;
        if ($abreSecao) {
            $this->linhasDeSecao[] = $topo;
        }

        foreach ($celulas as $c) {
            $x = self::X0 + $c['coluna'] * self::COLUNA;
            if ($c['fundo']) {
                $this->fundos[] = [$x, $topo, $x + $c['colunas'] * self::COLUNA, $topo + $altura, self::CINZA];
            }
            $y = $c['centrada'] ? $topo + ($altura - $c['conteudo']) / 2 : $topo + self::RECUO_Y;
            foreach ($c['paragrafos'] as [$linhas, $estilo, $tamanho, $espacamento, $entrelinha, $alturaDoParagrafo, $kerning]) {
                $base = $y + Texto::ascendente($tamanho);
                foreach ($linhas as $linha) {
                    $this->textos[] = [$x + self::RECUO_X, $base, $linha, $estilo, $tamanho, self::PRETO, $espacamento, 0.0, $kerning];
                    $base += Texto::passo($estilo, $tamanho, $entrelinha);
                }
                $y += $alturaDoParagrafo + self::VAO;
            }
        }

        $this->y = $topo + $altura;
    }

    /**
     * Um parágrafo de linhas com tamanhos diferentes (o título e o ambiente
     * do cabeçalho), centrado na altura em $centro.
     *
     * @param  list<array{0: string, 1: string, 2: float, 3: array{0: float, 1: float, 2: float}}>  $partes
     */
    private function paragrafoMisto(array $partes, float $esquerda, float $direita, float $centro, bool $centrado): void
    {
        $linhas = [];
        foreach ($partes as [$texto, $estilo, $tamanho, $cor]) {
            foreach (Texto::quebrar($texto, $estilo, $tamanho, $direita - $esquerda) as $linha) {
                $linhas[] = [$linha, $estilo, $tamanho, $cor, Texto::comKerning($texto)];
            }
        }

        $altura = (count($linhas) - 1) * self::ENTRELINHA_MISTA;
        foreach ($linhas as [, $estilo, $tamanho]) {
            $altura += Texto::altura($estilo, $tamanho);
        }

        $topo = $centro - $altura / 2;
        foreach ($linhas as [$linha, $estilo, $tamanho, $cor, $kerning]) {
            $base = $topo + Texto::ascendente($tamanho);
            $x = $centrado ? ($esquerda + $direita) / 2 - Texto::largura(rtrim($linha, ' '), $estilo, $tamanho, 0.0, $kerning) / 2 : $esquerda;
            $this->textos[] = [$x, $base, $linha, $estilo, $tamanho, $cor, 0.0, 0.0, $kerning];
            $topo = $base + Texto::descendente($estilo, $tamanho) + self::ENTRELINHA_MISTA;
        }
    }

    /** Na ordem do PDF da Notaas: borda, fundos, traços, QR e por fim o texto. */
    private function desenhar(): string
    {
        $pdf = new PdfDoDanfse;

        $pdf->contorno(self::BORDA, self::BORDA, self::FOLHA_LARGURA - self::BORDA, $this->fim, 1);
        foreach ($this->fundos as [$x0, $y0, $x1, $y1, $cor]) {
            $pdf->fundo($x0, $y0, $x1, $y1, $cor);
        }
        $pdf->traco(self::X0 - 0.25, $this->linhaDoCabecalho, self::X1 + 0.25, $this->linhaDoCabecalho, 0.5);
        $pdf->imagem(resource_path('danfse/logo-nfse.png'), ...$this->logo);
        [$x, $y, $lado] = $this->posicaoDoQr;
        $pdf->qr($this->qr, $x, $y, $lado / max(1, count($this->qr)));
        foreach ($this->linhasDeSecao as $y) {
            $pdf->traco(self::X0 + self::MM, $y, self::X1 - self::MM, $y, 0.5);
        }
        foreach ($this->tracosDoCanhoto as [$x0, $y0, $x1, $y1]) {
            $pdf->traco($x0, $y0, $x1, $y1, 0.5);
        }

        foreach ($this->textos as [$x, $y, $texto, $estilo, $tamanho, $cor, $espacamento, $extra, $kerning]) {
            $pdf->texto($x, $y, Texto::tj($texto, $estilo, $tamanho, $extra, $kerning, $espacamento), $estilo, $tamanho, $cor);
        }

        // A marca d'água: 72 pt, preto a 30%, girada 45 graus no meio da folha.
        if ($this->marca !== null) {
            $pdf->textoGirado(
                self::FOLHA_LARGURA / 2, self::FOLHA_ALTURA / 2, 45,
                Texto::largura($this->marca, Texto::REGULAR, 72), Texto::tj($this->marca, Texto::REGULAR, 72), Texto::REGULAR, 72, 0.3,
            );
        }

        return $pdf->conteudo();
    }
}

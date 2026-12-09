<?php

namespace App\Services\Emissor\Nacional\Danfse;

use tFPDF;

/**
 * O PDF do DANFSe, em pontos, numa folha A4.
 *
 * Sobre o tFPDF (UTF-8 e subconjunto da fonte embutida), com os operadores
 * escritos aqui com quatro casas: o tFPDF arredonda em duas, e o kerning
 * e o espaçamento da chave (TJ) e os módulos do QR pedem mais para a
 * nota cair no mesmo pixel da Notaas. Coordenadas com a origem no canto de
 * cima, como no Typst; a conversão para a de baixo é daqui.
 *
 * As cores vão nos mesmos espaços ICC que o Typst usa (os Compact ICC
 * Profiles, CC0, em resources/danfse/icc): preto e branco no cinza (c0),
 * o resto e o logo no sRGB (c1). Em DeviceRGB o mesmo cinza #f2f2f2 sai
 * um nível diferente no leitor. Cor de um canal é do cinza; de três, sRGB.
 */
final class PdfDoDanfse extends tFPDF
{
    public const LARGURA = 595.276;

    public const ALTURA = 841.89;

    private const FAMILIA = 'liberationsans';

    private const ESTILOS = [
        TextoDoDanfse::REGULAR => ['', 'LiberationSans-Regular.ttf'],
        TextoDoDanfse::NEGRITO => ['B', 'LiberationSans-Bold.ttf'],
        TextoDoDanfse::ITALICO => ['I', 'LiberationSans-Italic.ttf'],
    ];

    /** Nome do recurso => [perfil, canais]. */
    private const ESPACOS_DE_COR = [
        'c0' => ['sGrey-v4.icc', 1],
        'c1' => ['sRGB-v4.icc', 3],
    ];

    /** @var array<int, array{opacidade: float, objeto: ?int}> */
    private array $estadosGraficos = [];

    /** @var array<string, int> recurso => objeto do array [/ICCBased ...] */
    private array $espacosDeCor = [];

    public function __construct()
    {
        parent::__construct('P', 'pt', [self::LARGURA, self::ALTURA]);

        // As TTF ficam no repositório; o cache de métricas que o tFPDF grava
        // vai para o storage, para não sujar o checkout no servidor.
        if (! defined('_SYSTEM_TTFONTS')) {
            define('_SYSTEM_TTFONTS', resource_path('danfse/fontes').'/');
        }
        $cache = storage_path('framework/cache/danfse');
        if (! is_dir($cache.'/unifont')) {
            @mkdir($cache.'/unifont', 0775, true);
        }
        $this->fontpath = $cache.'/';

        foreach (self::ESTILOS as [$estilo, $arquivo]) {
            $this->AddFont(self::FAMILIA, $estilo, $arquivo, true);
        }

        $this->SetMargins(0, 0, 0);
        $this->SetAutoPageBreak(false);
        $this->SetCreator('notas.helpflux.com.br');
        $this->SetTitle('DANFSe v2.0', true);
        $this->AddPage();
    }

    /**
     * Uma linha de texto com a linha de base em $y.
     *
     * @param  list<string|float>  $tj  como TextoDoDanfse::tj
     * @param  list<float>  $cor
     */
    public function texto(float $x, float $y, array $tj, string $estilo, float $tamanho, array $cor = [0]): void
    {
        $this->SetFont(self::FAMILIA, self::ESTILOS[$estilo][0], $tamanho);

        $partes = [];
        foreach ($tj as $parte) {
            if (is_string($parte)) {
                foreach ($this->UTF8StringToArray($parte) as $codigo) {
                    $this->CurrentFont['subset'][$codigo] = $codigo;
                }
                $partes[] = '('.$this->_escape($this->UTF8ToUTF16BE($parte, false)).')';
            } else {
                $partes[] = $this->numero($parte);
            }
        }

        $this->_out(sprintf(
            'q %s BT /F%d %s Tf %s %s Td [%s] TJ ET Q',
            $this->cor($cor), $this->CurrentFont['i'], $this->numero($tamanho),
            $this->numero($x), $this->numero(self::ALTURA - $y), implode(' ', $partes),
        ));
    }

    /** @param  list<float>  $cor */
    public function fundo(float $x0, float $y0, float $x1, float $y1, array $cor): void
    {
        $this->_out(sprintf('q %s %s re f Q', $this->cor($cor), $this->retangulo($x0, $y0, $x1, $y1)));
    }

    public function contorno(float $x0, float $y0, float $x1, float $y1, float $espessura): void
    {
        $this->_out(sprintf('q %s %s w 0 J %s re S Q', $this->cor([0], traco: true), $this->numero($espessura), $this->retangulo($x0, $y0, $x1, $y1)));
    }

    /** Com a ponta reta do Typst: o tFPDF abre a página com a quadrada (2 J). */
    public function traco(float $x0, float $y0, float $x1, float $y1, float $espessura): void
    {
        $this->_out(sprintf(
            'q %s %s w 0 J %s %s m %s %s l S Q',
            $this->cor([0], traco: true), $this->numero($espessura),
            $this->numero($x0), $this->numero(self::ALTURA - $y0), $this->numero($x1), $this->numero(self::ALTURA - $y1),
        ));
    }

    public function imagem(string $arquivo, float $x, float $y, float $largura, float $altura): void
    {
        // Registrada como no Image do tFPDF (o canal alfa vira SMask), mas
        // desenhada aqui: o Image arredonda a posição em duas casas. Sem o
        // grupo de transparência que o tFPDF põe na página por causa do alfa:
        // o Typst não põe, e o leitor mistura as cores de outro jeito com ele.
        if (! isset($this->images[$arquivo])) {
            $info = $this->_parsepng($arquivo);
            $info['i'] = count($this->images) + 1;
            $this->images[$arquivo] = $info;
            $this->WithAlpha = false;
        }
        $this->_out(sprintf(
            'q %s 0 0 %s %s %s cm /I%d Do Q',
            $this->numero($largura), $this->numero($altura), $this->numero($x), $this->numero(self::ALTURA - $y - $altura), $this->images[$arquivo]['i'],
        ));
    }

    /**
     * O QR como o Typst desenha: fundo branco e, em cada linha, um traço da
     * largura do módulo por sequência de módulos escuros.
     *
     * @param  list<list<bool>>  $matriz
     */
    public function qr(array $matriz, float $x, float $y, float $modulo): void
    {
        $n = count($matriz);
        $tracos = [];
        foreach ($matriz as $linha => $modulos) {
            $inicio = null;
            foreach ([...$modulos, false] as $coluna => $escuro) {
                if ($escuro && $inicio === null) {
                    $inicio = $coluna;
                } elseif (! $escuro && $inicio !== null) {
                    $tracos[] = sprintf('%1$d %2$s m %3$d %2$s l', $inicio, $linha + 0.5, $coluna);
                    $inicio = null;
                }
            }
        }

        // Como o Typst: recortado no quadrado e desenhado em módulos, com a
        // escala na matriz. Em coordenadas absolutas, arredondadas, o poppler
        // suaviza as bordas dos módulos noutro pixel, e a escala com quatro
        // casas já move uma coluna no MuPDF. Preenchido e traçado (B), com o
        // traço de um módulo; só o traço aparece.
        $topo = $this->numero(self::ALTURA - $y);
        $escala = sprintf('%s 0 0 -%1$s %s %s cm', rtrim(rtrim(sprintf('%.7F', $modulo), '0'), '.'), $this->numero($x), $topo);
        $this->_out(sprintf(
            'q %1$s %2$s m %3$s %2$s l %3$s %4$s l %1$s %4$s l h W n'
            .' q %5$s %6$s 0 0 m %7$d 0 l %7$d %7$d l 0 %7$d l h f Q'
            .' q %5$s %8$s %9$s 1 w 0 J %10$s B Q Q',
            $this->numero($x), $topo, $this->numero($x + $n * $modulo), $this->numero(self::ALTURA - $y - $n * $modulo),
            $escala, $this->cor([1]), $n, $this->cor([0]), $this->cor([0], traco: true), implode(' ', $tracos),
        ));
    }

    /**
     * Texto girado em torno de ($cx, $cy), em graus no sentido anti-horário,
     * com opacidade: a marca d'água de nota cancelada ou substituída.
     *
     * @param  list<string|float>  $tj
     */
    public function textoGirado(float $cx, float $cy, float $graus, float $largura, array $tj, string $estilo, float $tamanho, float $opacidade): void
    {
        $indice = count($this->estadosGraficos) + 1;
        $this->estadosGraficos[$indice] = ['opacidade' => $opacidade, 'objeto' => null];
        if ($this->PDFVersion < '1.4') {
            $this->PDFVersion = '1.4';
        }

        $rad = deg2rad($graus);
        $this->_out(sprintf(
            'q /GS%d gs %s %s %s %s %s %s cm',
            $indice, $this->numero(cos($rad)), $this->numero(sin($rad)), $this->numero(-sin($rad)), $this->numero(cos($rad)),
            $this->numero($cx), $this->numero(self::ALTURA - $cy),
        ));
        // Já no sistema girado, com a origem no centro: o texto centrado na
        // horizontal e entre o topo e o fundo da linha.
        $this->texto(-$largura / 2, self::ALTURA + TextoDoDanfse::ascendente($tamanho) * 0.5 - TextoDoDanfse::descendente($estilo, $tamanho) * 0.5, $tj, $estilo, $tamanho);
        $this->_out('Q');
    }

    public function conteudo(): string
    {
        return $this->Output('S');
    }

    protected function _putresources()
    {
        foreach ($this->estadosGraficos as &$estado) {
            $this->_newobj();
            $estado['objeto'] = $this->n;
            $this->_put(sprintf('<</Type /ExtGState /ca %1$s /CA %1$s>>', $this->numero($estado['opacidade'])));
            $this->_put('endobj');
        }
        unset($estado);

        foreach (self::ESPACOS_DE_COR as $nome => [$arquivo, $canais]) {
            $perfil = gzcompress((string) file_get_contents(resource_path('danfse/icc/'.$arquivo)));
            $this->_newobj();
            $this->_put(sprintf('<</N %d /Range [%s] /Filter /FlateDecode /Length %d>>', $canais, trim(str_repeat('0 1 ', $canais)), strlen($perfil)));
            $this->_putstream($perfil);
            $this->_put('endobj');
            $this->_newobj();
            $this->_put(sprintf('[/ICCBased %d 0 R]', $this->n - 1));
            $this->_put('endobj');
            $this->espacosDeCor[$nome] = $this->n;
        }

        parent::_putresources();
    }

    /**
     * As larguras dos glifos com casas (556,15237), como o Typst escreve. O
     * tFPDF arredonda (556), e o leitor que avança cada glifo pelo /W, como
     * o poppler, desloca a chave de 50 letras quase meio ponto.
     *
     * @param  array<string, mixed>  $font
     * @param  int  $maxUni
     */
    protected function _putTTfontwidths($font, $maxUni)
    {
        $estilo = null;
        foreach (self::ESTILOS as $nome => [, $arquivo]) {
            if (basename((string) $font['ttffile']) === $arquivo) {
                $estilo = $nome;
            }
        }

        $codigos = array_keys(array_filter($font['subset']));
        sort($codigos);

        $w = '';
        $anterior = null;
        foreach ($codigos as $codigo) {
            $largura = TextoDoDanfse::milesimos((string) $estilo, $codigo)
                ?? (ord($font['cw'][$codigo * 2] ?? "\0") << 8) + ord($font['cw'][$codigo * 2 + 1] ?? "\0");
            $w .= ($anterior === $codigo - 1 ? ' ' : ($w === '' ? '' : '] ').$codigo.' [').rtrim(rtrim(sprintf('%.5F', $largura), '0'), '.');
            $anterior = $codigo;
        }

        $this->_put('/W ['.($w === '' ? '' : $w.']').']');
    }

    protected function _putresourcedict()
    {
        parent::_putresourcedict();

        $this->_put('/ColorSpace <<');
        foreach ($this->espacosDeCor as $nome => $objeto) {
            $this->_put(sprintf('/%s %d 0 R', $nome, $objeto));
        }
        $this->_put('>>');

        if ($this->estadosGraficos !== []) {
            $this->_put('/ExtGState <<');
            foreach ($this->estadosGraficos as $indice => $estado) {
                $this->_put(sprintf('/GS%d %d 0 R', $indice, $estado['objeto']));
            }
            $this->_put('>>');
        }
    }

    /**
     * A imagem colorida vai no sRGB ICC, como no PDF do Typst; a máscara do
     * alfa (DeviceGray) e o resto seguem o tFPDF.
     *
     * @param  array<string, mixed>  $info
     */
    protected function _putimage(&$info)
    {
        if ($info['cs'] !== 'DeviceRGB') {
            parent::_putimage($info);

            return;
        }

        $this->_newobj();
        $info['n'] = $this->n;
        $this->_put('<</Type /XObject /Subtype /Image');
        $this->_put(sprintf('/Width %d /Height %d', $info['w'], $info['h']));
        $this->_put(sprintf('/ColorSpace %d 0 R', $this->espacosDeCor['c1']));
        $this->_put('/BitsPerComponent '.$info['bpc']);
        if (isset($info['f'])) {
            $this->_put('/Filter /'.$info['f']);
        }
        if (isset($info['dp'])) {
            $this->_put('/DecodeParms <<'.$info['dp'].'>>');
        }
        if (isset($info['smask'])) {
            $this->_put('/SMask '.($this->n + 1).' 0 R');
        }
        $this->_put('/Length '.strlen($info['data']).'>>');
        $this->_putstream($info['data']);
        $this->_put('endobj');

        if (isset($info['smask'])) {
            $mascara = [
                'w' => $info['w'], 'h' => $info['h'], 'cs' => 'DeviceGray', 'bpc' => 8, 'f' => $info['f'],
                'dp' => '/Predictor 15 /Colors 1 /BitsPerComponent 8 /Columns '.$info['w'], 'data' => $info['smask'],
            ];
            parent::_putimage($mascara);
        }
    }

    private function retangulo(float $x0, float $y0, float $x1, float $y1): string
    {
        return sprintf('%s %s %s %s', $this->numero($x0), $this->numero(self::ALTURA - $y1), $this->numero($x1 - $x0), $this->numero($y1 - $y0));
    }

    /** @param  list<float>  $cor  um canal (cinza) ou três (sRGB) */
    private function cor(array $cor, bool $traco = false): string
    {
        // Sete casas, como o Typst: 242/255 é 0.9490196, e 0.949 já muda um
        // nível do cinza depois da conversão do ICC.
        $canais = implode(' ', array_map(fn ($canal) => rtrim(rtrim(sprintf('%.7F', $canal), '0'), '.'), $cor));

        return sprintf($traco ? '/%s CS %s SCN' : '/%s cs %s scn', count($cor) === 1 ? 'c0' : 'c1', $canais);
    }

    private function numero(float $valor): string
    {
        $texto = rtrim(rtrim(sprintf('%.4F', $valor), '0'), '.');

        return $texto === '-0' ? '0' : $texto;
    }
}

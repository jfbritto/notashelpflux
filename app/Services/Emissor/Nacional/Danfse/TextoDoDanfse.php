<?php

namespace App\Services\Emissor\Nacional\Danfse;

/**
 * Medidas de texto na Liberation Sans, do jeito que o Typst mede.
 *
 * O DANFSe da Notaas sai do Typst (desde 05/12/2026; antes era HTML num
 * Chrome), e para a nossa nota sair igual ao pixel o texto precisa de três
 * coisas que o tFPDF não faz sozinho, todas medidas nos PDFs dela:
 * - kerning: o Typst aplica os pares da fonte ("Tr" fecha 0,26 pt a 7 pt),
 *   mas só no texto com letra: o trecho só de dígitos e pontuação fica na
 *   escrita comum, a fonte não tem kerning nela (o "11" do NBS 111032200
 *   sai sem o par);
 * - a altura da linha pelas métricas tipográficas da fonte (OS/2: ascendente
 *   1491 e descendente 431 em 2048), que o Typst usa como topo e base;
 * - a quebra de linha gulosa nos espaços, que é a do Typst para texto não
 *   justificado.
 * As larguras e os pares saem de resources/danfse/metricas.php, gerado das
 * próprias TTF (resources/danfse/ferramentas/gerar-metricas.py).
 */
final class TextoDoDanfse
{
    public const REGULAR = 'regular';

    public const NEGRITO = 'negrito';

    public const ITALICO = 'italico';

    /** @var array<string, mixed>|null */
    private static ?array $metricas = null;

    /** Do topo da linha (ascendente) até a linha de base. */
    public static function ascendente(float $tamanho): float
    {
        return self::metricas()['ascendente'] / self::metricas()['unidades'] * $tamanho;
    }

    /** Da linha de base até o fundo da linha (descendente). */
    public static function descendente(string $estilo, float $tamanho): float
    {
        return self::metricas()[$estilo]['descendente'] / self::metricas()['unidades'] * $tamanho;
    }

    /** A altura de uma linha só, do topo ao fundo. */
    public static function altura(string $estilo, float $tamanho): float
    {
        return self::ascendente($tamanho) + self::descendente($estilo, $tamanho);
    }

    /**
     * De uma linha de base à seguinte no mesmo parágrafo: o fundo da linha,
     * a entrelinha e o topo da próxima.
     */
    public static function passo(string $estilo, float $tamanho, float $entrelinha): float
    {
        return self::altura($estilo, $tamanho) + $entrelinha;
    }

    /**
     * O HarfBuzz (que o Typst usa) tira a escrita do trecho da primeira letra;
     * sem letra, vale a escrita comum (DFLT), em que a Liberation Sans não tem
     * kerning. O trecho é o parágrafo inteiro, antes da quebra de linha.
     */
    public static function comKerning(string $paragrafo): bool
    {
        return preg_match('/\p{L}/u', $paragrafo) === 1;
    }

    /**
     * A largura, com o kerning do parágrafo (por padrão o do próprio texto),
     * mais o espaçamento extra depois de cada letra.
     */
    public static function largura(string $texto, string $estilo, float $tamanho, float $espacamento = 0.0, ?bool $kerning = null): float
    {
        $kerning ??= self::comKerning($texto);
        $unidades = 0;
        $anterior = null;
        $letras = mb_str_split($texto);
        foreach ($letras as $letra) {
            $codigo = mb_ord($letra);
            $unidades += self::avanco($estilo, $codigo) + ($kerning && $anterior !== null ? self::kerning($estilo, $anterior, $codigo) : 0);
            $anterior = $codigo;
        }

        return $unidades / self::metricas()['unidades'] * $tamanho + $espacamento * count($letras);
    }

    /**
     * O texto como o array do operador TJ: pedaços de texto e, entre eles, o
     * ajuste em milésimos de em (positivo aproxima). O espaço a mais de cada
     * espaço é o da justificação; o espaçamento entre letras (o da chave) vai
     * entre um glifo e outro, como o Typst escreve, e não em Tc.
     *
     * @return list<string|float>
     */
    public static function tj(string $texto, string $estilo, float $tamanho, float $extraNoEspaco = 0.0, ?bool $kerning = null, float $espacamento = 0.0): array
    {
        $kerning ??= self::comKerning($texto);
        $partes = [];
        $pedaco = '';
        $letras = mb_str_split($texto);
        $unidades = self::metricas()['unidades'];

        foreach ($letras as $i => $letra) {
            $pedaco .= $letra;
            $ajuste = 0.0;
            if (isset($letras[$i + 1])) {
                if ($kerning) {
                    $ajuste -= self::kerning($estilo, mb_ord($letra), mb_ord($letras[$i + 1])) * 1000 / $unidades;
                }
                if ($letra === ' ' && $extraNoEspaco != 0.0) {
                    $ajuste -= $extraNoEspaco * 1000 / $tamanho;
                }
                $ajuste -= $espacamento * 1000 / $tamanho;
            }
            if (abs($ajuste) > 1e-9) {
                $partes[] = $pedaco;
                $partes[] = round($ajuste, 4);
                $pedaco = '';
            }
        }

        if ($pedaco !== '') {
            $partes[] = $pedaco;
        }

        return $partes;
    }

    /**
     * Quebra gulosa: cabe na linha tudo que couber até a última oportunidade
     * de quebra, sem contar o espaço do fim. Quebra depois de espaço e depois
     * de "-" ou "/" seguidos de letra, como o UAX 14 que o Typst segue. A
     * palavra maior que a linha passa da borda, como no Typst. Quebra de
     * linha no texto força a quebra. A linha quebrada num espaço fica com
     * ele no fim, como o Typst escreve (não aparece, mas sai na extração do
     * texto); quem mede ou centra a linha tira antes.
     *
     * @return list<string>
     */
    public static function quebrar(string $texto, string $estilo, float $tamanho, float $largura): array
    {
        $linhas = [];
        $kerning = self::comKerning($texto);
        foreach (preg_split('/\R/u', $texto) ?: [''] as $paragrafo) {
            $linha = '';
            foreach (self::pedacos($paragrafo) as $pedaco) {
                $tentativa = $linha.$pedaco;
                if ($linha === '' || self::largura(rtrim($tentativa, ' '), $estilo, $tamanho, 0.0, $kerning) <= $largura + 1e-6) {
                    $linha = $tentativa;

                    continue;
                }
                $linhas[] = $linha;
                $linha = $pedaco;
            }
            $linhas[] = rtrim($linha, ' ');
        }

        return $linhas;
    }

    /**
     * O texto cortado nas oportunidades de quebra; cada pedaço leva os
     * espaços que vêm depois dele.
     *
     * @return list<string>
     */
    private static function pedacos(string $texto): array
    {
        preg_match_all('/.*?(?: +|[-\/](?=[^\d\s\/-])|$)/u', $texto, $m);

        return array_values(array_filter($m[0], fn (string $pedaco) => $pedaco !== ''));
    }

    /**
     * A largura do glifo em milésimos de em, sem arredondar, para o /W do
     * PDF; nula para a letra que não está na tabela.
     */
    public static function milesimos(string $estilo, int $codigo): ?float
    {
        $largura = self::metricas()[$estilo]['larguras'][$codigo] ?? null;

        return $largura === null ? null : $largura * 1000 / self::metricas()['unidades'];
    }

    private static function avanco(string $estilo, int $codigo): int
    {
        $larguras = self::metricas()[$estilo]['larguras'];

        // Fora da tabela (letras de outros alfabetos), a largura do "?":
        // só desalinha a medida, a letra sai da própria fonte.
        return $larguras[$codigo] ?? $larguras[63];
    }

    private static function kerning(string $estilo, int $primeira, int $segunda): int
    {
        return self::metricas()[$estilo]['kerning'][$primeira][$segunda] ?? 0;
    }

    /** @return array<string, mixed> */
    private static function metricas(): array
    {
        return self::$metricas ??= require resource_path('danfse/metricas.php');
    }
}

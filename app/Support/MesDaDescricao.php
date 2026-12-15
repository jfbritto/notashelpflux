<?php

namespace App\Support;

/**
 * O mês escrito na descrição, quando a nota é copiada para outro mês
 * (15/12/2026): a nota mensal do João diz o mês, e a cópia sairia com o
 * antigo num documento fiscal.
 *
 * Só anda o mês da nota copiada e o anterior a ele (a nota de novembro que
 * cobra outubro), pela distância entre as duas notas. O resto fica como
 * está: data com dia ("19/11/2026", "19 de novembro"), número de contrato
 * ("contrato 11/2026") e qualquer outro mês. A tela mostra cada troca, porque
 * quem decide o texto é quem emite.
 */
final class MesDaDescricao
{
    private const MESES = [
        1 => 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho',
        'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro',
    ];

    /** "marco" é como sai de quem escreve sem acento. */
    private const NOMES = 'janeiro|fevereiro|março|marco|abril|maio|junho|julho|agosto|setembro|outubro|novembro|dezembro';

    private const ABREVIADOS = 'jan|fev|mar|abr|mai|jun|jul|ago|set|out|nov|dez';

    /**
     * @param  string  $de  a competência da nota copiada (AAAA-MM)
     * @param  string  $para  a competência da nota nova (AAAA-MM)
     * @return array{descricao: string, trocas: array<string, string>} as trocas são "como estava" => "como ficou"
     */
    public static function avancar(string $descricao, string $de, string $para): array
    {
        $origem = self::emMeses($de);
        $distancia = self::emMeses($para) - $origem;
        $trocas = [];

        if ($distancia <= 0) {
            return ['descricao' => $descricao, 'trocas' => []];
        }

        // O mês novo, ou nulo quando o escrito não é o da nota nem o anterior.
        $novo = fn (int $escrito): ?int => in_array($escrito, [$origem, $origem - 1], true) ? $escrito + $distancia : null;
        $trocar = function (string $antes, string $depois) use (&$trocas): string {
            $trocas[trim($antes)] = trim($depois);

            return $depois;
        };

        // "novembro/2026", "novembro de 2026", "nov/26". O ano de dois
        // dígitos e o mês abreviado só com a barra: "novembro 10 horas" não
        // é um ano.
        $texto = preg_replace_callback(
            '/(?<![\p{L}\d])(?<dia>\d{1,2}º?\s+de\s+)?(?:(?<mes>'.self::NOMES.')(?<sep>\s*\/\s*|\s+de\s+|\s+)(?<ano>20\d{2})'
            .'|(?<mesb>'.self::NOMES.'|'.self::ABREVIADOS.')(?<sepb>\s*\/\s*)(?<anob>20\d{2}|\d{2}))(?![\d\/])/iu',
            function (array $m) use ($novo, $trocar) {
                $mes = $m['mes'] !== '' ? $m['mes'] : $m['mesb'];
                $separador = $m['sep'] !== '' ? $m['sep'] : $m['sepb'];
                $ano = $m['ano'] !== '' ? $m['ano'] : $m['anob'];
                $chegou = $novo((int) substr('20'.$ano, -4) * 12 + self::numero($mes) - 1);

                if ($m['dia'] !== '' || $chegou === null) {
                    return $m[0];
                }

                return $trocar($m[0], self::nome($chegou, $mes).$separador.substr((string) intdiv($chegou, 12), -strlen($ano)));
            },
            $descricao,
        ) ?? $descricao;

        // "11/2026". Com algo antes da barra é uma data com dia; depois de
        // "nº" ou "contrato", é o número de um documento.
        $texto = preg_replace_callback(
            '/(?<![\d\/.,-])(?<doc>(?:n[º°o.]{1,2}|contrato|proposta|pedido|processo)\s*)?(?<![\d\/.,-])(?<mes>0?[1-9]|1[0-2])\/(?<ano>20\d{2})(?![\d\/])/iu',
            function (array $m) use ($novo, $trocar) {
                $chegou = $novo((int) $m['ano'] * 12 + (int) $m['mes'] - 1);

                if ($m['doc'] !== '' || $chegou === null) {
                    return $m[0];
                }

                return $trocar($m[0], str_pad((string) ($chegou % 12 + 1), strlen($m['mes']), '0', STR_PAD_LEFT).'/'.intdiv($chegou, 12));
            },
            $texto,
        ) ?? $texto;

        // O mês sem ano só depois de uma palavra que o anuncia ("mês de
        // novembro", "em novembro", "outubro e novembro"): solto, pode ser
        // nome de campanha ("Outubro Rosa").
        $texto = preg_replace_callback(
            '/(?<![\p{L}\d])(?<dia>\d{1,2}º?\s+)?(?<antes>(?:de|em|e|a|ref\.?|referente|mês|mes|competência|competencia)[\s:]+)'
            .'(?<mes>'.self::NOMES.')(?![\p{L}\d])(?!\s*\/\s*\d)(?!\s+(?:de\s+)?\d{4})/iu',
            function (array $m) use ($origem, $novo, $trocar) {
                $numero = self::numero($m['mes']);
                // Sem ano, vale o da nota ou o do mês anterior a ela.
                $escrito = collect([$origem, $origem - 1])->first(fn ($mes) => $mes % 12 + 1 === $numero);

                if (($m['dia'] !== '' && mb_strtolower(trim($m['antes'])) === 'de') || $escrito === null) {
                    return $m[0];
                }

                return $m['dia'].$m['antes'].$trocar($m['mes'], self::nome($novo($escrito), $m['mes']));
            },
            $texto,
        ) ?? $texto;

        return ['descricao' => $texto, 'trocas' => $trocas];
    }

    /** Meses desde o ano zero, para somar sem pensar na virada do ano. */
    private static function emMeses(string $competencia): int
    {
        [$ano, $mes] = explode('-', $competencia);

        return (int) $ano * 12 + (int) $mes - 1;
    }

    private static function numero(string $escrito): int
    {
        $inicio = mb_substr(mb_strtolower($escrito), 0, 3);

        foreach (self::MESES as $numero => $nome) {
            if (mb_substr($nome, 0, 3) === $inicio) {
                return $numero;
            }
        }

        throw new \LogicException("\"{$escrito}\" não é um mês.");
    }

    /** O nome do mês do jeito que o outro estava: abreviado, em maiúsculas. */
    private static function nome(int $emMeses, string $modelo): string
    {
        $nome = self::MESES[$emMeses % 12 + 1];
        $nome = mb_strlen($modelo) === 3 ? mb_substr($nome, 0, 3) : $nome;

        return match (true) {
            $modelo === mb_strtoupper($modelo) => mb_strtoupper($nome),
            $modelo === mb_convert_case($modelo, MB_CASE_TITLE) => mb_convert_case($nome, MB_CASE_TITLE),
            default => $nome,
        };
    }
}

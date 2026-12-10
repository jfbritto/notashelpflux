<?php

namespace App\Support;

/**
 * O ícone e a paleta da logo de cada SaaS (08/12/2026), copiados do
 * repositório dele: o favicon, ou o ícone do app quando não há SVG, em
 * public/img/origens. O texto vai no tom escuro da marca (contraste de
 * leitura em letra pequena), e o fundo e a borda no tom principal, bem
 * claros. A lista e o painel usam os mesmos.
 */
final class MarcasDasOrigens
{
    /** @var array<string, array{icone: string, texto: string, tom: string}> */
    public const MARCAS = [
        'treinaedu' => ['icone' => 'treinaedu.png', 'texto' => '#4926F0', 'tom' => '#6D4EFF'],
        'helpdiet' => ['icone' => 'helpdiet.png', 'texto' => '#3B7B45', 'tom' => '#3B7B45'],
        'hotelemdia' => ['icone' => 'hotelemdia.svg', 'texto' => '#092A49', 'tom' => '#0E7C7D'],
        'helpcheck' => ['icone' => 'helpcheck.svg', 'texto' => '#1A45D6', 'tom' => '#3B82FF'],
        'nutriii' => ['icone' => 'nutriii.svg', 'texto' => '#5D1CB6', 'tom' => '#8A59F6'],
    ];

    public static function icone(string $origem): ?string
    {
        return isset(self::MARCAS[$origem]) ? asset('img/origens/'.self::MARCAS[$origem]['icone']) : null;
    }
}

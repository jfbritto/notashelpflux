<?php

namespace App\Services\Emissor;

use App\Models\Nota;
use App\Support\Documento;
use Illuminate\Contracts\Container\Container;

/**
 * Qual gateway fala com o mundo fiscal por cada nota.
 *
 * A nota grava o seu na criação (`notas.emissor`), e daí em diante tudo
 * passa por ele: consultar, reenviar e cancelar uma nota da Notaas pelo
 * Portal Nacional, ou o contrário, não existe. Uma nota que trocasse de
 * gateway depois de uma falha sairia duas vezes, porque cada um usa a sua
 * série de DPS e o portal não reconhece a repetição.
 */
class Emissores
{
    public const GATEWAYS = ['notaas', 'nacional'];

    public function __construct(private Container $app) {}

    /** O emissor de uma nota que já existe: o que ela gravou. */
    public function para(Nota $nota): Emissor
    {
        // O falso vence tudo, inclusive o gateway gravado: teste que emite
        // nota de verdade é problema fiscal. Resolvido pelo container para os
        // testes poderem trocá-lo.
        if (config('fiscal.emissor') === 'fake' || $nota->emissor === 'fake') {
            return $this->app->make(Emissor::class);
        }

        return match ($nota->emissor) {
            'nacional' => $this->app->make(NacionalEmissor::class),
            'notaas' => $this->app->make(NotaasEmissor::class),
            default => throw new \UnexpectedValueException("Nota {$nota->id} com emissor desconhecido: {$nota->emissor}"),
        };
    }

    /**
     * O gateway de uma nota que vai nascer: o de FISCAL_EMISSOR.
     *
     * Exceção: o tomador com CNPJ alfanumérico vai pela Notaas enquanto o
     * nacional estiver no leiaute 1.01, cujo esquema só aceita CNPJ com
     * dígitos (TSCNPJ). A decisão é tomada aqui, antes do envio, e não depois
     * de uma recusa.
     *
     * @param  array<string, mixed>  $dados  colunas da nota
     */
    public function paraNovaNota(array $dados): string
    {
        $padrao = (string) config('fiscal.emissor');

        if ($padrao === 'nacional'
            && ($dados['tomador_tipo'] ?? null) === 'pj'
            && ! ctype_digit(Documento::limpar((string) ($dados['tomador_documento'] ?? '')))) {
            return 'notaas';
        }

        return $padrao;
    }
}

<?php

namespace App\Services\Emissor;

use App\Models\Nota;
use App\Services\Emissor\Nacional\EnderecoDoTomador;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;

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
     * Exceção: no perfil que exige o endereço do tomador (software e
     * desenvolvimento), a nota que ficou sem ele mesmo depois de consultar a
     * Receita (EnderecoDoTomador) vai pela Notaas, que não exige. Pelo portal
     * seria recusa certa (E0239). A decisão é tomada aqui, antes do envio, e
     * não depois da recusa.
     *
     * Até o leiaute 1.01 o CNPJ alfanumérico do tomador também ia pela
     * Notaas; o 1.02, em uso desde 09/12/2026, aceita.
     *
     * @param  array<string, mixed>  $dados  colunas da nota
     */
    public function paraNovaNota(array $dados): string
    {
        $padrao = (string) config('fiscal.emissor');

        if ($padrao === 'nacional' && EnderecoDoTomador::exigido($dados) && ! EnderecoDoTomador::completo($dados)) {
            Log::warning('Nota sem o endereço que o Portal Nacional exige: vai pela Notaas', [
                'origem' => $dados['origem'] ?? null,
                'referencia' => $dados['referencia_externa'] ?? null,
                'perfil' => $dados['perfil'] ?? null,
            ]);

            return 'notaas';
        }

        return $padrao;
    }
}

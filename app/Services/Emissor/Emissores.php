<?php

namespace App\Services\Emissor;

use App\Models\Empresa;
use App\Models\Nota;
use App\Services\Emissor\Nacional\Certificado;
use App\Services\Emissor\Nacional\EnderecoDoTomador;
use App\Support\EmpresaAtual;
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

    /** Como cada gateway aparece na tela. */
    public const ROTULOS = [
        'notaas' => 'Notaas',
        'nacional' => 'Portal Nacional',
        'fake' => 'Emissor de teste',
    ];

    public function __construct(private Container $app) {}

    /**
     * Os gateways que o admin pode escolher na emissão manual (09/12/2026),
     * com o rótulo de cada um. A Notaas só para a HelpFlux (a conta é dela);
     * o Portal Nacional só com o certificado A1 da empresa configurado (na
     * aba Certificado ou, para a HelpFlux, no .env), porque sem ele a nota
     * sairia com erro.
     *
     * @return array<string, string>
     */
    public static function disponiveis(Empresa $empresa): array
    {
        if ($empresa->id !== Empresa::PRINCIPAL) {
            return Certificado::configurado($empresa) ? ['nacional' => self::ROTULOS['nacional']] : [];
        }

        return array_filter(
            ['notaas' => self::ROTULOS['notaas'], 'nacional' => self::ROTULOS['nacional']],
            fn (string $gateway) => $gateway !== 'nacional' || Certificado::configurado($empresa),
            ARRAY_FILTER_USE_KEY,
        );
    }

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
     * O gateway de uma nota que vai nascer: o que o admin escolheu na tela
     * ou, sem escolha, o de FISCAL_EMISSOR. O falso vence a escolha também.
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
     * @param  ?string  $escolhido  um de GATEWAYS, vindo da emissão manual
     */
    public function paraNovaNota(array $dados, ?string $escolhido = null): string
    {
        if (config('fiscal.emissor') === 'fake') {
            return 'fake';
        }

        $empresa = self::empresaDa($dados);
        $gateway = self::gatewayDesejado($escolhido, $empresa);

        // Outra empresa não tem a Notaas para onde ir: a nota segue pelo
        // portal, e a recusa diz o que falta.
        if ($gateway === 'nacional' && $empresa === Empresa::PRINCIPAL
            && EnderecoDoTomador::exigido($dados) && ! EnderecoDoTomador::completo($dados)) {
            Log::warning('Nota sem o endereço que o Portal Nacional exige: vai pela Notaas', [
                'origem' => $dados['origem'] ?? null,
                'referencia' => $dados['referencia_externa'] ?? null,
                'perfil' => $dados['perfil'] ?? null,
            ]);

            return 'notaas';
        }

        return $gateway;
    }

    /**
     * O escolhido, se for um gateway de verdade; senão, o de FISCAL_EMISSOR.
     * Fora da HelpFlux é sempre o portal: a conta da Notaas é dela, e o
     * prestador não vai no corpo (E0120), então a nota de outra empresa
     * sairia lá com o CNPJ da HelpFlux.
     */
    public static function gatewayDesejado(?string $escolhido, ?int $empresa = Empresa::PRINCIPAL): string
    {
        if ($empresa !== Empresa::PRINCIPAL && config('fiscal.emissor') !== 'fake') {
            return 'nacional';
        }

        return in_array($escolhido, self::GATEWAYS, true) ? $escolhido : (string) config('fiscal.emissor');
    }

    /**
     * A empresa da nota que vai nascer: a dos dados ou a de quem emite.
     *
     * @param  array<string, mixed>  $dados
     */
    public static function empresaDa(array $dados): int
    {
        return (int) ($dados['empresa_id'] ?? EmpresaAtual::id() ?? Empresa::PRINCIPAL);
    }
}

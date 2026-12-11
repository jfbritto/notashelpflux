<?php

namespace App\Services\Emissor\Nacional;

use App\Models\Empresa;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * A parametrização dos municípios no ADN, que o cadastro da plataforma
 * confere (multiempresa, decisões 3 e 4): se o município da empresa tem
 * convênio com o Ambiente Nacional, e se o cTribNac de um perfil está entre
 * os serviços que ele administra.
 *
 * Só GET, com TLS mútuo. O certificado é o da HelpFlux: quem cadastra é a
 * plataforma, e a empresa nova ainda não tem o dela. Em 11/12/2026 ele leu
 * o convênio de Santa Maria de Jetibá, Vitória, São Paulo e Rio de Janeiro.
 * Formatos conferidos nessas respostas e no OpenAPI do ADN
 * (`/parametrizacao/swagger/v1/swagger.json`):
 *   - `GET /{município}/convenio`: `parametrosConvenio`, com
 *     `aderenteAmbienteNacional` e `aderenteEmissorNacional` (0, 1 ou -1);
 *   - `GET /{município}/{aaaa-mm-dd}/servicos`: `servicos`, cada um com
 *     `codigoTributacaoNacional` e `descricao` (333 em Santa Maria de
 *     Jetibá, entre eles os três da HelpFlux);
 *   - município sem convênio: 404 nas duas, com a mensagem "Convênio para o
 *     município não encontrado." (conferido com o código 9999999).
 */
class ParametrizacaoMunicipal
{
    public const SEGUNDOS = 20;

    /** A mensagem do 404 de município sem convênio (conferida com 9999999 em 11/12/2026). */
    public const SEM_CONVENIO = 'Convênio para o município não encontrado';

    /**
     * O convênio do município, ou nulo quando o ADN diz que não há (404).
     *
     * @return array{ambiente: int, emissor: int} aderenteAmbienteNacional e aderenteEmissorNacional
     */
    public function convenio(string $municipio): ?array
    {
        $resposta = $this->consultar('/'.$this->municipio($municipio).'/convenio');

        // Só o 404 com a mensagem do ADN quer dizer "sem convênio": um 404
        // de endereço errado diria a mesma coisa de um município que tem.
        if ($resposta->status() === 404 && str_contains((string) $resposta->json('mensagem'), self::SEM_CONVENIO)) {
            return null;
        }

        $parametros = $resposta->successful() ? $resposta->json('parametrosConvenio') : null;

        if (! is_array($parametros) || ! isset($parametros['aderenteAmbienteNacional'], $parametros['aderenteEmissorNacional'])) {
            throw new ParametrizacaoIndisponivel("O ADN não trouxe o convênio do município (HTTP {$resposta->status()}).");
        }

        return [
            'ambiente' => (int) $parametros['aderenteAmbienteNacional'],
            'emissor' => (int) $parametros['aderenteEmissorNacional'],
        ];
    }

    /**
     * O que impede uma empresa do município de emitir por aqui; nulo quando
     * nada impede.
     *
     * Exige as duas adesões, ao Ambiente Nacional e ao emissor nacional: é o
     * caso de Santa Maria de Jetibá, o único que a HelpFlux valida em
     * produção (decisão 1, primeira versão estreita de propósito). O -1 do
     * OpenAPI não tem descrição lá, e por isso também não passa.
     *
     * @param  array{ambiente: int, emissor: int}|null  $convenio
     */
    public static function problemaNoConvenio(?array $convenio): ?string
    {
        return match (true) {
            $convenio === null => 'O município não tem convênio com o Ambiente Nacional da NFS-e: as notas dele não saem por aqui.',
            $convenio['ambiente'] !== 1 => 'O município não aderiu ao Ambiente Nacional da NFS-e: as notas dele não saem por aqui.',
            $convenio['emissor'] !== 1 => 'O município aderiu ao Ambiente Nacional, mas não ao emissor nacional. A primeira versão só atende município com as duas adesões, como Santa Maria de Jetibá.',
            default => null,
        };
    }

    /**
     * Os serviços que o município administra na competência, pelo cTribNac.
     * Seis horas de cache por município e dia: a lista quase não muda, e o
     * cadastro de vários perfis seguidos não repete a consulta.
     *
     * @return array<string, string> cTribNac => descrição
     */
    public function servicos(string $municipio, CarbonInterface $competencia): array
    {
        $municipio = $this->municipio($municipio);
        $dia = $competencia->format('Y-m-d');
        $ambiente = (string) config('fiscal.nacional.ambiente');

        return Cache::remember("parametrizacao:servicos:{$ambiente}:{$municipio}:{$dia}", now()->addHours(6), function () use ($municipio, $dia) {
            $resposta = $this->consultar("/{$municipio}/{$dia}/servicos");
            $servicos = $resposta->successful() ? $resposta->json('servicos') : null;

            if (! is_array($servicos)) {
                $mensagem = $resposta->json('mensagem');

                throw new ParametrizacaoIndisponivel(is_string($mensagem) && $mensagem !== ''
                    ? "O ADN não trouxe os serviços do município: {$mensagem}"
                    : "O ADN não trouxe os serviços do município (HTTP {$resposta->status()}).");
            }

            $porCodigo = [];
            foreach ($servicos as $servico) {
                $codigo = (string) ($servico['codigoTributacaoNacional'] ?? '');
                // Um cTribNac pode ter mais de um código municipal; para
                // conferir o perfil, basta a primeira descrição.
                if ($codigo !== '' && ! isset($porCodigo[$codigo])) {
                    $porCodigo[$codigo] = (string) ($servico['descricao'] ?? '');
                }
            }

            return $porCodigo;
        });
    }

    private function municipio(string $municipio): string
    {
        if (! preg_match('/^\d{7}$/', $municipio)) {
            throw new ParametrizacaoIndisponivel("Código de município inválido: {$municipio}. São os 7 dígitos do IBGE.");
        }

        return $municipio;
    }

    private function consultar(string $caminho): Response
    {
        $endereco = config('fiscal.nacional.enderecos.'.config('fiscal.nacional.ambiente').'.parametrizacao');

        if (blank($endereco)) {
            throw new ParametrizacaoIndisponivel('Este ambiente não tem o endereço da parametrização do ADN.');
        }

        try {
            $arquivos = Certificado::ativo(Empresa::principal())->comoArquivosPem();
        } catch (CertificadoIndisponivel|CertificadoRecusado $e) {
            throw new ParametrizacaoIndisponivel('Sem o certificado da HelpFlux não dá para consultar o ADN: '.$e->getMessage());
        }

        try {
            return Http::baseUrl(rtrim((string) $endereco, '/'))
                ->acceptJson()
                ->timeout(self::SEGUNDOS)
                ->withOptions(array_filter([
                    'cert' => $arquivos['certificado'],
                    'ssl_key' => [$arquivos['chave'], $arquivos['senha']],
                    'verify' => config('fiscal.nacional.cadeia_do_servidor') ?: null,
                ], fn ($valor) => $valor !== null))
                ->get($caminho);
        } catch (ConnectionException $e) {
            throw new ParametrizacaoIndisponivel('Sem resposta do ADN: '.Str::limit($e->getMessage(), 200));
        } finally {
            Certificado::apagarArquivos($arquivos);
        }
    }
}

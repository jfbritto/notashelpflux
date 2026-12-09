<?php

namespace App\Services;

use App\Support\Documento;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * CNPJ na Receita e CEP no ViaCEP: o que a tela usa para preencher o
 * cliente (ConsultaController) e a emissão pelo Portal Nacional usa para
 * completar o endereço do tomador (EnderecoDoTomador).
 *
 * Nunca lança exceção: serviço externo cai, e quando cair a resposta é null
 * e quem chamou segue sem o dado.
 */
class ConsultaCadastral
{
    /** Em ordem: o primeiro que responder com a razão social vale. */
    private const PROVEDORES_DE_CNPJ = [
        'https://brasilapi.com.br/api/cnpj/v1/',
        'https://minhareceita.org/',
    ];

    /**
     * Endereço e código IBGE do município a partir do CEP.
     *
     * @return array{logradouro: ?string, bairro: ?string, cidade: ?string, uf: ?string, ibge: ?string}|null
     */
    public function cep(string $cep): ?array
    {
        $cep = preg_replace('/\D/', '', $cep);

        if (strlen($cep) !== 8) {
            return null;
        }

        try {
            $resposta = Http::timeout(4)->get("https://viacep.com.br/ws/{$cep}/json/");
            $dados = $resposta->json();

            if (! $resposta->successful() || ! is_array($dados) || ($dados['erro'] ?? false)) {
                return null;
            }

            return [
                'logradouro' => ($dados['logradouro'] ?? null) ?: null,
                'bairro' => ($dados['bairro'] ?? null) ?: null,
                'cidade' => ($dados['localidade'] ?? null) ?: null,
                'uf' => ($dados['uf'] ?? null) ?: null,
                'ibge' => ($dados['ibge'] ?? null) ?: null,
            ];
        } catch (\Throwable $e) {
            Log::warning('Consulta de CEP falhou', ['cep' => $cep, 'erro' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Razão social e endereço a partir do CNPJ.
     *
     * Dois provedores, na ordem: o BrasilAPI responde 429 com frequência
     * (medido no TreinaEdu em 21/10/2026), e o minhareceita.org devolve a
     * mesma base no mesmo formato, então entra de reserva sem tradução. Um dia
     * de cache por CNPJ: estes dados quase não mudam, e o cliente recorrente
     * não gasta a cota de ninguém. Falha não entra no cache.
     *
     * @return array<string, ?string>|null
     */
    public function cnpj(string $cnpj): ?array
    {
        // O alfanumérico passa: se a BrasilAPI ainda não o conhecer, a
        // resposta é "não achei".
        $cnpj = Documento::limpar($cnpj);

        if (! Documento::ehCnpj($cnpj)) {
            return null;
        }

        return Cache::remember("cnpj:{$cnpj}", now()->addDay(), function () use ($cnpj) {
            foreach (self::PROVEDORES_DE_CNPJ as $url) {
                try {
                    $resposta = Http::connectTimeout(3)->timeout(5)->get($url.$cnpj);

                    if ($resposta->successful() && filled($resposta->json('razao_social'))) {
                        return $this->daReceita($resposta->json());
                    }

                    Log::info('Consulta de CNPJ sem resposta', ['provedor' => parse_url($url, PHP_URL_HOST), 'status' => $resposta->status()]);
                } catch (\Throwable $e) {
                    Log::warning('Consulta de CNPJ falhou', ['provedor' => parse_url($url, PHP_URL_HOST), 'erro' => $e->getMessage()]);
                }
            }

            return null;
        });
    }

    /**
     * @param  array<string, mixed>  $d
     * @return array<string, ?string>
     */
    private function daReceita(array $d): array
    {
        // A Receita guarda o tipo do logradouro à parte ("AVENIDA" e
        // "REPUBLICA DO CHILE"), e às vezes repete o tipo no próprio
        // logradouro: juntar sem conferir daria "AVENIDA AVENIDA ...".
        $tipo = trim((string) ($d['descricao_tipo_de_logradouro'] ?? ''));
        $logradouro = trim((string) ($d['logradouro'] ?? ''));
        if ($tipo !== '' && $logradouro !== '' && ! str_starts_with(mb_strtoupper($logradouro), mb_strtoupper($tipo).' ')) {
            $logradouro = $tipo.' '.$logradouro;
        }

        $ibge = preg_replace('/\D/', '', (string) ($d['codigo_municipio_ibge'] ?? ''));

        return [
            'nome' => trim((string) $d['razao_social']),
            'email' => mb_strtolower(trim((string) ($d['email'] ?? ''))) ?: null,
            'logradouro' => $logradouro ?: null,
            'numero' => trim((string) ($d['numero'] ?? '')) ?: null,
            // "CONJ 107", "SALA 2": sem ele o endereço da nota sai menos
            // preciso que o da emitida à mão no portal.
            'complemento' => trim((string) ($d['complemento'] ?? '')) ?: null,
            'bairro' => trim((string) ($d['bairro'] ?? '')) ?: null,
            // Em maiúsculas e sem acento, como a Receita grava. A tela
            // completa pelo CEP, que traz o nome como a nota deve mostrar.
            'cidade' => trim((string) ($d['municipio'] ?? '')) ?: null,
            'uf' => trim((string) ($d['uf'] ?? '')) ?: null,
            'cep' => preg_replace('/\D/', '', (string) ($d['cep'] ?? '')) ?: null,
            'ibge' => strlen($ibge) === 7 ? $ibge : null,
            // Emitir para empresa baixada ou inapta é nota que não deveria
            // sair; a tela avisa, quem emite decide.
            'situacao' => trim((string) ($d['descricao_situacao_cadastral'] ?? '')) ?: null,
        ];
    }
}

<?php

namespace App\Services\Emissor\Nacional;

use App\Models\Perfil;
use App\Services\ConsultaCadastral;
use App\Services\Emissor\Emissores;

/**
 * O endereço do tomador que o Portal Nacional exige no software e no
 * desenvolvimento.
 *
 * Nesses perfis o IBS incide no endereço do tomador (cIndOp 100501), e a
 * DPS sem ele inteiro é recusada (E0239, regra 282; produção restrita em
 * 09/12/2026). Com CNPJ, o município ainda precisa ser o do cadastro dele
 * (E0244). Os SaaS mandam cidade e UF, sem o código IBGE, e o HelpCheck nem
 * bairro e número: sem completar, toda nota de software sairia recusada.
 *
 * Por isso, na criação da nota (EmitirNota):
 *   - CNPJ: o endereço inteiro vem da Receita, que é o que o portal confere;
 *   - CPF: o código IBGE (e o que faltar) vem do CEP;
 *   - se ainda faltar, Emissores::paraNovaNota manda a nota pela Notaas, que
 *     não exige, em vez de deixá-la ir para uma recusa certa.
 */
class EnderecoDoTomador
{
    public function __construct(private ConsultaCadastral $consulta) {}

    /** @param  array<string, mixed>  $dados  colunas da nota */
    public static function exigido(array $dados): bool
    {
        return (bool) Perfil::daEmpresa(Emissores::empresaDa($dados), (string) ($dados['perfil'] ?? ''))
            ?->exige_endereco_do_tomador;
    }

    /** @param  array<string, mixed>  $dados */
    public static function completo(array $dados): bool
    {
        return DpsNacional::temEndereco(
            $dados['tomador_ibge'] ?? null,
            $dados['tomador_cep'] ?? null,
            $dados['tomador_logradouro'] ?? null,
            $dados['tomador_bairro'] ?? null,
        );
    }

    /**
     * @param  array<string, mixed>  $dados  colunas da nota
     * @return array<string, mixed> as mesmas, com o endereço completado quando deu
     */
    public function completar(array $dados): array
    {
        if (self::completo($dados)) {
            return $dados;
        }

        if (($dados['tomador_tipo'] ?? null) === 'pj') {
            $receita = $this->consulta->cnpj((string) ($dados['tomador_documento'] ?? ''));

            if ($receita !== null && DpsNacional::temEndereco($receita['ibge'], $receita['cep'], $receita['logradouro'], $receita['bairro'])) {
                return array_merge($dados, [
                    'tomador_cep' => $receita['cep'],
                    'tomador_logradouro' => $receita['logradouro'],
                    'tomador_numero' => $receita['numero'],
                    'tomador_complemento' => $receita['complemento'],
                    'tomador_bairro' => $receita['bairro'],
                    'tomador_cidade' => $receita['cidade'],
                    'tomador_uf' => $receita['uf'],
                    'tomador_ibge' => $receita['ibge'],
                ]);
            }
        }

        // CPF, ou CNPJ que a Receita não respondeu: pelo CEP informado. O
        // IBGE sai sempre do CEP, para os dois não divergirem.
        $cep = $this->consulta->cep((string) ($dados['tomador_cep'] ?? ''));

        if ($cep !== null) {
            $dados['tomador_ibge'] = $cep['ibge'];
            $dados['tomador_logradouro'] = ($dados['tomador_logradouro'] ?? null) ?: $cep['logradouro'];
            $dados['tomador_bairro'] = ($dados['tomador_bairro'] ?? null) ?: $cep['bairro'];
        }

        return $dados;
    }
}

<?php

namespace Database\Factories;

use App\Models\Empresa;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Uma empresa fictícia além da HelpFlux (a nº 1, criada pela migração),
 * para os testes de isolamento. O CNPJ é um exemplo com dígitos
 * verificadores válidos, só para teste.
 *
 * @extends Factory<Empresa>
 */
class EmpresaFactory extends Factory
{
    public function definition(): array
    {
        return [
            'nome' => 'Velunora',
            'cnpj' => '11444777000161',
            'razao_social' => 'VELUNORA SERVICOS LTDA',
            'codigo_municipio' => '3205309',
            'nome_municipio' => 'Vitória',
            'op_simp_nac' => 3,
            'reg_ap_trib_sn' => 1,
            'reg_esp_trib' => 0,
            'serie_dps' => '00001',
        ];
    }
}

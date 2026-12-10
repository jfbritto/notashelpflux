<?php

namespace Database\Factories;

use App\Models\Perfil;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Um perfil de outra empresa, para os testes. Os da HelpFlux nascem da
 * migração, então a empresa vem do teste (ou da empresa atual): sem ela, a
 * criação é recusada, e com a HelpFlux a chave `software` já existe.
 *
 * Os códigos são os do licenciamento de software, públicos e os mesmos da
 * HelpFlux, para a DPS sair válida no esquema.
 *
 * @extends Factory<Perfil>
 */
class PerfilFactory extends Factory
{
    public function definition(): array
    {
        return [
            'chave' => 'software',
            'rotulo' => 'Licenciamento de software',
            'item_lista_servico' => '1.05',
            'codigo_tributacao_nacional' => '010501',
            'nbs' => '1.1103.22.00',
            'descricao_padrao' => 'Licenciamento de uso de software',
            'local_prestacao_padrao' => 'prestador',
            'aliquota' => 2.01,
            'manual' => true,
            'exige_endereco_do_tomador' => true,
            'ibscbs_cst' => '000',
            'ibscbs_classificacao_tributaria' => '000001',
            'ibscbs_indicador_operacao' => '100501',
            'procedencia' => 'Perfil de teste, sem nota real.',
        ];
    }
}

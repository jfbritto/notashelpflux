<?php

namespace Tests\Feature;

use App\Models\Empresa;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A migração dos perfis (fase 2 do multiempresa, 10/12/2026) copiou os
 * três perfis do config/fiscal.php para a HelpFlux, e a cópia precisa ser
 * exata: um código trocado só aparece depois da nota emitida. Este teste
 * vale enquanto o config ainda tem os perfis; depois, os gabaritos do
 * EmpresaNaDpsTest (DPS e corpo da Notaas) seguram as notas iguais.
 */
class PerfisNoBancoTest extends TestCase
{
    use RefreshDatabase;

    public function test_os_perfis_da_helpflux_no_banco_sao_os_do_config(): void
    {
        $noBanco = DB::table('perfis')->where('empresa_id', Empresa::PRINCIPAL)->get()->keyBy('chave');

        $this->assertEqualsCanonicalizing(array_keys(config('fiscal.perfis')), $noBanco->keys()->all());

        foreach (config('fiscal.perfis') as $chave => $perfil) {
            $linha = $noBanco[$chave];

            $this->assertSame([
                'rotulo' => $perfil['rotulo'],
                'item_lista_servico' => $perfil['item_lista_servico'],
                'codigo_tributacao_nacional' => $perfil['codigo_tributacao_nacional'],
                'nbs' => $perfil['nbs'] ?? null,
                'descricao_padrao' => $perfil['descricao_padrao'],
                'local_prestacao_padrao' => $perfil['local_prestacao_padrao'],
                'aliquota' => number_format($perfil['aliquota'], 2, '.', ''),
                'manual' => $perfil['manual'] ?? true,
                'exige_endereco_do_tomador' => $perfil['exige_endereco_do_tomador'] ?? false,
                'ibscbs_cst' => $perfil['ibscbs']['cst'] ?? null,
                'ibscbs_classificacao_tributaria' => $perfil['ibscbs']['classificacao_tributaria'] ?? null,
                'ibscbs_indicador_operacao' => $perfil['ibscbs']['indicador_operacao'] ?? null,
            ], [
                'rotulo' => $linha->rotulo,
                'item_lista_servico' => $linha->item_lista_servico,
                'codigo_tributacao_nacional' => $linha->codigo_tributacao_nacional,
                'nbs' => $linha->nbs,
                'descricao_padrao' => $linha->descricao_padrao,
                'local_prestacao_padrao' => $linha->local_prestacao_padrao,
                'aliquota' => $linha->aliquota,
                'manual' => (bool) $linha->manual,
                'exige_endereco_do_tomador' => (bool) $linha->exige_endereco_do_tomador,
                'ibscbs_cst' => $linha->ibscbs_cst,
                'ibscbs_classificacao_tributaria' => $linha->ibscbs_classificacao_tributaria,
                'ibscbs_indicador_operacao' => $linha->ibscbs_indicador_operacao,
            ], "Perfil {$chave}");

            $this->assertNotEmpty($linha->procedencia, "Perfil {$chave} sem procedência");
        }
    }

    public function test_a_chave_do_perfil_e_unica_dentro_da_empresa(): void
    {
        $this->expectException(UniqueConstraintViolationException::class);

        DB::table('perfis')->insert([
            'empresa_id' => Empresa::PRINCIPAL, 'chave' => 'software', 'rotulo' => 'Outro',
            'codigo_tributacao_nacional' => '010501', 'descricao_padrao' => 'Outro',
            'local_prestacao_padrao' => 'prestador', 'aliquota' => 2.01,
        ]);
    }
}

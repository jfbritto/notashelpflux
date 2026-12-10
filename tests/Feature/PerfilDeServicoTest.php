<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Perfil;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Os perfis são dado fiscal: mudam raramente e erram caro. Os da HelpFlux
 * foram conferidos contra notas reais, e é por isso que eles têm teste: se
 * alguém "arrumar" um código, a nota sai errada e só se descobre depois de
 * emitida. Desde 10/12/2026 moram no banco (tabela perfis), criados pela
 * migração com os valores do config de antes.
 */
class PerfilDeServicoTest extends TestCase
{
    use RefreshDatabase;

    public function test_o_perfil_de_nutricao_carrega_os_codigos_da_nota_real(): void
    {
        $perfil = Perfil::daEmpresa(Empresa::PRINCIPAL, 'nutricao');

        // Conferidos contra a DANFSe de 06/08/2026, emitida pelo portal nacional.
        $this->assertSame('041001', $perfil->codigo_tributacao_nacional);
        $this->assertSame('4.10', $perfil->item_lista_servico);
        $this->assertSame('1.2301.99.00', $perfil->nbs);
        $this->assertSame('tomador', $perfil->local_prestacao_padrao);
    }

    public function test_o_perfil_de_software_mantem_o_que_o_treinaedu_ja_emite(): void
    {
        $perfil = Perfil::daEmpresa(Empresa::PRINCIPAL, 'software');

        // NBS confirmado contra a DANFSe da mensalidade do HelpDiet (RPS 189, 04/08/2026).
        $this->assertSame('010501', $perfil->codigo_tributacao_nacional);
        $this->assertSame('1.05', $perfil->item_lista_servico);
        $this->assertSame('1.1103.22.00', $perfil->nbs);
        $this->assertSame('prestador', $perfil->local_prestacao_padrao);
    }

    /**
     * Este item ficou marcado como pendente de confirmação com a
     * contabilidade até uma nota real aparecer: RPS 181 (06/07/2026), para a
     * IJR Media Holdings LLC, cliente de desenvolvimento sob medida.
     */
    public function test_o_perfil_de_desenvolvimento_carrega_os_codigos_confirmados_pela_nota_real(): void
    {
        $perfil = Perfil::daEmpresa(Empresa::PRINCIPAL, 'desenvolvimento');

        $this->assertSame('010101', $perfil->codigo_tributacao_nacional);
        $this->assertSame('1.01', $perfil->item_lista_servico);
        $this->assertSame('1.1502.20.00', $perfil->nbs);
        $this->assertSame('prestador', $perfil->local_prestacao_padrao);
    }

    /**
     * A tupla IBS/CBS de cada perfil, copiada de nota real do mesmo serviço
     * (a procedência está no perfil), e o ISS, que não é a alíquota do
     * Simples.
     */
    public function test_a_tupla_ibs_cbs_e_o_iss_de_cada_perfil(): void
    {
        $tuplas = Perfil::where('empresa_id', Empresa::PRINCIPAL)->naOrdem()->get()->mapWithKeys(fn (Perfil $p) => [$p->chave => [
            $p->ibscbs_cst, $p->ibscbs_classificacao_tributaria, $p->ibscbs_indicador_operacao, $p->aliquota, $p->exige_endereco_do_tomador, $p->manual,
        ]])->all();

        $this->assertSame([
            'software' => ['000', '000001', '100501', '2.01', true, false],
            'desenvolvimento' => ['000', '000001', '100501', '2.01', true, true],
            'nutricao' => ['200', '200029', '030101', '2.01', false, true],
        ], $tuplas);
    }

    /**
     * A trava mais importante do projeto. Se ela cair, um teste pode emitir
     * nota de verdade.
     */
    public function test_em_ambiente_de_teste_o_emissor_e_o_falso_e_nao_ha_chave(): void
    {
        $this->assertSame('fake', config('fiscal.emissor'));
        $this->assertEmpty(config('fiscal.notaas.api_key'));
    }
}

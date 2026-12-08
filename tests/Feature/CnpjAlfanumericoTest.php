<?php

namespace Tests\Feature;

use App\Models\Aplicacao;
use App\Models\Nota;
use App\Models\User;
use App\Rules\ValidCpfCnpj;
use App\Services\Emissor\EmissorFalso;
use App\Services\Emissor\PayloadDaNota;
use App\Support\Documento;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * O CNPJ com letras (IN RFB 2.229/2024), emitido desde julho de 2026. Até
 * 08/12/2026 a plataforma tirava tudo que não fosse dígito: o CNPJ de um
 * cliente novo era recusado como inválido, na tela e na API.
 *
 * O exemplo é o da própria Receita (12.ABC.345/01DE-35), que confere os
 * dígitos verificadores com a mesma regra daqui.
 */
class CnpjAlfanumericoTest extends TestCase
{
    use RefreshDatabase;

    private const CNPJ = '12ABC34501DE35';

    protected function tearDown(): void
    {
        EmissorFalso::esquecer();
        parent::tearDown();
    }

    private function valido(string $documento): bool
    {
        return Validator::make(['d' => $documento], ['d' => [new ValidCpfCnpj]])->passes();
    }

    public function test_o_exemplo_da_receita_e_valido_com_ou_sem_mascara_e_em_minusculas(): void
    {
        $this->assertTrue($this->valido('12ABC34501DE35'));
        $this->assertTrue($this->valido('12.ABC.345/01DE-35'));
        $this->assertTrue($this->valido('12.abc.345/01de-35'));
    }

    public function test_digito_verificador_errado_ou_com_letra_e_recusado(): void
    {
        $this->assertFalse($this->valido('12ABC34501DE36'));
        $this->assertFalse($this->valido('12ABC34501DEA5'));
        // Letra fora do alfabeto do CNPJ não vira dígito escondido.
        $this->assertFalse($this->valido('12ABÇ34501DE35'));
    }

    /** O CPF e o CNPJ numérico seguem como sempre foram. */
    public function test_cpf_e_cnpj_numerico_continuam_valendo(): void
    {
        $this->assertTrue($this->valido('11.222.333/0001-81'));
        $this->assertTrue($this->valido('529.982.247-25'));
        $this->assertFalse($this->valido('11.222.333/0001-80'));
        $this->assertFalse($this->valido('111.111.111-11'));
        // CPF não tem letra: com ela, são 11 posições que não são CPF.
        $this->assertFalse($this->valido('5299822472A'));
    }

    public function test_a_mascara_da_tela_aceita_as_letras(): void
    {
        $this->assertSame('12.ABC.345/01DE-35', Documento::formatar(self::CNPJ));
        $this->assertSame('11.222.333/0001-81', Documento::formatar('11222333000181'));
        $this->assertSame('529.982.247-25', Documento::formatar('52998224725'));
    }

    public function test_a_tela_emite_com_o_cnpj_alfanumerico_em_maiusculas_e_sem_mascara(): void
    {
        $this->actingAs(User::factory()->create(['papel' => 'emissor']))
            ->post(route('notas.store'), [
                'perfil' => 'desenvolvimento',
                'tomador_tipo' => 'pj',
                'tomador_documento' => '12.abc.345/01de-35',
                'tomador_nome' => 'Velunora Tecnologia Ltda',
                'tomador_cidade' => 'Vitória',
                'tomador_uf' => 'ES',
                'local_prestacao_nome' => 'Santa Maria de Jetibá',
                'local_prestacao_ibge' => '3204559',
                'descricao' => 'Desenvolvimento de sistema',
                'valor' => '1500.00',
            ])
            ->assertSessionHasNoErrors();

        $nota = Nota::sole();
        $this->assertSame(self::CNPJ, $nota->tomador_documento);
        $this->assertSame('12.ABC.345/01DE-35', $nota->documentoDoTomador());
        $this->assertSame(self::CNPJ, (new PayloadDaNota)->montar($nota)['tomador']['cnpj']);
    }

    public function test_a_api_aceita_o_cnpj_alfanumerico_e_nao_o_aceita_como_cpf(): void
    {
        Http::fake();
        Aplicacao::factory()->comChave('chave-do-hotel')->create();
        $corpo = fn (string $tipo, string $referencia) => [
            'referencia' => $referencia,
            'tomador' => [
                'tipo' => $tipo,
                'documento' => '12.ABC.345/01DE-35',
                'nome' => 'Velunora Hotéis Ltda',
                'endereco' => ['cidade' => 'Vitória', 'uf' => 'ES'],
            ],
            'valor' => 199.90,
        ];

        $this->withHeaders(['x-api-key' => 'chave-do-hotel'])
            ->postJson('/api/notas', $corpo('pj', 'fatura-alfa-1'))
            ->assertStatus(201);
        $this->assertSame(self::CNPJ, Nota::sole()->tomador_documento);

        $this->withHeaders(['x-api-key' => 'chave-do-hotel'])
            ->postJson('/api/notas', $corpo('pf', 'fatura-alfa-2'))
            ->assertStatus(422)
            ->assertJsonValidationErrors('tomador.documento');
    }

    public function test_a_busca_na_receita_vai_com_o_cnpj_alfanumerico(): void
    {
        Http::fake(['*' => Http::response(['razao_social' => 'VELUNORA TECNOLOGIA LTDA'], 200)]);

        $this->actingAs(User::factory()->create(['papel' => 'emissor']))
            ->get(route('consultas.cnpj', ['cnpj' => '12abc34501de35']))
            ->assertOk()
            ->assertJson(['nome' => 'VELUNORA TECNOLOGIA LTDA']);

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/'.self::CNPJ));
    }
}

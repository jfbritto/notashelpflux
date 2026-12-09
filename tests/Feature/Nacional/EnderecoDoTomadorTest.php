<?php

namespace Tests\Feature\Nacional;

use App\Services\Emissor\Emissores;
use App\Services\Emissor\Nacional\EnderecoDoTomador;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * O endereço do tomador que o portal exige no software (E0239, regra 282):
 * completado pela Receita na criação da nota, ou a nota vai pela Notaas.
 */
class EnderecoDoTomadorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Http::preventStrayRequests();
        config(['fiscal.emissor' => 'nacional']);
    }

    /** Como os SaaS mandam: cidade e UF, sem o código IBGE. */
    private function daApi(array $mudancas = []): array
    {
        return array_merge([
            'origem' => 'helpcheck', 'referencia_externa' => 'fatura-1', 'perfil' => 'software',
            'tomador_tipo' => 'pj', 'tomador_documento' => '11222333000181', 'tomador_nome' => 'Cliente Velunora Ltda',
            'tomador_logradouro' => 'Rua das Flores, 10', 'tomador_cep' => '29055-450',
            'tomador_cidade' => 'Vitória', 'tomador_uf' => 'ES',
        ], $mudancas);
    }

    private function receita(): array
    {
        return [
            'razao_social' => 'CLIENTE VELUNORA LTDA', 'descricao_tipo_de_logradouro' => 'RUA',
            'logradouro' => 'DAS FLORES', 'numero' => '10', 'complemento' => 'SALA 2', 'bairro' => 'PRAIA DO CANTO',
            'municipio' => 'VITORIA', 'uf' => 'ES', 'cep' => '29055450', 'codigo_municipio_ibge' => 3205309,
        ];
    }

    public function test_com_cnpj_o_endereco_inteiro_vem_da_receita(): void
    {
        Http::fake(['brasilapi.com.br/api/cnpj/v1/11222333000181' => Http::response($this->receita())]);

        $dados = app(EnderecoDoTomador::class)->completar($this->daApi());

        $this->assertSame('3205309', $dados['tomador_ibge']);
        $this->assertSame('29055450', $dados['tomador_cep']);
        $this->assertSame('RUA DAS FLORES', $dados['tomador_logradouro']);
        $this->assertSame('10', $dados['tomador_numero']);
        $this->assertSame('PRAIA DO CANTO', $dados['tomador_bairro']);
        $this->assertSame('nacional', app(Emissores::class)->paraNovaNota($dados));
    }

    /** A Receita fora do ar: o IBGE sai do CEP, e o resto do que o SaaS mandou. */
    public function test_sem_a_receita_completa_pelo_cep(): void
    {
        Http::fake([
            'brasilapi.com.br/*' => Http::response('', 429),
            'minhareceita.org/*' => Http::response('', 503),
            'viacep.com.br/ws/29055450/json/' => Http::response(['logradouro' => 'Rua das Flores', 'bairro' => 'Praia do Canto', 'localidade' => 'Vitória', 'uf' => 'ES', 'ibge' => '3205309']),
        ]);

        $dados = app(EnderecoDoTomador::class)->completar($this->daApi());

        $this->assertSame('3205309', $dados['tomador_ibge']);
        $this->assertSame('Rua das Flores, 10', $dados['tomador_logradouro']);
        $this->assertSame('Praia do Canto', $dados['tomador_bairro']);
        $this->assertTrue(EnderecoDoTomador::completo($dados));
    }

    /** Sem endereço possível, a nota vai pela Notaas em vez de ir para uma recusa certa. */
    public function test_sem_endereco_completo_a_nota_vai_pela_notaas(): void
    {
        Http::fake(['*' => Http::response('', 503)]);

        $dados = app(EnderecoDoTomador::class)->completar($this->daApi(['tomador_cep' => null]));

        $this->assertFalse(EnderecoDoTomador::completo($dados));
        $this->assertSame('notaas', app(Emissores::class)->paraNovaNota($dados));
    }

    /** Na nutrição o IBS incide no prestador: paciente sem endereço segue pelo portal, sem consulta. */
    public function test_a_nutricao_nao_exige_nem_consulta(): void
    {
        Http::fake();
        $paciente = $this->daApi(['perfil' => 'nutricao', 'tomador_tipo' => 'pf', 'tomador_documento' => '52998224725', 'tomador_cep' => null, 'tomador_logradouro' => null]);

        $this->assertFalse(EnderecoDoTomador::exigido($paciente));
        $this->assertSame('nacional', app(Emissores::class)->paraNovaNota($paciente));
        Http::assertNothingSent();
    }

    public function test_endereco_ja_completo_nao_consulta_ninguem(): void
    {
        Http::fake();
        $completo = $this->daApi(['tomador_ibge' => '3205309', 'tomador_bairro' => 'Praia do Canto']);

        $this->assertSame($completo, app(EnderecoDoTomador::class)->completar($completo));
        Http::assertNothingSent();
    }
}

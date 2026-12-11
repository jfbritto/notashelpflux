<?php

namespace Tests\Feature;

use App\Services\Emissor\Nacional\ParametrizacaoIndisponivel;
use App\Services\Emissor\Nacional\ParametrizacaoMunicipal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\FalaComPortalNacionalDeTeste;
use Tests\TestCase;

/**
 * A leitura da parametrização dos municípios no ADN. As respostas simuladas
 * copiam o formato das reais, lidas com o certificado da HelpFlux em
 * 11/12/2026 (Santa Maria de Jetibá e o código inexistente 9999999).
 */
class ParametrizacaoMunicipalTest extends TestCase
{
    use FalaComPortalNacionalDeTeste, RefreshDatabase;

    private const ADN = self::ADN_DE_TESTE;

    private const SEM_CONVENIO = ['parametrosConvenio' => null, 'mensagem' => 'Convênio para o município não encontrado.'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->ligarAdnDeTeste();
    }

    public function test_le_o_convenio_no_formato_real(): void
    {
        Http::fake([self::ADN.'/3204559/convenio' => Http::response($this->convenioDoMunicipio())]);

        $convenio = app(ParametrizacaoMunicipal::class)->convenio('3204559');

        $this->assertSame(['ambiente' => 1, 'emissor' => 1], $convenio);
        $this->assertNull(ParametrizacaoMunicipal::problemaNoConvenio($convenio));
        Http::assertSent(fn (Request $r) => $r->url() === self::ADN.'/3204559/convenio' && $r->method() === 'GET');
    }

    public function test_municipio_sem_convenio_e_nulo(): void
    {
        Http::fake([self::ADN.'/*' => Http::response(self::SEM_CONVENIO, 404)]);

        $this->assertNull(app(ParametrizacaoMunicipal::class)->convenio('9999999'));
        $this->assertStringContainsString('não tem convênio', ParametrizacaoMunicipal::problemaNoConvenio(null));
    }

    /** Um 404 sem a mensagem do ADN é endereço errado, não município sem convênio. */
    public function test_404_sem_a_mensagem_do_adn_nao_vira_sem_convenio(): void
    {
        Http::fake([self::ADN.'/*' => Http::response('<html>Not Found</html>', 404)]);

        $this->expectException(ParametrizacaoIndisponivel::class);
        app(ParametrizacaoMunicipal::class)->convenio('3204559');
    }

    public function test_so_passa_com_as_duas_adesoes(): void
    {
        $this->assertStringContainsString('não aderiu ao Ambiente Nacional', ParametrizacaoMunicipal::problemaNoConvenio(['ambiente' => 0, 'emissor' => 1]));
        $this->assertStringContainsString('não ao emissor nacional', ParametrizacaoMunicipal::problemaNoConvenio(['ambiente' => 1, 'emissor' => 0]));
        // O -1 do OpenAPI não tem descrição: não passa.
        $this->assertNotNull(ParametrizacaoMunicipal::problemaNoConvenio(['ambiente' => -1, 'emissor' => 1]));
    }

    public function test_resposta_que_nao_se_entende_nao_vira_convenio(): void
    {
        Http::fake([self::ADN.'/*' => Http::response('erro', 500)]);

        $this->expectException(ParametrizacaoIndisponivel::class);
        app(ParametrizacaoMunicipal::class)->convenio('3204559');
    }

    public function test_le_os_servicos_pelo_ctribnac_com_cache(): void
    {
        $hoje = now('America/Sao_Paulo')->format('Y-m-d');
        Http::fake([self::ADN."/3204559/{$hoje}/servicos" => Http::response($this->servicosDoMunicipio('3204559', ['010101', '010501', '041001']))]);
        $parametrizacao = app(ParametrizacaoMunicipal::class);

        $servicos = $parametrizacao->servicos('3204559', now('America/Sao_Paulo'));
        $parametrizacao->servicos('3204559', now('America/Sao_Paulo'));

        $this->assertSame(['010101', '010501', '041001'], array_keys($servicos));
        $this->assertSame('Serviço 010501.', $servicos['010501']);
        Http::assertSentCount(1);
    }

    public function test_servicos_de_municipio_sem_convenio_trazem_a_mensagem_do_adn(): void
    {
        Http::fake([self::ADN.'/*' => Http::response(['codigoMunicipio' => null, 'competencia' => null, 'servicos' => null, 'mensagem' => 'Convênio para o município não encontrado.'], 404)]);

        $this->expectExceptionMessage('Convênio para o município não encontrado.');
        app(ParametrizacaoMunicipal::class)->servicos('9999999', now());
    }

    public function test_sem_o_certificado_da_helpflux_nao_consulta(): void
    {
        config(['fiscal.nacional.certificado' => null]);
        Http::fake();

        try {
            app(ParametrizacaoMunicipal::class)->convenio('3204559');
            $this->fail('Consultou sem certificado.');
        } catch (ParametrizacaoIndisponivel $e) {
            $this->assertStringContainsString('Sem o certificado da HelpFlux', $e->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_codigo_de_municipio_invalido_nao_vai_ao_adn(): void
    {
        Http::fake();

        $this->expectException(ParametrizacaoIndisponivel::class);

        try {
            app(ParametrizacaoMunicipal::class)->convenio('../3204559');
        } finally {
            Http::assertNothingSent();
        }
    }
}

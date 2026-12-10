<?php

namespace Tests\Feature\Nacional;

use App\Models\Empresa;
use App\Models\User;
use App\Services\Emissor\Nacional\SefinNacional;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\FalaComPortalNacionalDeTeste;
use Tests\TestCase;

/**
 * `nacional:certificado` e `nacional:testar`, os dois comandos da
 * implantação do Portal Nacional.
 */
class ComandosNacionalTest extends TestCase
{
    use FalaComPortalNacionalDeTeste;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->ligarPortalNacionalDeTeste();
    }

    public function test_o_certificado_mostra_titular_e_validade_sem_a_senha(): void
    {
        $this->artisan('nacional:certificado')
            ->expectsOutputToContain('EMPRESA DE TESTE VELUNORA LTDA')
            ->expectsOutputToContain('(o do prestador)')
            ->expectsOutputToContain('faltam')
            ->doesntExpectOutputToContain(self::SENHA_DE_TESTE)
            ->assertSuccessful();
    }

    public function test_certificado_de_outro_cnpj_ou_ausente_falha(): void
    {
        $this->usarCertificadoDeTeste('11222333000181');
        $this->artisan('nacional:certificado')->expectsOutputToContain('é de outro CNPJ')->assertFailed();

        config(['fiscal.nacional.certificado' => '']);
        $this->artisan('nacional:certificado')->expectsOutputToContain('não configurado')->assertFailed();
    }

    public function test_certificado_perto_de_vencer_avisa(): void
    {
        $this->usarCertificadoDeTeste(Empresa::principal()->cnpj, dias: 10);

        $this->artisan('nacional:certificado')->expectsOutputToContain('renove o certificado')->assertSuccessful();
    }

    /** O perfil é o da empresa, no banco (fase 2 do multiempresa). */
    public function test_perfil_que_a_empresa_nao_tem_falha_antes_de_montar_a_dps(): void
    {
        Http::fake();

        $this->artisan('nacional:testar', ['--so-validar' => true, '--perfil' => 'consultoria'])
            ->expectsOutputToContain('Perfil desconhecido: consultoria. Use um de: software, desenvolvimento, nutricao.')
            ->assertFailed();

        Http::assertNothingSent();
    }

    public function test_so_validar_nao_envia_nem_gasta_numero(): void
    {
        Http::fake();

        $this->artisan('nacional:testar', ['--so-validar' => true, '--perfil' => 'nutricao'])
            ->expectsOutputToContain('A DPS passa no esquema 1.02.')
            ->assertSuccessful();

        Http::assertNothingSent();
        $this->assertDatabaseCount('sequencias', 0);
    }

    /**
     * Mesmo com NACIONAL_AMBIENTE=producao, o comando só fala com a
     * produção restrita: não existe caminho dele para nota de verdade.
     */
    public function test_a_volta_completa_so_vai_a_producao_restrita(): void
    {
        config([
            'fiscal.nacional.ambiente' => 'producao',
            'fiscal.nacional.enderecos.producao' => ['sefin' => 'https://sefin.producao.test/SefinNacional'],
        ]);
        Http::fake([
            'sefin.nacional.test/SefinNacional/nfse' => Http::response($this->respostaDeEmissao(), 201),
            'sefin.nacional.test/SefinNacional/nfse/*/eventos' => Http::response(['eventoXmlGZipB64' => SefinNacional::compactar('<evento/>')], 201),
            'sefin.nacional.test/SefinNacional/nfse/*/eventos/101101/1' => Http::response(['eventoXmlGZipB64' => SefinNacional::compactar('<evento/>')]),
            'sefin.nacional.test/SefinNacional/nfse/*' => Http::response(['nfseXmlGZipB64' => SefinNacional::compactar($this->nfseDeTeste())]),
        ]);

        $this->artisan('nacional:testar')
            ->expectsOutputToContain('NFS-e emitida: nº 7')
            ->expectsOutputToContain('DANFSe gerado')
            ->expectsOutputToContain('Nota cancelada')
            ->assertSuccessful();

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'producao.test'));
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/nfse')
            && str_contains((string) SefinNacional::descompactar($r['dpsXmlGZipB64']), '<tpAmb>2</tpAmb>'));
        // O número vem do relógio (ymdHis), não da tabela de sequências.
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/nfse')
            && str_contains((string) SefinNacional::descompactar($r['dpsXmlGZipB64']), '<nDPS>'.now('America/Sao_Paulo')->format('ymd')));
        $this->assertDatabaseCount('sequencias', 0);
        $this->assertDatabaseCount('notas', 0);
    }

    // ------------------------------------------------- aviso na lista

    private function avisoNaLista(User $usuario): ?string
    {
        $html = $this->actingAs($usuario)->get(route('notas.index'))->assertOk()->getContent();

        return preg_match('/<p[^>]*data-aviso-do-certificado[^>]*>(.*?)<\/p>/s', $html, $m) ? trim($m[1]) : null;
    }

    public function test_o_admin_e_avisado_quando_o_certificado_vai_vencer(): void
    {
        config(['fiscal.emissor' => 'nacional']);
        $this->usarCertificadoDeTeste(Empresa::principal()->cnpj, dias: 10);

        $this->assertStringContainsString('Envie o novo na aba Certificado', $this->avisoNaLista(User::factory()->create(['papel' => 'admin'])));
        $this->assertNull($this->avisoNaLista(User::factory()->create()));
    }

    /** Com o certificado, o admin pode escolher o portal na tela: o aviso vale mesmo com a Notaas como padrão. */
    public function test_o_aviso_vale_com_o_portal_so_como_escolha_da_tela(): void
    {
        config(['fiscal.emissor' => 'notaas']);
        $this->usarCertificadoDeTeste(Empresa::principal()->cnpj, dias: 10);

        $this->assertStringContainsString('Envie o novo na aba Certificado', $this->avisoNaLista(User::factory()->create(['papel' => 'admin'])));
    }

    public function test_sem_aviso_com_certificado_folgado_ou_sem_o_nacional_em_uso(): void
    {
        $admin = User::factory()->create(['papel' => 'admin']);

        config(['fiscal.emissor' => 'nacional']);
        $this->assertNull($this->avisoNaLista($admin));

        Cache::flush();
        config(['fiscal.emissor' => 'notaas', 'fiscal.nacional.certificado' => '']);
        $this->assertNull($this->avisoNaLista($admin));
    }

    public function test_sem_certificado_com_o_nacional_em_uso_o_admin_sabe(): void
    {
        config(['fiscal.emissor' => 'nacional', 'fiscal.nacional.certificado' => '']);

        $this->assertStringContainsString('não está emitindo', $this->avisoNaLista(User::factory()->create(['papel' => 'admin'])));
    }

    public function test_recusa_na_producao_restrita_mostra_os_erros(): void
    {
        Http::fake(['sefin.nacional.test/SefinNacional/nfse' => Http::response($this->respostaDeRecusa('E0160', 'Opção do Simples diverge do cadastro'), 400)]);

        $this->artisan('nacional:testar')
            ->expectsOutputToContain('Emissão recusada (HTTP 400)')
            ->expectsOutputToContain('E0160')
            ->assertFailed();
    }
}

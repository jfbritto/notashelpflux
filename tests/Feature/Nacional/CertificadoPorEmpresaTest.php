<?php

namespace Tests\Feature\Nacional;

use App\Models\CertificadoA1;
use App\Models\Empresa;
use App\Models\Nota;
use App\Models\Perfil;
use App\Models\User;
use App\Notifications\CertificadoPedeAtencao;
use App\Services\CancelarNota;
use App\Services\Emissor\Emissores;
use App\Services\Emissor\Nacional\Certificado;
use App\Services\Emissor\Nacional\CertificadoRecusado;
use App\Services\Emissor\Nacional\DocumentosDaNota;
use App\Services\Emissor\Nacional\DpsNacional;
use App\Services\Emissor\Nacional\SefinNacional;
use App\Services\Emissor\Nacional\TrocarCertificado;
use App\Services\Emissor\NacionalEmissor;
use App\Services\EmitirNota;
use App\Support\ChaveDeAcesso;
use App\Support\EmpresaAtual;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\FalaComPortalNacionalDeTeste;
use Tests\TestCase;

/**
 * Multiempresa, fase 2: cada empresa emite com o próprio certificado A1, a
 * própria série e o próprio contador da DPS. O certificado do .env é só da
 * HelpFlux, e o aviso de vencimento de uma empresa não chega à outra.
 */
class CertificadoPorEmpresaTest extends TestCase
{
    use FalaComPortalNacionalDeTeste;
    use RefreshDatabase;

    private const SEFIN = 'sefin.nacional.test/SefinNacional';

    private const CNPJ_DA_QUINTAVALE = '11444777000161';

    private Empresa $quintavale;

    private User $masterDaQuintavale;

    /** @var list<string> o CNPJ do certificado de cada conexão com a Sefin, na ordem */
    private array $conexoes = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        // O .env com o certificado da HelpFlux.
        $this->ligarPortalNacionalDeTeste();
        config(['fiscal.emissor' => 'nacional']);

        $this->quintavale = Empresa::factory()->create([
            'nome' => 'Quintavale',
            'razao_social' => 'QUINTAVALE SERVICOS LTDA',
            'cnpj' => self::CNPJ_DA_QUINTAVALE,
            'serie_dps' => '00002',
        ]);
        $this->masterDaQuintavale = User::factory()->create(['papel' => 'admin', 'empresa_id' => $this->quintavale->id]);
        foreach (['software', 'desenvolvimento', 'nutricao'] as $chave) {
            Perfil::factory()->create(['empresa_id' => $this->quintavale->id, 'chave' => $chave]);
        }
    }

    protected function tearDown(): void
    {
        Cache::flush();
        parent::tearDown();
    }

    public function test_a_nota_de_cada_empresa_sai_com_o_certificado_a_serie_e_o_contador_dela(): void
    {
        $this->darCertificadoAQuintavale();
        // O contador da HelpFlux de antes do multiempresa continua de onde estava.
        DB::table('sequencias')->insert(['nome' => 'dps:producao_restrita:00001', 'valor' => 41]);
        $this->portal(['POST '.self::SEFIN.'/nfse' => fn (Request $r) => Http::response($this->respostaDeEmissao($this->chaveDa($r)), 201)]);
        // A conferência da troca, acima, também foi uma conexão.
        $this->conexoes = [];

        $daHelpflux = $this->emitir();
        EmpresaAtual::fixar($this->quintavale->id);
        $daQuintavale = $this->emitir();

        $this->assertSame('emitida', $daHelpflux->status);
        $this->assertSame('emitida', $daQuintavale->status);
        $this->assertSame(DpsNacional::id(Empresa::principal(), '00001', 42), $daHelpflux->chave_idempotencia);
        $this->assertSame(DpsNacional::id($this->quintavale, '00002', 1), $daQuintavale->chave_idempotencia);
        $this->assertSame(self::CNPJ_DA_QUINTAVALE, ChaveDeAcesso::cnpj($daQuintavale->id_no_emissor));

        // Assinada e enviada com o certificado de cada uma.
        $this->assertSame('58063432000121', $this->cnpjDaAssinatura($daHelpflux->corpo_enviado));
        $this->assertSame(self::CNPJ_DA_QUINTAVALE, $this->cnpjDaAssinatura($daQuintavale->corpo_enviado));
        $this->assertSame(['58063432000121', self::CNPJ_DA_QUINTAVALE], $this->conexoes);

        $this->assertEquals([
            'dps:producao_restrita:00001' => 42,
            "dps:{$this->quintavale->id}:producao_restrita:00002" => 1,
        ], DB::table('sequencias')->pluck('valor', 'nome')->map(fn ($v) => (int) $v)->all());
    }

    public function test_sem_certificado_proprio_a_outra_empresa_nao_emite_nem_com_o_do_env(): void
    {
        Http::fake();

        $this->assertTrue(Certificado::configurado(Empresa::principal()));
        $this->assertFalse(Certificado::configurado($this->quintavale));
        $this->assertArrayNotHasKey('nacional', Emissores::disponiveis($this->quintavale));

        EmpresaAtual::fixar($this->quintavale->id);
        $nota = $this->emitir();

        $this->assertSame('erro', $nota->status);
        $this->assertStringContainsString('ainda não tem certificado A1', $nota->erro);
        $this->assertNull($nota->chave_idempotencia);
        $this->assertDatabaseCount('sequencias', 0);
        Http::assertNothingSent();
    }

    public function test_cancelamento_e_consulta_pela_chave_vao_com_o_certificado_da_empresa_da_nota(): void
    {
        $this->darCertificadoAQuintavale();
        $chave = $this->chave(self::CNPJ_DA_QUINTAVALE, 5);
        $nota = Nota::factory()->emitida()->create([
            'empresa_id' => $this->quintavale->id,
            'emissor' => 'nacional',
            'id_no_emissor' => $chave,
            'chave_acesso' => $chave,
        ]);
        DocumentosDaNota::guardar($nota, 'xml', $this->nfseDeTeste($chave, '5'));
        $this->portal([
            'POST '.self::SEFIN."/nfse/{$chave}/eventos" => Http::response(['eventoXmlGZipB64' => SefinNacional::compactar('<evento>ok</evento>')], 201),
            'GET '.self::SEFIN.'/nfse/*/eventos/101101/1' => Http::response(['erro' => ['codigo' => 'E404']], 404),
            'GET '.self::SEFIN.'/nfse/*' => fn (Request $r) => Http::response(['nfseXmlGZipB64' => SefinNacional::compactar($this->nfseDeTeste(Str::afterLast($r->url(), '/')))]),
        ]);

        $this->assertTrue(app(CancelarNota::class)->cancelar($nota, 'Serviço cobrado em duplicidade')['ok']);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && str_contains(SefinNacional::descompactar($r['pedidoRegistroEventoXmlGZipB64']), '<CNPJAutor>'.self::CNPJ_DA_QUINTAVALE.'</CNPJAutor>'));

        // Só a chave, sem nota aqui: a empresa sai do CNPJ que está nela.
        $this->assertSame('emitida', app(NacionalEmissor::class)->consultar($this->chave(self::CNPJ_DA_QUINTAVALE, 6))['status']);
        $this->assertSame([self::CNPJ_DA_QUINTAVALE], array_values(array_unique($this->conexoes)));

        // A chave de um CNPJ que não é de nenhuma empresa daqui não vai à Sefin.
        $this->conexoes = [];
        $this->assertSame(['status' => 'processando'], app(NacionalEmissor::class)->consultar($this->chave('11222333000181', 1)));
        $this->assertSame([], $this->conexoes);
    }

    public function test_a_troca_pela_aba_e_do_certificado_da_empresa_de_quem_envia(): void
    {
        $this->portal(['GET '.self::SEFIN.'/dps/*' => Http::response(['erro' => [['codigo' => 'E404']]], 404)]);
        $daHelpflux = app(TrocarCertificado::class)->trocar(
            $this->pfxDeTeste('58063432000121', 400), self::SENHA_DE_TESTE, User::factory()->create(['papel' => 'admin']),
        );

        try {
            app(TrocarCertificado::class)->trocar($this->pfxDeTeste('58063432000121', 400), self::SENHA_DE_TESTE, $this->masterDaQuintavale);
            $this->fail('O certificado da HelpFlux não pode entrar na Quintavale.');
        } catch (CertificadoRecusado $e) {
            $this->assertStringContainsString('11.444.777/0001-61', $e->getMessage());
        }

        $daQuintavale = $this->darCertificadoAQuintavale();

        $this->assertSame($this->quintavale->id, $daQuintavale->empresa_id);
        $this->assertSame(Empresa::PRINCIPAL, $daHelpflux->empresa_id);
        // A troca da Quintavale não aposenta o da HelpFlux.
        $this->assertNull($daHelpflux->refresh()->substituido_em);
        $this->assertNotNull($daHelpflux->pfx);
        $this->assertSame($daHelpflux->id, Certificado::ativo(Empresa::principal())->registro()->id);
        $this->assertSame($daQuintavale->id, Certificado::ativo($this->quintavale)->registro()->id);
        $this->assertSame(2, CertificadoA1::withoutGlobalScope('empresa')->emUso()->count());
    }

    public function test_o_aviso_do_vencimento_e_de_cada_empresa(): void
    {
        Notification::fake();
        $this->darCertificadoAQuintavale();
        // O da HelpFlux, no .env, a 15 dias do fim; o da Quintavale, em dia.
        $this->usarCertificadoDeTeste(Empresa::principal()->cnpj, 16);
        $masterDaHelpflux = User::factory()->create(['papel' => 'admin']);

        // A Quintavale abre primeiro: o que ela guarda no cache (nada a
        // avisar) não pode esconder o aviso da HelpFlux, nem o contrário.
        $this->actingAs($this->masterDaQuintavale)->get(route('notas.index'))->assertDontSee('data-aviso-do-certificado', false);
        $this->actingAs($masterDaHelpflux)->get(route('notas.index'))->assertSee('data-aviso-do-certificado', false);
        $this->actingAs($this->masterDaQuintavale)->get(route('notas.index'))->assertDontSee('data-aviso-do-certificado', false);

        $this->artisan('nacional:avisar-certificado')
            ->expectsOutput('Quintavale: nada a avisar hoje.')
            ->assertSuccessful();
        Notification::assertSentTo($masterDaHelpflux, CertificadoPedeAtencao::class,
            fn (CertificadoPedeAtencao $aviso) => $aviso->toMail($masterDaHelpflux)->subject === 'O certificado A1 da HelpFlux vence em 15 dias');
        Notification::assertNotSentTo($this->masterDaQuintavale, CertificadoPedeAtencao::class);
    }

    /**
     * A conta da Notaas é da HelpFlux, e o prestador não vai no corpo: a nota
     * de outra empresa sairia lá com o CNPJ da HelpFlux. Fora dela, só o
     * portal, nem como escolha nem como desvio da nota sem endereço.
     */
    public function test_a_notaas_e_so_da_helpflux(): void
    {
        config(['fiscal.emissor' => 'notaas']);
        $semEndereco = ['perfil' => 'software', 'tomador_tipo' => 'pj', 'tomador_documento' => '11222333000181'];
        $daQuintavale = ['empresa_id' => $this->quintavale->id] + $semEndereco;

        $this->assertSame('nacional', app(Emissores::class)->paraNovaNota($daQuintavale));
        $this->assertSame('nacional', app(Emissores::class)->paraNovaNota($daQuintavale, 'notaas'));
        $this->assertSame('nacional', app(Emissores::class)->paraNovaNota($daQuintavale, 'nacional'));
        // A HelpFlux segue como antes: a nota sem endereço vai pela Notaas.
        $this->assertSame('notaas', app(Emissores::class)->paraNovaNota(['empresa_id' => Empresa::PRINCIPAL] + $semEndereco, 'nacional'));

        $this->darCertificadoAQuintavale();
        $this->assertSame(['nacional' => 'Portal Nacional'], Emissores::disponiveis($this->quintavale));
        $this->assertSame(['notaas', 'nacional'], array_keys(Emissores::disponiveis(Empresa::principal())));

        // Na tela, a Notaas não é opção, e o endereço que o portal exige é cobrado.
        $this->portal([]);
        $this->actingAs($this->masterDaQuintavale)
            ->post(route('notas.store'), [
                'emissor' => 'notaas', 'perfil' => 'desenvolvimento', 'tomador_tipo' => 'pj',
                'tomador_documento' => '11.222.333/0001-81', 'tomador_nome' => 'Cliente Quintavale',
                'descricao' => 'Desenvolvimento', 'valor' => '100.00',
            ])
            ->assertSessionHasErrors(['emissor', 'tomador_cep', 'tomador_logradouro', 'tomador_bairro', 'tomador_ibge']);
        $this->assertSame(0, Nota::withoutGlobalScope('empresa')->count());
        Http::assertNothingSent();
    }

    public function test_o_nacional_certificado_confere_o_da_empresa_pedida(): void
    {
        $this->artisan('nacional:certificado', ['--empresa' => $this->quintavale->id])
            ->expectsOutputToContain('ainda não tem certificado A1')
            ->assertFailed();

        $this->darCertificadoAQuintavale();

        $this->artisan('nacional:certificado', ['--empresa' => $this->quintavale->id])
            ->expectsOutputToContain('QUINTAVALE SERVICOS LTDA')
            ->expectsOutputToContain(self::CNPJ_DA_QUINTAVALE.' (o do prestador)')
            ->expectsOutputToContain('00002')
            ->assertSuccessful();
    }

    public function test_a_chave_de_acesso_diz_o_cnpj_do_emitente(): void
    {
        $this->assertSame('58063432000121', ChaveDeAcesso::cnpj(self::CHAVE_DE_TESTE));
        // O 1.02 tem letras no código final.
        $this->assertSame('58063432000121', ChaveDeAcesso::cnpj('320455922580634320001210000000000001261200001S8802'));
        $this->assertNull(ChaveDeAcesso::cnpj('NFS'.self::CHAVE_DE_TESTE));
        $this->assertNull(ChaveDeAcesso::cnpj(null));
    }

    // ------------------------------------------------- apoio

    private function darCertificadoAQuintavale(): CertificadoA1
    {
        $this->portal(['GET '.self::SEFIN.'/dps/*' => Http::response(['erro' => [['codigo' => 'E404']]], 404)]);

        return app(TrocarCertificado::class)->trocar($this->pfxDeTeste(self::CNPJ_DA_QUINTAVALE), self::SENHA_DE_TESTE, $this->masterDaQuintavale);
    }

    private function emitir(): Nota
    {
        return app(EmitirNota::class)->emitir(Arr::except(Nota::factory()->raw(['empresa_id' => EmpresaAtual::id() ?? Empresa::PRINCIPAL]), 'status'));
    }

    /** Uma chave de acesso de teste do CNPJ pedido, no município da empresa dele. */
    private function chave(string $cnpj, int $numero): string
    {
        $municipio = Empresa::where('cnpj', $cnpj)->value('codigo_municipio') ?? '3204559';

        return $municipio.'22'.$cnpj.str_pad((string) $numero, 13, '0', STR_PAD_LEFT).'2612'.'1234567890';
    }

    /** A chave que a Sefin devolveria para a DPS do pedido. */
    private function chaveDa(Request $pedido): string
    {
        preg_match('#<CNPJ>(\d{14})</CNPJ>#', SefinNacional::descompactar($pedido['dpsXmlGZipB64']), $cnpj);
        preg_match('#<nDPS>(\d+)</nDPS>#', SefinNacional::descompactar($pedido['dpsXmlGZipB64']), $numero);

        return $this->chave($cnpj[1], (int) $numero[1]);
    }

    /** O CNPJ do certificado que assinou o XML (o fim do nome comum, como nos da ICP-Brasil). */
    private function cnpjDaAssinatura(string $xml): string
    {
        preg_match('#<X509Certificate>([^<]+)</X509Certificate>#', $xml, $base64);
        $pem = "-----BEGIN CERTIFICATE-----\n".chunk_split(preg_replace('/\s+/', '', $base64[1]), 64, "\n").'-----END CERTIFICATE-----';

        return Str::afterLast(openssl_x509_parse($pem)['subject']['CN'], ':');
    }

    /**
     * A Sefin simulada, guardando o CNPJ do certificado de cada conexão.
     *
     * @param  array<string, mixed>  $rotas  "MÉTODO host/caminho" com curinga
     */
    private function portal(array $rotas): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();

        Http::fake(function (Request $pedido, array $opcoes) use ($rotas) {
            $this->conexoes[] = Str::afterLast(openssl_x509_parse((string) file_get_contents($opcoes['cert']))['subject']['CN'], ':');
            $endereco = parse_url($pedido->url(), PHP_URL_HOST).parse_url($pedido->url(), PHP_URL_PATH);

            foreach ($rotas as $rota => $resposta) {
                [$metodo, $padrao] = explode(' ', $rota, 2);

                if ($pedido->method() === $metodo && Str::is($padrao, $endereco)) {
                    return is_callable($resposta) ? $resposta($pedido) : $resposta;
                }
            }

            return Http::response('rota não simulada: '.$pedido->method().' '.$endereco, 599);
        });
    }
}

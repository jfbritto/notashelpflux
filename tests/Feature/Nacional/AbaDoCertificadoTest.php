<?php

namespace Tests\Feature\Nacional;

use App\Models\CertificadoA1;
use App\Models\Empresa;
use App\Models\User;
use App\Services\Emissor\Nacional\Certificado;
use App\Services\Emissor\Nacional\CertificadoIndisponivel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FalaComPortalNacionalDeTeste;
use Tests\TestCase;

/**
 * A aba Certificado (09/12/2026): a troca do A1 pela tela, com todas as
 * conferências antes de o novo entrar no lugar, e a guarda cifrada.
 */
class AbaDoCertificadoTest extends TestCase
{
    use FalaComPortalNacionalDeTeste;
    use RefreshDatabase;

    private const SENHA_NOVA = 'senha-do-a1-novo';

    private const DPS = 'sefin.nacional.test/SefinNacional/dps/*';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        // O do .env: um ano de validade.
        $this->ligarPortalNacionalDeTeste();
        $this->admin = User::factory()->create(['papel' => 'admin', 'name' => 'João Velunora']);
        // A Sefin aceita: a DPS que não existe dá 404.
        Http::fake([self::DPS => Http::response(['erro' => [['codigo' => 'E404']]], 404)]);
    }

    protected function tearDown(): void
    {
        Cache::flush();
        parent::tearDown();
    }

    // ------------------------------------------------- acesso

    public function test_so_o_admin_com_a_senha_confirmada_chega_na_aba(): void
    {
        // A chave que assina as notas: a senha do login de novo antes.
        $this->actingAs($this->admin)->get(route('certificado.index'))->assertRedirect(route('password.confirm'));

        $this->actingAs(User::factory()->create(['papel' => 'emissor']))
            ->withSession(['auth.password_confirmed_at' => now()->unix()])
            ->get(route('certificado.index'))
            ->assertForbidden();

        $this->comoAdmin()->get(route('certificado.index'))
            ->assertOk()
            ->assertSee('EMPRESA DE TESTE VELUNORA LTDA:58063432000121')
            ->assertSee('Arquivo do servidor (NACIONAL_CERTIFICADO no .env)')
            ->assertSee('data-estado="em_dia"', false);
    }

    public function test_a_aba_aparece_so_para_o_admin(): void
    {
        $this->actingAs($this->admin)->get(route('notas.index'))->assertSee(route('certificado.index'));
        $this->actingAs(User::factory()->create(['papel' => 'emissor']))->get(route('notas.index'))
            ->assertDontSee(route('certificado.index'));
    }

    // ------------------------------------------------- a troca

    public function test_a_troca_guarda_cifrado_e_o_novo_passa_a_valer(): void
    {
        $this->enviar($this->pfxDeTeste('58063432000121', 400, self::SENHA_NOVA))
            ->assertRedirect(route('certificado.index'))
            ->assertSessionHas('sucesso', fn ($m) => str_contains($m, 'Certificado trocado'));

        $ativo = Certificado::ativo(Empresa::principal());
        $this->assertNotNull($ativo->registro());
        $this->assertSame($this->admin->id, $ativo->registro()->enviado_por);
        $this->assertTrue($ativo->validoAte()->isAfter(now()->addDays(398)));

        // No banco, nem a senha nem o .pfx aparecem: só o cifrado.
        $linha = (array) DB::table('certificados_a1')->first();
        $this->assertStringNotContainsString(self::SENHA_NOVA, $linha['senha']);
        $this->assertStringNotContainsString('MII', $linha['pfx']);
        $this->assertArrayNotHasKey('senha', CertificadoA1::first()->toArray());

        // Conferido com a Sefin antes de entrar.
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && preg_match('#/dps/\d{42}$#', $r->url()) === 1);

        $this->comoAdmin()->get(route('certificado.index'))
            ->assertSee('Enviado nesta aba')
            ->assertSee('por João Velunora');
    }

    public function test_a_troca_seguinte_apaga_o_anterior_e_deixa_o_historico(): void
    {
        $this->enviar($this->pfxDeTeste('58063432000121', 400, self::SENHA_NOVA))->assertSessionHasNoErrors();
        $this->enviar($this->pfxDeTeste('58063432000121', 500, self::SENHA_NOVA))->assertSessionHasNoErrors();

        [$anterior, $atual] = CertificadoA1::orderBy('id')->get()->all();
        $this->assertNotNull($anterior->substituido_em);
        $this->assertNull($anterior->getRawOriginal('pfx'));
        $this->assertNull($anterior->getRawOriginal('senha'));
        $this->assertNull($atual->substituido_em);
        $this->assertSame($atual->id, Certificado::ativo(Empresa::principal())->registro()->id);

        $this->comoAdmin()->get(route('certificado.index'))->assertSee('Certificados anteriores');
    }

    /**
     * Muita autoridade certificadora entrega o A1 em RC2, que o OpenSSL 3 do
     * PHP não lê: a troca converte pela linha de comando e guarda no formato
     * atual, que o PHP lê sem ajuda.
     */
    public function test_o_pfx_no_formato_antigo_e_convertido(): void
    {
        $legado = $this->pfxLegado($this->pfxDeTeste('58063432000121', 400));

        $this->enviar($legado, self::SENHA_DE_TESTE)->assertSessionHasNoErrors();

        $guardado = base64_decode(CertificadoA1::sole()->pfx);
        $this->assertTrue(openssl_pkcs12_read($guardado, $partes, self::SENHA_DE_TESTE));
        $this->assertSame('58063432000121', Certificado::ativo(Empresa::principal())->cnpj());
    }

    /** O middleware que apara o formulário não pode mexer na senha do .pfx. */
    public function test_a_senha_vai_sem_aparar_os_espacos(): void
    {
        $this->enviar($this->pfxDeTeste('58063432000121', 400, ' senha com espaço '), ' senha com espaço ')
            ->assertSessionHasNoErrors();

        $this->assertSame(' senha com espaço ', CertificadoA1::sole()->senha);
    }

    // ------------------------------------------------- as recusas

    /** @return array<string, array{0: callable(self): string, 1: string, 2?: string}> */
    public static function recusas(): array
    {
        return [
            'senha errada' => [fn (self $t) => $t->pfxDeTeste('58063432000121', 400, self::SENHA_NOVA), 'a senha não confere', 'outra-senha'],
            'outro CNPJ' => [fn (self $t) => $t->pfxDeTeste('11222333000181', 400, self::SENHA_NOVA), 'não do CNPJ da empresa (58.063.432/0001-21)'],
            'vence antes do atual' => [fn (self $t) => $t->pfxDeTeste('58063432000121', 200, self::SENHA_NOVA), 'antes do que está em uso'],
        ];
    }

    #[DataProvider('recusas')]
    public function test_a_recusa_deixa_o_atual_em_uso(callable $pfx, string $motivo, string $senha = self::SENHA_NOVA): void
    {
        $this->enviar($pfx($this), $senha)
            ->assertSessionHasErrors('certificado');
        $this->assertErroContem($motivo);

        $this->assertSame(0, CertificadoA1::count());
        $this->assertNull(Certificado::ativo(Empresa::principal())->registro());
    }

    public function test_certificado_vencido_e_recusado(): void
    {
        $pfx = $this->pfxDeTeste('58063432000121', 1, self::SENHA_NOVA);
        $this->travel(2)->days();
        // O do .env (um ano) segue valendo.

        $this->enviar($pfx)->assertSessionHasErrors('certificado');
        $this->assertErroContem('venceu');
        $this->assertSame(0, CertificadoA1::count());
    }

    public function test_a_sefin_que_recusa_ou_nao_responde_barra_a_troca(): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([self::DPS => Http::response('', 403)]);
        $this->enviar($this->pfxDeTeste('58063432000121', 400, self::SENHA_NOVA))
            ->assertSessionHasErrors('certificado');
        $this->assertErroContem('A Sefin recusou o certificado (HTTP 403)');

        Http::swap(new Factory);
        Http::fake(fn () => throw new ConnectionException('cURL error 56: tlsv13 alert certificate required'));
        $this->enviar($this->pfxDeTeste('58063432000121', 400, self::SENHA_NOVA))
            ->assertSessionHasErrors('certificado');
        $this->assertErroContem('Sem resposta da Sefin');

        $this->assertSame(0, CertificadoA1::count());
    }

    /** Depois de um erro de validação, o formulário volta sem a senha. */
    public function test_a_senha_nunca_volta_para_a_sessao(): void
    {
        $this->comoAdmin()->post(route('certificado.store'), [
            'certificado' => UploadedFile::fake()->createWithContent('certificado.txt', 'não é um pfx'),
            'senha_do_certificado' => self::SENHA_NOVA,
        ])->assertSessionHasErrors('certificado');
        $this->assertErroContem('.pfx ou .p12');

        $this->assertNull(session('_old_input.senha_do_certificado'));

        $this->enviar($this->pfxDeTeste('11222333000181', 400, self::SENHA_NOVA))->assertSessionHasErrors('certificado');
        $this->assertNull(session('_old_input.senha_do_certificado'));
    }

    // ------------------------------------------------- depois da troca

    public function test_conferir_com_a_sefin_usa_o_certificado_em_uso(): void
    {
        $this->comoAdmin()->post(route('certificado.conferir'))
            ->assertSessionHas('sucesso', fn ($m) => str_contains($m, 'A Sefin aceitou'));

        Http::swap(new Factory);
        Http::fake([self::DPS => Http::response('', 401)]);
        $this->comoAdmin()->post(route('certificado.conferir'))
            ->assertSessionHas('erro', 'A Sefin recusou o certificado (HTTP 401).');
    }

    /** Com a APP_KEY trocada no servidor, o guardado não abre, e o aviso diz por quê. */
    public function test_o_guardado_que_nao_decifra_diz_o_motivo(): void
    {
        $this->enviar($this->pfxDeTeste('58063432000121', 400, self::SENHA_NOVA))->assertSessionHasNoErrors();
        DB::table('certificados_a1')->update(['pfx' => 'cifrado-com-outra-chave']);

        $this->expectException(CertificadoIndisponivel::class);
        $this->expectExceptionMessage('APP_KEY');
        Certificado::ativo(Empresa::principal());
    }

    // ------------------------------------------------- apoio

    private function assertErroContem(string $trecho): void
    {
        $this->assertStringContainsString($trecho, (string) session('errors')?->first('certificado'));
    }

    private function comoAdmin(): static
    {
        return $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => now()->unix()]);
    }

    private function enviar(string $pfx, string $senha = self::SENHA_NOVA): TestResponse
    {
        return $this->comoAdmin()->post(route('certificado.store'), [
            'certificado' => UploadedFile::fake()->createWithContent('certificado-a1.pfx', $pfx),
            'senha_do_certificado' => $senha,
        ]);
    }

    /** O mesmo certificado em RC2-40, pelo openssl da linha de comando. */
    private function pfxLegado(string $pfx): string
    {
        openssl_pkcs12_read($pfx, $partes, self::SENHA_DE_TESTE);
        $pasta = sys_get_temp_dir().'/pfx-legado-'.uniqid();
        mkdir($pasta, 0700);
        file_put_contents("{$pasta}/c.pem", $partes['cert']);
        file_put_contents("{$pasta}/k.pem", $partes['pkey']);
        $this->beforeApplicationDestroyed(fn () => array_map('unlink', glob("{$pasta}/*")) && rmdir($pasta));

        $resultado = Process::run([(string) config('fiscal.nacional.openssl'), 'pkcs12', '-export', '-legacy',
            '-inkey', "{$pasta}/k.pem", '-in', "{$pasta}/c.pem", '-out', "{$pasta}/legado.pfx", '-passout', 'pass:'.self::SENHA_DE_TESTE]);

        if (! $resultado->successful() || ! is_file("{$pasta}/legado.pfx")) {
            $this->markTestSkipped('O openssl desta máquina não gera .pfx no formato antigo.');
        }

        $legado = (string) file_get_contents("{$pasta}/legado.pfx");
        if (@openssl_pkcs12_read($legado, $ignorado, self::SENHA_DE_TESTE)) {
            $this->markTestSkipped('O PHP desta máquina lê RC2 sem conversão.');
        }
        while (openssl_error_string()) {
            // Limpa a fila de erros do OpenSSL para a leitura da troca.
        }

        return $legado;
    }
}

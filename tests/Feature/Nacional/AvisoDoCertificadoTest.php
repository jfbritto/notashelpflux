<?php

namespace Tests\Feature\Nacional;

use App\Models\Empresa;
use App\Models\User;
use App\Notifications\CertificadoPedeAtencao;
use App\Services\Emissor\Nacional\SituacaoDoCertificado;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\FalaComPortalNacionalDeTeste;
use Tests\TestCase;

/**
 * Os avisos do vencimento do A1 (09/12/2026): a faixa no topo para o admin
 * e o e-mail diário, nos dias certos e só para quem pode trocar.
 */
class AvisoDoCertificadoTest extends TestCase
{
    use FalaComPortalNacionalDeTeste;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ligarPortalNacionalDeTeste();
        $this->admin = User::factory()->create(['papel' => 'admin']);
        Cache::flush();
    }

    // ------------------------------------------------- a faixa

    public function test_a_faixa_aparece_so_para_o_admin_e_so_perto_do_vencimento(): void
    {
        $emissora = User::factory()->create(['papel' => 'emissor']);

        // Um ano de validade: nada.
        $this->actingAs($this->admin)->get(route('notas.index'))->assertDontSee('data-aviso-do-certificado', false);

        $this->usarCertificadoDeTeste(Empresa::principal()->cnpj, 20);
        SituacaoDoCertificado::esquecer(Empresa::principal());

        $this->actingAs($this->admin)->get(route('notas.index'))
            ->assertSee('data-aviso-do-certificado', false)
            ->assertSee('(faltam 19 dias)')
            ->assertSee('border-amber-200', false);
        $this->actingAs($emissora)->get(route('notas.index'))->assertDontSee('data-aviso-do-certificado', false);
    }

    public function test_a_semana_final_e_o_problema_ficam_em_vermelho(): void
    {
        $this->usarCertificadoDeTeste(Empresa::principal()->cnpj, 5);
        SituacaoDoCertificado::esquecer(Empresa::principal());
        $this->actingAs($this->admin)->get(route('notas.index'))->assertSee('border-red-200 bg-red-50', false);

        // O .pfx do servidor que não abre: o portal parou, e a faixa diz por quê.
        config(['fiscal.nacional.certificado_senha' => 'outra']);
        SituacaoDoCertificado::esquecer(Empresa::principal());
        $this->actingAs($this->admin)->get(route('notas.index'))
            ->assertSee('O Portal Nacional não está emitindo')
            ->assertSee('a senha não confere');
    }

    public function test_sem_o_portal_nacional_nao_ha_aviso(): void
    {
        config(['fiscal.nacional.certificado' => null, 'fiscal.nacional.certificado_senha' => null]);

        $this->assertSame(SituacaoDoCertificado::FORA_DE_USO, SituacaoDoCertificado::da(Empresa::principal())->estado);
        $this->actingAs($this->admin)->get(route('notas.index'))->assertDontSee('data-aviso-do-certificado', false);
    }

    // ------------------------------------------------- o e-mail

    public function test_o_email_sai_nos_dias_marcados(): void
    {
        Notification::fake();

        // 31 dias de validade, gerado agora: faltam 30 (o primeiro aviso).
        $this->usarCertificadoDeTeste(Empresa::principal()->cnpj, 31);
        $this->artisan('nacional:avisar-certificado')->assertSuccessful();
        Notification::assertSentTo($this->admin, CertificadoPedeAtencao::class, function (CertificadoPedeAtencao $aviso) {
            $email = $aviso->toMail($this->admin);

            return $email->subject === 'O certificado A1 da HelpFlux vence em 30 dias'
                && $email->actionUrl === route('certificado.index');
        });

        // Faltam 29: não é dia de aviso.
        Notification::fake();
        $this->usarCertificadoDeTeste(Empresa::principal()->cnpj, 30);
        $this->artisan('nacional:avisar-certificado')->expectsOutput('HelpFlux: nada a avisar hoje.')->assertSuccessful();
        Notification::assertNothingSent();
    }

    public function test_so_os_admins_recebem(): void
    {
        Notification::fake();
        $emissora = User::factory()->create(['papel' => 'emissor']);
        $this->usarCertificadoDeTeste(Empresa::principal()->cnpj, 8);

        $this->artisan('nacional:avisar-certificado')->assertSuccessful();

        Notification::assertSentTo($this->admin, CertificadoPedeAtencao::class);
        Notification::assertNotSentTo($emissora, CertificadoPedeAtencao::class);
    }

    public function test_com_problema_avisa_todo_dia(): void
    {
        Notification::fake();
        config(['fiscal.nacional.certificado_senha' => 'outra']);

        $this->artisan('nacional:avisar-certificado')->assertSuccessful();

        Notification::assertSentTo($this->admin, CertificadoPedeAtencao::class, fn (CertificadoPedeAtencao $aviso) => $aviso->toMail($this->admin)->subject === 'O certificado A1 da HelpFlux está com problema');
    }

    public function test_testar_manda_na_hora_e_avisa_quando_o_email_esta_desligado(): void
    {
        Notification::fake();
        config(['mail.default' => 'log']);

        $this->artisan('nacional:avisar-certificado', ['--testar' => true])
            ->expectsOutputToContain('MAIL_MAILER=log')
            ->assertSuccessful();

        Notification::assertSentTo($this->admin, CertificadoPedeAtencao::class, fn (CertificadoPedeAtencao $aviso) => $aviso->toMail($this->admin)->subject === 'Teste do aviso do certificado A1');
    }

    public function test_o_aviso_roda_todo_dia_as_8h_de_brasilia(): void
    {
        $evento = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'nacional:avisar-certificado'));

        $this->assertNotNull($evento);
        $this->assertSame('0 8 * * *', $evento->expression);
        $this->assertSame('America/Sao_Paulo', (string) $evento->timezone);
    }
}

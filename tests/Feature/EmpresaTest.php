<?php

namespace Tests\Feature;

use App\Models\Aplicacao;
use App\Models\Empresa;
use App\Models\Perfil;
use App\Models\User;
use App\Notifications\CertificadoPedeAtencao;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * A empresa como entidade (multiempresa, fase 1): a HelpFlux é a nº 1, com
 * os valores que o config/fiscal.php tinha, e o emitente sai dela.
 */
class EmpresaTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_helpflux_e_a_empresa_numero_1_com_os_valores_do_config(): void
    {
        $helpflux = Empresa::principal();

        $this->assertSame(1, $helpflux->id);
        $this->assertSame('58063432000121', $helpflux->cnpj);
        $this->assertSame('HELPFLUX SOLUCOES EM TECNOLOGIA LTDA', $helpflux->razao_social);
        $this->assertSame('3204559', $helpflux->codigo_municipio);
        $this->assertSame('Santa Maria de Jetibá', $helpflux->nome_municipio);
        $this->assertSame([3, 1, 0], [$helpflux->op_simp_nac, $helpflux->reg_ap_trib_sn, $helpflux->reg_esp_trib]);
        // Fase 2: o nome de exibição e a série da DPS (a de NACIONAL_SERIE).
        $this->assertSame('HelpFlux', $helpflux->nome);
        $this->assertSame('00001', $helpflux->serie_dps);
        // A montada do config, para os comandos sem banco, é a mesma.
        $campos = ['id', 'nome', 'cnpj', 'razao_social', 'codigo_municipio', 'nome_municipio', 'op_simp_nac', 'reg_ap_trib_sn', 'reg_esp_trib', 'serie_dps'];
        $this->assertSame($helpflux->only($campos), Empresa::principalDoConfig()->only($campos));
    }

    /**
     * O emitente é a empresa: ler o `prestador` do config em app/ seria ter
     * duas fontes para o mesmo CNPJ. Só o modelo lê, para os comandos que
     * rodam sem banco.
     */
    public function test_so_o_modelo_da_empresa_le_o_prestador_do_config(): void
    {
        $leitores = collect(Finder::create()->files()->in(app_path())->name('*.php')->contains('fiscal.prestador'))
            ->map(fn ($arquivo) => $arquivo->getRelativePathname())
            ->values()->all();

        $this->assertSame(['Models/Empresa.php'], $leitores);
    }

    public function test_os_comandos_criam_usuario_e_aplicacao_na_empresa_dita(): void
    {
        $outra = Empresa::factory()->create();
        Perfil::factory()->create(['empresa_id' => $outra->id]);

        $this->artisan('usuario:criar', ['nome' => 'Pessoa Velunora', 'email' => 'pessoa@velunora.test', '--empresa' => $outra->id])
            ->assertSuccessful();
        $this->artisan('aplicacoes:criar', [
            'nome' => 'SaaS Velunora', 'origem' => 'nutriii', 'perfil' => 'software',
            'callback_url' => 'https://velunora.test/retorno', '--empresa' => $outra->id,
        ])->assertSuccessful();

        $this->assertSame($outra->id, User::withoutGlobalScope('empresa')->where('email', 'pessoa@velunora.test')->value('empresa_id'));
        $this->assertSame($outra->id, Aplicacao::withoutGlobalScope('empresa')->where('nome', 'SaaS Velunora')->value('empresa_id'));
    }

    public function test_sem_dizer_a_empresa_o_usuario_e_da_helpflux_e_empresa_inexistente_falha(): void
    {
        $this->artisan('usuario:criar', ['nome' => 'Pessoa', 'email' => 'pessoa@helpflux.test'])->assertSuccessful();
        $this->assertSame(Empresa::PRINCIPAL, User::where('email', 'pessoa@helpflux.test')->value('empresa_id'));

        $this->artisan('usuario:criar', ['nome' => 'Outra', 'email' => 'outra@helpflux.test', '--empresa' => 99])
            ->expectsOutputToContain('Empresa 99 não existe')
            ->assertFailed();
    }

    /**
     * Cada empresa tem o seu certificado (fase 2): o aviso de uma vai só aos
     * masters dela, com o nome e a razão social dela.
     */
    public function test_o_aviso_do_certificado_de_cada_empresa_vai_aos_masters_dela(): void
    {
        Notification::fake();
        $daHelpflux = User::factory()->create(['papel' => 'admin']);
        $deOutra = User::factory()->create(['papel' => 'admin', 'empresa_id' => Empresa::factory()->create()->id]);

        $this->artisan('nacional:avisar-certificado', ['--testar' => true])->assertSuccessful();

        $empresaDoAviso = fn (User $quem) => Notification::sent($quem, CertificadoPedeAtencao::class)
            ->map(fn (CertificadoPedeAtencao $aviso) => $aviso->toMail($quem)->introLines[0])->all();
        $this->assertSame(['Empresa: HELPFLUX SOLUCOES EM TECNOLOGIA LTDA'], $empresaDoAviso($daHelpflux));
        $this->assertSame(['Empresa: VELUNORA SERVICOS LTDA'], $empresaDoAviso($deOutra));

        Notification::fake();
        $this->artisan('nacional:avisar-certificado', ['--testar' => true, '--empresa' => Empresa::PRINCIPAL])->assertSuccessful();
        Notification::assertSentTo($daHelpflux, CertificadoPedeAtencao::class);
        Notification::assertNotSentTo($deOutra, CertificadoPedeAtencao::class);
    }
}

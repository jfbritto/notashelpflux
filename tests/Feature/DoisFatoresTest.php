<?php

namespace Tests\Feature;

use App\Models\Acesso;
use App\Models\Empresa;
use App\Models\User;
use App\Services\DoisFatores;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\EntraComDoisFatores;
use Tests\TestCase;

/**
 * A verificação em duas etapas, obrigatória para todos (11/12/2026).
 */
class DoisFatoresTest extends TestCase
{
    use EntraComDoisFatores, RefreshDatabase;

    private const ERROU = 'Esse código não confere. Confira o aplicativo e digite o código que aparece agora.';

    public function test_a_senha_certa_so_leva_ao_codigo_e_o_codigo_abre_a_sessao(): void
    {
        $usuario = User::factory()->create();

        $this->post(route('login'), ['email' => $usuario->email, 'password' => 'password', 'remember' => 'on'])
            ->assertRedirect(route('login.codigo'));
        $this->assertGuest();
        $this->get(route('painel'))->assertRedirect(route('login'));

        $resposta = $this->post(route('login.codigo'), ['codigo' => $this->codigoDoAplicativo($usuario)]);

        // Volta para onde ia antes do login.
        $resposta->assertRedirect(route('painel'));
        $this->assertAuthenticatedAs($usuario);
        $this->get(route('painel'))->assertOk();
        $this->assertSame(['entrou'], $usuario->acessos()->pluck('evento')->all());

        // Sem "lembrar de mim": o cookie dele entraria depois sem o código.
        foreach ($resposta->headers->getCookies() as $cookie) {
            $this->assertStringNotContainsString('remember_web', $cookie->getName());
        }
    }

    public function test_codigo_errado_nao_entra_e_fica_no_historico(): void
    {
        $usuario = User::factory()->create();
        $this->post(route('login'), ['email' => $usuario->email, 'password' => 'password']);

        $this->post(route('login.codigo'), ['codigo' => '000000'])
            ->assertSessionHasErrors(['codigo' => self::ERROU]);
        $this->post(route('login.codigo'), ['codigo' => 'nem-numero'])
            ->assertSessionHasErrors(['codigo' => self::ERROU]);

        $this->assertGuest();
        $this->assertSame(['codigo_errado', 'codigo_errado'], $usuario->acessos()->pluck('evento')->all());
    }

    public function test_o_mesmo_codigo_nao_entra_duas_vezes(): void
    {
        $usuario = User::factory()->create();
        $codigo = DoisFatores::codigoDoPasso($usuario->dois_fatores_segredo, DoisFatores::passoAtual());

        $this->post(route('login'), ['email' => $usuario->email, 'password' => 'password']);
        $this->post(route('login.codigo'), ['codigo' => $codigo]);
        $this->assertAuthenticatedAs($usuario);

        // Alguém que viu o código por cima do ombro, ainda no mesmo intervalo.
        auth()->guard('web')->logout();
        $this->post(route('login'), ['email' => $usuario->email, 'password' => 'password']);
        $this->post(route('login.codigo'), ['codigo' => $codigo])->assertSessionHasErrors('codigo');
        $this->assertGuest();
    }

    public function test_o_codigo_de_trinta_segundos_atras_ainda_vale_e_o_de_dois_minutos_nao(): void
    {
        $this->freezeTime();
        $usuario = User::factory()->create();
        $passo = DoisFatores::passoAtual();

        $this->post(route('login'), ['email' => $usuario->email, 'password' => 'password']);
        $this->post(route('login.codigo'), ['codigo' => DoisFatores::codigoDoPasso($usuario->dois_fatores_segredo, $passo - 4)])
            ->assertSessionHasErrors('codigo');
        $this->post(route('login.codigo'), ['codigo' => DoisFatores::codigoDoPasso($usuario->dois_fatores_segredo, $passo - 1)])
            ->assertSessionHasNoErrors();

        $this->assertAuthenticatedAs($usuario);
    }

    public function test_cinco_codigos_errados_voltam_para_a_senha_e_bloqueiam_por_um_tempo(): void
    {
        $usuario = User::factory()->create();
        $this->post(route('login'), ['email' => $usuario->email, 'password' => 'password']);

        for ($i = 0; $i < 4; $i++) {
            $this->post(route('login.codigo'), ['codigo' => '000000'])->assertSessionHasErrors('codigo');
        }
        $this->post(route('login.codigo'), ['codigo' => '000000'])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => 'Muitos códigos errados. Espere 15 minutos e entre de novo.']);

        // Nem com a senha de novo e o código certo, até passar a espera.
        $this->post(route('login'), ['email' => $usuario->email, 'password' => 'password']);
        $this->post(route('login.codigo'), ['codigo' => $this->codigoDoAplicativo($usuario)])->assertRedirect(route('login'));
        $this->assertGuest();

        $this->travel(16)->minutes();
        $this->entrarComCodigo($usuario);
    }

    public function test_o_login_pendente_vence_em_dez_minutos(): void
    {
        $usuario = User::factory()->create();
        $this->post(route('login'), ['email' => $usuario->email, 'password' => 'password']);

        $this->travel(11)->minutes();

        $this->post(route('login.codigo'), ['codigo' => $this->codigoDoAplicativo($usuario)])
            ->assertRedirect(route('login'))
            ->assertSessionHas('status', 'Entre de novo com o e-mail e a senha.');
        $this->assertGuest();
    }

    public function test_sem_a_senha_a_tela_do_codigo_nao_abre(): void
    {
        $this->get(route('login.codigo'))->assertRedirect(route('login'));
        $this->post(route('login.codigo'), ['codigo' => '123456'])->assertRedirect(route('login'));
        $this->get(route('login.dois-fatores'))->assertRedirect(route('login'));
    }

    public function test_desativado_no_meio_do_login_nao_termina(): void
    {
        $usuario = User::factory()->create();
        $this->post(route('login'), ['email' => $usuario->email, 'password' => 'password']);

        $usuario->forceFill(['desativado_em' => now()])->save();

        $this->post(route('login.codigo'), ['codigo' => $this->codigoDoAplicativo($usuario)])->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_o_primeiro_login_liga_o_aplicativo_e_mostra_os_codigos_uma_vez(): void
    {
        $usuario = User::factory()->semDoisFatores()->create(['email' => 'nova@velunora.test']);

        $this->post(route('login'), ['email' => 'nova@velunora.test', 'password' => 'password'])
            ->assertRedirect(route('login.dois-fatores'));
        $this->get(route('login.codigo'))->assertRedirect(route('login.dois-fatores'));

        $tela = $this->get(route('login.dois-fatores'))->assertOk()->assertSee('data-qr-code', false);
        $segredo = Crypt::decryptString(session('login_pendente.segredo'));
        $tela->assertSee(DoisFatores::segredoLegivel($segredo));
        // Recarregar mostra o mesmo QR code.
        $this->get(route('login.dois-fatores'))->assertSee(DoisFatores::segredoLegivel($segredo));

        $this->post(route('login.dois-fatores'), ['codigo' => '000000'])->assertSessionHasErrors(['codigo' => self::ERROU]);
        $this->assertGuest();
        $this->assertFalse($usuario->fresh()->temDoisFatores());

        $this->post(route('login.dois-fatores'), ['codigo' => DoisFatores::codigoDoPasso($segredo, DoisFatores::passoAtual())])
            ->assertRedirect(route('dois-fatores.codigos'));
        $this->assertAuthenticatedAs($usuario);

        $usuario->refresh();
        $this->assertTrue($usuario->temDoisFatores());
        $this->assertSame($segredo, $usuario->dois_fatores_segredo);
        $this->assertSame(['ligou_dois_fatores'], $usuario->acessos()->pluck('evento')->all());

        // No banco, cifrado: nem o segredo nem os códigos aparecem.
        $linha = DB::table('users')->where('id', $usuario->id)->first();
        $this->assertStringNotContainsString($segredo, $linha->dois_fatores_segredo);

        $codigos = session('codigos_de_recuperacao');
        $this->assertCount(8, $codigos);
        $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{5}-[A-HJ-NP-Z2-9]{5}$/', $codigos[0]);
        $this->assertStringNotContainsString(str_replace('-', '', $codigos[0]), $linha->dois_fatores_recuperacao);

        $this->get(route('dois-fatores.codigos'))->assertOk()->assertSee($codigos[0]);
        // A tela não volta.
        $this->get(route('dois-fatores.codigos'))->assertRedirect(route('dois-fatores.index'));
    }

    public function test_quem_ja_ligou_nao_liga_de_novo_pelo_login(): void
    {
        $usuario = User::factory()->create();
        $antes = $usuario->dois_fatores_segredo;
        $this->post(route('login'), ['email' => $usuario->email, 'password' => 'password']);

        $this->get(route('login.dois-fatores'))->assertRedirect(route('login.codigo'));
        $this->post(route('login.dois-fatores'), ['codigo' => '123456'])->assertRedirect(route('login.codigo'));

        $this->assertSame($antes, $usuario->fresh()->dois_fatores_segredo);
    }

    public function test_o_codigo_de_recuperacao_entra_uma_vez(): void
    {
        $usuario = User::factory()->semDoisFatores()->create(['email' => 'nova@velunora.test']);
        $codigos = $this->entrarLigandoOAplicativo('nova@velunora.test', 'password');

        auth()->guard('web')->logout();
        $this->post(route('login'), ['email' => 'nova@velunora.test', 'password' => 'password']);
        $this->post(route('login.codigo'), ['codigo' => strtolower(str_replace('-', ' ', $codigos[2]))])
            ->assertRedirect(route('painel'))
            ->assertSessionHas('aviso_de_acesso', 'Você entrou com um código de recuperação, que agora não vale mais (sobram 7). Se perdeu o celular, troque o aparelho no seu perfil.');
        $this->get(route('painel'))->assertSee('data-aviso-de-acesso', false);
        $this->assertAuthenticatedAs($usuario);
        $this->assertSame('entrou_com_recuperacao', $usuario->acessos()->latest('id')->value('evento'));

        auth()->guard('web')->logout();
        $this->post(route('login'), ['email' => 'nova@velunora.test', 'password' => 'password']);
        $this->post(route('login.codigo'), ['codigo' => $codigos[2]])->assertSessionHasErrors('codigo');
        $this->assertGuest();
    }

    public function test_sessao_de_antes_do_dois_fatores_sai_na_proxima_tela(): void
    {
        $usuario = User::factory()->create();

        // `be` é a sessão sem a marca: a de antes do deploy, ou a de um
        // "lembrar de mim" antigo.
        $this->be($usuario)->get(route('painel'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('status', 'A sessão terminou. Entre de novo com a senha e o código do aplicativo autenticador.');
        $this->assertGuest();

        $semAplicativo = User::factory()->semDoisFatores()->create();
        $this->be($semAplicativo)->get(route('painel'))->assertRedirect(route('login'));
        $this->assertGuest();

        // Na tela que não pede login, a sessão velha sai e a tela abre.
        $this->be($usuario)->get(route('login'))->assertOk();
        $this->assertGuest();
    }

    public function test_trocar_de_aparelho_pede_a_senha_mantem_esta_sessao_e_derruba_as_outras(): void
    {
        $usuario = User::factory()->create();
        $marcaVelha = DoisFatores::marca($usuario);

        $this->actingAs($usuario)->get(route('dois-fatores.trocar'))->assertRedirect(route('password.confirm'));

        $this->actingAs($usuario)->withSession(['auth.password_confirmed_at' => time()]);
        $this->get(route('dois-fatores.trocar'))->assertOk()->assertSee('data-qr-code', false);
        $novo = Crypt::decryptString(session('dois_fatores_novo_segredo'));

        $this->post(route('dois-fatores.trocar'), ['codigo' => '000000'])->assertSessionHasErrors('codigo');
        $this->post(route('dois-fatores.trocar'), ['codigo' => DoisFatores::codigoDoPasso($novo, DoisFatores::passoAtual())])
            ->assertRedirect(route('dois-fatores.codigos'));

        $this->assertSame($novo, $usuario->fresh()->dois_fatores_segredo);
        $this->get(route('painel'))->assertOk();
        $this->assertSame('trocou_aparelho', $usuario->acessos()->latest('id')->value('evento'));

        // O outro aparelho tinha a marca do segredo velho.
        auth()->guard('web')->logout();
        $this->be($usuario->fresh())->withSession([DoisFatores::CHAVE_DA_SESSAO => $marcaVelha])
            ->get(route('painel'))->assertRedirect(route('login'));
    }

    public function test_novos_codigos_invalidam_os_de_antes(): void
    {
        $usuario = User::factory()->semDoisFatores()->create(['email' => 'nova@velunora.test']);
        $velhos = $this->entrarLigandoOAplicativo('nova@velunora.test', 'password');

        $this->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('dois-fatores.novos-codigos'))->assertRedirect(route('dois-fatores.codigos'));
        $novos = session('codigos_de_recuperacao');
        $this->assertCount(8, $novos);
        $this->assertEmpty(array_intersect($velhos, $novos));

        auth()->guard('web')->logout();
        $this->post(route('login'), ['email' => 'nova@velunora.test', 'password' => 'password']);
        $this->post(route('login.codigo'), ['codigo' => $velhos[0]])->assertSessionHasErrors('codigo');
        $this->post(route('login.codigo'), ['codigo' => $novos[0]])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($usuario);
    }

    public function test_o_master_zera_o_de_outro_usuario_mas_nao_o_proprio_nem_o_da_plataforma(): void
    {
        $master = User::factory()->create(['papel' => 'admin']);
        $emissora = User::factory()->create(['papel' => 'emissor']);
        $plataforma = User::factory()->create(['papel' => 'admin']);
        $plataforma->forceFill(['plataforma' => true])->save();
        $comoMaster = fn () => $this->actingAs($master)->withSession(['auth.password_confirmed_at' => time()]);

        $comoMaster()->get(route('usuarios.index'))->assertOk()->assertSee('Zerar 2 etapas');

        $comoMaster()->post(route('usuarios.zerar-dois-fatores', $emissora))->assertSessionHas('sucesso');
        $this->assertFalse($emissora->fresh()->temDoisFatores());

        $comoMaster()->post(route('usuarios.zerar-dois-fatores', $master))
            ->assertSessionHas('erro', 'Para trocar o seu aparelho, use a verificação em duas etapas do seu perfil.');
        $comoMaster()->post(route('usuarios.zerar-dois-fatores', $plataforma))
            ->assertSessionHas('erro', 'Este usuário é da plataforma: a verificação dele só se zera pelo comando no servidor.');
        $this->assertTrue($master->fresh()->temDoisFatores());
        $this->assertTrue($plataforma->fresh()->temDoisFatores());

        // O emissor não chega na aba.
        $outraEmissora = User::factory()->create(['papel' => 'emissor']);
        $this->actingAs($outraEmissora)->post(route('usuarios.zerar-dois-fatores', $master))->assertForbidden();
    }

    public function test_o_master_nao_zera_o_de_outra_empresa(): void
    {
        $outra = Empresa::factory()->create();
        $deFora = User::factory()->create(['empresa_id' => $outra->id, 'papel' => 'emissor']);
        $master = User::factory()->create(['papel' => 'admin']);

        $this->actingAs($master)->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('usuarios.zerar-dois-fatores', $deFora))->assertNotFound();
        $this->assertTrue($deFora->fresh()->temDoisFatores());
    }

    public function test_o_comando_zera_qualquer_um_e_o_proximo_login_liga_de_novo(): void
    {
        $usuario = User::factory()->create(['email' => 'joao@helpflux.test', 'papel' => 'admin']);
        $usuario->forceFill(['plataforma' => true])->save();

        $this->artisan('usuario:zerar-dois-fatores', ['email' => ' Joao@HelpFlux.test '])->assertSuccessful();
        $this->assertFalse($usuario->fresh()->temDoisFatores());
        $this->artisan('usuario:zerar-dois-fatores', ['email' => 'ninguem@helpflux.test'])->assertFailed();

        $this->entrarLigandoOAplicativo('joao@helpflux.test', 'password');
        $this->assertAuthenticatedAs($usuario);
    }

    public function test_o_perfil_mostra_os_acessos_e_avisa_do_codigo_errado(): void
    {
        $usuario = User::factory()->create();
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0 Safari/537.36']);
        $this->post(route('login'), ['email' => $usuario->email, 'password' => 'password']);
        $this->post(route('login.codigo'), ['codigo' => '000000']);
        $this->post(route('login.codigo'), ['codigo' => $this->codigoDoAplicativo($usuario)]);

        $this->get(route('profile.edit'))->assertOk()
            ->assertSee('data-alerta-codigo-errado', false)
            ->assertSee('alguém acertou a sua senha e errou o código')
            ->assertSee('Senha certa, código errado')
            ->assertSee('Chrome no Mac');

        // Quem não errou não vê o alerta.
        $outro = User::factory()->create();
        Acesso::registrar($outro, request(), 'entrou');
        $this->actingAs($outro)->get(route('profile.edit'))->assertOk()->assertDontSee('data-alerta-codigo-errado', false);
    }

    public function test_o_segredo_e_os_codigos_nao_saem_no_json_do_usuario(): void
    {
        $usuario = User::factory()->create();

        $this->assertArrayNotHasKey('dois_fatores_segredo', $usuario->toArray());
        $this->assertArrayNotHasKey('dois_fatores_recuperacao', $usuario->toArray());
    }
}

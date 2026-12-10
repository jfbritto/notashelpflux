<?php

namespace Tests\Feature;

use App\Models\Nota;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * A aba Usuários (10/12/2026): o master cria, edita, desativa e reativa; as
 * travas impedem a plataforma de ficar sem master; o desativado não entra e
 * sai da sessão que estava aberta.
 */
class UsuariosTest extends TestCase
{
    use RefreshDatabase;

    private User $master;

    protected function setUp(): void
    {
        parent::setUp();
        $this->master = User::factory()->create(['papel' => 'admin', 'name' => 'João Velunora']);
    }

    private function comoMaster(): static
    {
        return $this->actingAs($this->master)->withSession(['auth.password_confirmed_at' => now()->unix()]);
    }

    public function test_a_aba_pede_a_senha_do_login_de_novo(): void
    {
        $this->actingAs($this->master)->get(route('usuarios.index'))->assertRedirect(route('password.confirm'));
        $this->comoMaster()->get(route('usuarios.index'))->assertOk()->assertSee('João Velunora')->assertSee('Master');
    }

    public function test_cria_um_emissor_que_consegue_entrar(): void
    {
        $this->comoMaster()->post(route('usuarios.store'), [
            'name' => 'Brunelli Velunora',
            'email' => ' Brunelli@Velunora.test ',
            'papel' => 'emissor',
            'password' => 'senha-inicial-1',
            'password_confirmation' => 'senha-inicial-1',
        ])->assertRedirect(route('usuarios.index'))->assertSessionHas('sucesso');

        $brunelli = User::where('email', 'brunelli@velunora.test')->sole();
        $this->assertSame('emissor', $brunelli->papel);
        $this->assertTrue(Hash::check('senha-inicial-1', $brunelli->password));

        auth()->logout();
        $this->post(route('login'), ['email' => 'brunelli@velunora.test', 'password' => 'senha-inicial-1'])->assertRedirect();
        $this->assertAuthenticatedAs($brunelli);
    }

    public function test_a_senha_nao_volta_para_o_formulario(): void
    {
        $this->comoMaster()->post(route('usuarios.store'), [
            'name' => 'Sem Email', 'email' => '', 'papel' => 'emissor',
            'password' => 'senha-inicial-1', 'password_confirmation' => 'senha-inicial-1',
        ])->assertSessionHasErrors('email');

        $this->assertNull(session('_old_input.password'));
        $this->assertSame('Sem Email', session('_old_input.name'));
    }

    public function test_recusa_email_repetido_papel_inventado_e_senha_que_nao_confere(): void
    {
        User::factory()->create(['email' => 'ja@velunora.test']);

        $this->comoMaster()->post(route('usuarios.store'), [
            'name' => 'Alguém', 'email' => 'ja@velunora.test', 'papel' => 'superusuario',
            'password' => 'senha-inicial-1', 'password_confirmation' => 'outra-senha-1',
        ])->assertSessionHasErrors(['email', 'papel', 'password']);

        $this->assertSame(2, User::count());
    }

    public function test_edita_sem_mexer_na_senha_e_troca_a_senha_quando_pedido(): void
    {
        $brunelli = User::factory()->create(['papel' => 'emissor', 'password' => 'senha-antiga-1', 'remember_token' => 'lembrar']);

        $this->comoMaster()->put(route('usuarios.update', $brunelli), [
            'name' => 'Brunelli Nova', 'email' => $brunelli->email, 'papel' => 'emissor', 'password' => '', 'password_confirmation' => '',
        ])->assertSessionHasNoErrors();
        $this->assertSame('Brunelli Nova', $brunelli->fresh()->name);
        $this->assertTrue(Hash::check('senha-antiga-1', $brunelli->fresh()->password));

        $this->comoMaster()->put(route('usuarios.update', $brunelli), [
            'name' => 'Brunelli Nova', 'email' => $brunelli->email, 'papel' => 'emissor',
            'password' => 'senha-nova-123', 'password_confirmation' => 'senha-nova-123',
        ])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('senha-nova-123', $brunelli->fresh()->password));
        $this->assertNull($brunelli->fresh()->remember_token);
    }

    public function test_o_master_nao_tira_o_proprio_acesso_nem_se_desativa(): void
    {
        $this->editar($this->master, 'emissor')->assertSessionHasErrors(['papel' => 'Você não pode tirar o próprio acesso de master.']);
        $this->comoMaster()->post(route('usuarios.desativar', $this->master))->assertSessionHas('erro', 'Você não pode desativar o próprio acesso.');

        $this->assertTrue($this->master->fresh()->ehAdmin());
        $this->assertTrue($this->master->fresh()->estaAtivo());
    }

    public function test_o_master_rebaixa_e_desativa_outro_master(): void
    {
        $segundo = User::factory()->create(['papel' => 'admin']);

        $this->editar($segundo, 'emissor')->assertSessionHasNoErrors();
        $this->assertSame('emissor', $segundo->fresh()->papel);

        $this->comoMaster()->post(route('usuarios.desativar', $segundo))->assertSessionHas('sucesso');
        $this->assertFalse($segundo->fresh()->estaAtivo());
    }

    public function test_desativado_nao_entra_e_sai_da_sessao_aberta(): void
    {
        $brunelli = User::factory()->create(['papel' => 'emissor', 'password' => 'senha-dela-123']);

        $this->comoMaster()->post(route('usuarios.desativar', $brunelli))->assertSessionHas('sucesso');
        $this->assertNotNull($brunelli->fresh()->desativado_em);

        // Quem estava dentro sai na próxima tela.
        $this->actingAs($brunelli->fresh())->get(route('notas.index'))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => 'Este acesso está desativado. Fale com o administrador da plataforma.']);
        $this->assertGuest();

        // E com a senha certa também não entra.
        $this->post(route('login'), ['email' => $brunelli->email, 'password' => 'senha-dela-123'])
            ->assertSessionHasErrors(['email' => 'Este acesso está desativado. Fale com o administrador da plataforma.']);
        $this->assertGuest();

        // Reativado, entra com a mesma senha.
        $this->comoMaster()->post(route('usuarios.reativar', $brunelli))->assertSessionHas('sucesso');
        auth()->logout();
        $this->post(route('login'), ['email' => $brunelli->email, 'password' => 'senha-dela-123']);
        $this->assertAuthenticatedAs($brunelli->fresh());
    }

    public function test_a_lista_mostra_papel_notas_e_situacao(): void
    {
        $brunelli = User::factory()->create(['papel' => 'emissor', 'name' => 'Brunelli Velunora']);
        Nota::factory()->count(3)->create(['criada_por' => $brunelli->id]);
        User::factory()->create(['papel' => 'emissor', 'name' => 'Antiga Velunora', 'desativado_em' => now()]);

        $this->comoMaster()->get(route('usuarios.index'))
            // Ativos primeiro, por nome; o desativado no fim.
            ->assertSeeInOrder(['Brunelli Velunora', 'Emissor', 'Ativo', 'João Velunora', 'você', 'Master', 'Ativo', 'Antiga Velunora', 'Desativado em'])
            ->assertSee('tabular-nums text-gray-700">3</td>', false);
    }

    private function editar(User $usuario, string $papel): TestResponse
    {
        return $this->comoMaster()->put(route('usuarios.update', $usuario), [
            'name' => $usuario->name, 'email' => $usuario->email, 'papel' => $papel, 'password' => '', 'password_confirmation' => '',
        ]);
    }
}

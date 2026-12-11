<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * O que veio junto com o 2FA (11/12/2026): a senha mínima de 12, a recusa
 * das senhas vazadas em produção e o HSTS.
 */
class SegurancaDoAcessoTest extends TestCase
{
    use RefreshDatabase;

    private function criarUsuario(string $senha)
    {
        $master = User::factory()->create(['papel' => 'admin']);

        return $this->actingAs($master)->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('usuarios.store'), [
                'name' => 'Brunelli Velunora', 'email' => 'brunelli@velunora.test', 'papel' => 'emissor',
                'password' => $senha, 'password_confirmation' => $senha,
            ]);
    }

    public function test_a_senha_tem_pelo_menos_doze_caracteres(): void
    {
        $this->criarUsuario('curta-de-11')->assertSessionHasErrors(['password' => 'A senha precisa ter pelo menos 12 caracteres.']);
        $this->criarUsuario('agora-tem-12')->assertSessionHasNoErrors();
    }

    public function test_em_producao_recusa_a_senha_vazada_sem_mandar_a_senha(): void
    {
        $vazada = 'senha-vazada-123';
        $hash = strtoupper(sha1($vazada));
        Http::fake(['api.pwnedpasswords.com/range/*' => Http::response(substr($hash, 5).":42\r\n0123456789ABCDEF0123456789ABCDEF012:1")]);
        // Em "produção" o CSRF deixa de pular os testes: ele sai, a regra fica.
        $this->app['env'] = 'production';
        $this->withoutMiddleware(PreventRequestForgery::class);

        $this->criarUsuario($vazada)->assertSessionHasErrors(['password' => 'Essa senha já apareceu em vazamentos na internet. Escolha outra.']);

        // Só os cinco primeiros caracteres do hash saem daqui.
        Http::assertSent(fn ($pedido) => $pedido->url() === 'https://api.pwnedpasswords.com/range/'.substr($hash, 0, 5));
        Http::assertNotSent(fn ($pedido) => str_contains($pedido->url().$pedido->body(), $vazada));
    }

    public function test_hsts_no_https_e_em_producao(): void
    {
        $this->get('http://localhost/login')->assertHeaderMissing('Strict-Transport-Security');
        $this->get('https://localhost/login')->assertHeader('Strict-Transport-Security', 'max-age=31536000');

        $this->app['env'] = 'production';
        $this->get('http://localhost/login')->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    }
}

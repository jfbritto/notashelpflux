<?php

namespace Tests\Concerns;

use App\Models\User;
use App\Services\DoisFatores;
use Illuminate\Support\Facades\Crypt;

/**
 * O login inteiro, como a pessoa faz (11/12/2026): a senha e depois o código
 * do aplicativo, ou ligar o aplicativo no primeiro login. O código sai do
 * segredo, como o celular faria.
 */
trait EntraComDoisFatores
{
    /** Senha e código de quem já ligou o aplicativo. */
    protected function entrarComCodigo(User $usuario, string $senha = 'password'): void
    {
        auth()->guard('web')->logout();

        $this->post(route('login'), ['email' => $usuario->email, 'password' => $senha])
            ->assertRedirect(route('login.codigo'));

        $this->post(route('login.codigo'), ['codigo' => $this->codigoDoAplicativo($usuario->fresh())])
            ->assertSessionHasNoErrors();

        $this->assertAuthenticatedAs($usuario);
    }

    /**
     * O primeiro login de quem ainda não ligou: senha, QR code e o primeiro
     * código. Devolve os códigos de recuperação que a tela mostra.
     *
     * @return list<string>
     */
    protected function entrarLigandoOAplicativo(string $email, string $senha): array
    {
        auth()->guard('web')->logout();

        $this->post(route('login'), ['email' => $email, 'password' => $senha])
            ->assertRedirect(route('login.dois-fatores'));
        $this->get(route('login.dois-fatores'))->assertOk();

        $segredo = Crypt::decryptString(session('login_pendente.segredo'));
        $this->post(route('login.dois-fatores'), ['codigo' => DoisFatores::codigoDoPasso($segredo, DoisFatores::passoAtual())])
            ->assertRedirect(route('dois-fatores.codigos'))
            ->assertSessionHasNoErrors();

        return DoisFatores::decifrarCodigos(session(DoisFatores::CODIGOS_NA_SESSAO));
    }

    /**
     * O código que o aplicativo mostra agora. Se o deste intervalo já foi
     * usado, o relógio anda até o próximo, como esperar no celular.
     */
    protected function codigoDoAplicativo(User $usuario): string
    {
        while ($usuario->dois_fatores_ultimo_passo !== null && DoisFatores::passoAtual() <= $usuario->dois_fatores_ultimo_passo) {
            $this->travel(30)->seconds();
        }

        return DoisFatores::codigoDoPasso($usuario->dois_fatores_segredo, DoisFatores::passoAtual());
    }
}

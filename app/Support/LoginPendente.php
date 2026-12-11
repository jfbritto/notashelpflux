<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\RateLimiter;

/**
 * O login entre a senha certa e o código do aplicativo (11/12/2026): quem
 * acertou a senha, quando, e o segredo do aplicativo que ele está ligando.
 * Ninguém fica autenticado nesse meio: a sessão só abre com o código.
 *
 * O segredo de quem ainda não ligou fica na sessão, cifrado, e só vai para o
 * usuário com o primeiro código certo. Um segredo visto e abandonado não
 * serve de nada para o login seguinte, que sorteia outro.
 */
final class LoginPendente
{
    /** Tempo para digitar o código depois da senha. */
    public const MINUTOS = 10;

    /** Códigos errados seguidos antes de voltar para a senha. */
    public const TENTATIVAS = 5;

    /** Quanto tempo o usuário fica sem tentar depois disso. */
    public const SEGUNDOS_DE_ESPERA = 900;

    private const CHAVE = 'login_pendente';

    public static function iniciar(Request $request, User $usuario): void
    {
        $request->session()->regenerate();
        $request->session()->put(self::CHAVE, ['id' => $usuario->getKey(), 'em' => now()->getTimestamp()]);
    }

    /** Quem está no meio do login, se ainda está no prazo e ativo. */
    public static function usuario(Request $request): ?User
    {
        $pendente = $request->session()->get(self::CHAVE);

        if (! is_array($pendente) || now()->getTimestamp() - (int) ($pendente['em'] ?? 0) > self::MINUTOS * 60) {
            self::esquecer($request);

            return null;
        }

        $usuario = User::find($pendente['id'] ?? null);

        if ($usuario === null || ! $usuario->estaAtivo()) {
            self::esquecer($request);

            return null;
        }

        return $usuario;
    }

    public static function esquecer(Request $request): void
    {
        $request->session()->forget(self::CHAVE);
    }

    /** O segredo novo deste login, sorteado na primeira vez que a tela abre. */
    public static function segredoNovo(Request $request, callable $sortear): string
    {
        $cifrado = $request->session()->get(self::CHAVE.'.segredo');

        if (is_string($cifrado)) {
            return Crypt::decryptString($cifrado);
        }

        $segredo = $sortear();
        $request->session()->put(self::CHAVE.'.segredo', Crypt::encryptString($segredo));

        return $segredo;
    }

    public static function chaveDoLimite(User $usuario): string
    {
        return 'dois-fatores:'.$usuario->getKey();
    }

    public static function bloqueado(User $usuario): bool
    {
        return RateLimiter::tooManyAttempts(self::chaveDoLimite($usuario), self::TENTATIVAS);
    }

    public static function minutosDeEspera(User $usuario): int
    {
        return max(1, (int) ceil(RateLimiter::availableIn(self::chaveDoLimite($usuario)) / 60));
    }
}

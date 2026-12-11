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

    /**
     * Os dois limites de código errado, por usuário (e não por IP: quem tem
     * a senha abre quantas sessões quiser). Cinco seguidos seguram 15 min;
     * vinte no dia seguram até o dia seguinte. Só o primeiro deixaria 480
     * chutes por dia, perto de 40% de chance de acertar em um ano com três
     * códigos valendo por vez (revisão de 11/12/2026); com o segundo são 20
     * por dia, perto de 2% num ano, e cada chute fica no histórico.
     *
     * @var array<string, array{0: int, 1: int}> prefixo => [tentativas, segundos]
     */
    private const LIMITES = [
        'dois-fatores' => [5, 900],
        'dois-fatores-dia' => [20, 86400],
    ];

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

    /**
     * Conta a tentativa ANTES de conferir o código, e diz se ela ainda cabe
     * no limite. Contar depois deixava duas brechas (revisão de 11/12/2026):
     * um erro no meio (o histórico recusado pelo banco) pulava a conta, e
     * várias requisições juntas passavam todas pela mesma checagem.
     */
    public static function tentar(User $usuario): bool
    {
        $cabe = true;
        foreach (self::LIMITES as $prefixo => [$tentativas, $segundos]) {
            $cabe = RateLimiter::hit(self::chave($prefixo, $usuario), $segundos) <= $tentativas && $cabe;
        }

        return $cabe;
    }

    public static function bloqueado(User $usuario): bool
    {
        foreach (self::LIMITES as $prefixo => [$tentativas]) {
            if (RateLimiter::tooManyAttempts(self::chave($prefixo, $usuario), $tentativas)) {
                return true;
            }
        }

        return false;
    }

    /** O código certo zera a conta, e a senha nova também (quem a trocou é o dono). */
    public static function liberar(User $usuario): void
    {
        foreach (array_keys(self::LIMITES) as $prefixo) {
            RateLimiter::clear(self::chave($prefixo, $usuario));
        }
    }

    /** "15 minutos", "3 horas": o tempo até o limite que segura soltar. */
    public static function espera(User $usuario): string
    {
        $segundos = 0;
        foreach (self::LIMITES as $prefixo => [$tentativas]) {
            $chave = self::chave($prefixo, $usuario);
            if (RateLimiter::tooManyAttempts($chave, $tentativas)) {
                $segundos = max($segundos, RateLimiter::availableIn($chave));
            }
        }

        $minutos = max(1, (int) ceil($segundos / 60));

        return $minutos < 60
            ? $minutos.($minutos === 1 ? ' minuto' : ' minutos')
            : (int) ceil($minutos / 60).' horas';
    }

    public static function mensagemDeBloqueio(User $usuario): string
    {
        return 'Muitos códigos errados. Espere '.self::espera($usuario).' e entre de novo.';
    }

    private static function chave(string $prefixo, User $usuario): string
    {
        return $prefixo.':'.$usuario->getKey();
    }
}

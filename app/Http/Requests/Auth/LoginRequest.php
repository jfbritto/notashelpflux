<?php

namespace App\Http\Requests\Auth;

use App\Http\Middleware\BarraUsuarioDesativado;
use App\Models\User;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * Confere e-mail e senha sem abrir a sessão: o login só termina depois
     * do código do aplicativo (DoisFatoresController). Não há "lembrar de
     * mim" desde 11/12/2026: o cookie dele entraria sem o código.
     *
     * @throws ValidationException
     */
    public function usuarioDasCredenciais(): User
    {
        $this->ensureIsNotRateLimited();

        // O validate do guard, e não o provider direto: ele leva o mesmo
        // tempo com e sem o e-mail cadastrado (o timebox do Laravel), para a
        // resposta não dizer quem tem conta.
        $guarda = Auth::guard('web');
        $credenciais = $this->only('email', 'password');
        $valida = $guarda->validate($credenciais);
        $usuario = $guarda->getLastAttempted();

        if (! $valida || ! $usuario instanceof User) {
            RateLimiter::hit($this->throttleKey());

            throw ValidationException::withMessages([
                'email' => trans('auth.failed'),
            ]);
        }

        // O desativado acerta a senha e mesmo assim fica de fora (10/12/2026).
        if (! $usuario->estaAtivo()) {
            throw ValidationException::withMessages(['email' => BarraUsuarioDesativado::MENSAGEM]);
        }

        RateLimiter::clear($this->throttleKey());
        $guarda->getProvider()->rehashPasswordIfRequired($usuario, $credenciais);

        return $usuario;
    }

    /**
     * Ensure the login request is not rate limited.
     *
     * @throws ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            return;
        }

        event(new Lockout($this));

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'email' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    /**
     * Get the rate limiting throttle key for the request.
     */
    public function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->string('email')).'|'.$this->ip());
    }
}

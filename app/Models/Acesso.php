<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Uma linha do histórico de acessos de um usuário (11/12/2026), que o
 * perfil mostra para ele conferir.
 *
 * Sem PertenceAEmpresa de propósito: o acesso é da pessoa, e só se lê pelo
 * usuário (`$usuario->acessos()`), que já é da empresa. O código errado é
 * gravado antes de haver sessão, quando ainda não há empresa atual.
 */
#[Fillable(['evento', 'ip', 'navegador'])]
class Acesso extends Model
{
    public const UPDATED_AT = null;

    /** @var array<string, string> evento => como a tela diz */
    public const EVENTOS = [
        'entrou' => 'Entrou',
        'entrou_com_recuperacao' => 'Entrou com um código de recuperação',
        'ligou_dois_fatores' => 'Ligou o aplicativo autenticador',
        'trocou_aparelho' => 'Trocou o aparelho do autenticador',
        'codigo_errado' => 'Senha certa, código errado',
    ];

    /**
     * O navegador vem de quem pede, e pode trazer byte que não é UTF-8: o
     * MySQL recusava a linha, e a recusa saía antes de o limite de códigos
     * contar a tentativa (revisão de 11/12/2026). Os bytes inválidos viram
     * "?", e o histórico que mesmo assim falhar não derruba o login.
     */
    public static function registrar(User $usuario, Request $request, string $evento): ?self
    {
        try {
            return $usuario->acessos()->create([
                'evento' => $evento,
                'ip' => $request->ip(),
                'navegador' => Str::limit(mb_scrub((string) $request->userAgent(), 'UTF-8'), 250, ''),
            ]);
        } catch (\Throwable $erro) {
            report($erro);

            return null;
        }
    }

    public function rotulo(): string
    {
        return self::EVENTOS[$this->evento] ?? $this->evento;
    }

    /** "Chrome no Mac", para a lista: o texto inteiro vai no título. */
    public function navegadorResumido(): string
    {
        $texto = (string) $this->navegador;

        $navegador = match (true) {
            str_contains($texto, 'Edg/') => 'Edge',
            str_contains($texto, 'OPR/') => 'Opera',
            str_contains($texto, 'Firefox/') => 'Firefox',
            str_contains($texto, 'Chrome/') || str_contains($texto, 'CriOS/') => 'Chrome',
            str_contains($texto, 'Safari/') => 'Safari',
            default => null,
        };

        $sistema = match (true) {
            str_contains($texto, 'iPhone') || str_contains($texto, 'iPad') => 'iPhone',
            str_contains($texto, 'Android') => 'Android',
            str_contains($texto, 'Mac OS X') || str_contains($texto, 'Macintosh') => 'Mac',
            str_contains($texto, 'Windows') => 'Windows',
            str_contains($texto, 'Linux') => 'Linux',
            default => null,
        };

        return match (true) {
            $navegador !== null && $sistema !== null => "{$navegador} no {$sistema}",
            $navegador !== null => $navegador,
            $sistema !== null => $sistema,
            default => 'Navegador desconhecido',
        };
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }
}

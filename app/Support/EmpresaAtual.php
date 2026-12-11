<?php

namespace App\Support;

/**
 * A empresa de quem está usando o sistema agora (multiempresa, decisão 9).
 *
 * Na tela é a do usuário logado; na API, a da aplicação que se autenticou
 * (AutenticarAplicacao fixa); num comando, a que ele disser (fixar). Sem
 * nenhum deles (a fila, a reconciliação, o webhook da Notaas, o link
 * assinado do DANFSe) não há empresa atual, e o escopo de PertenceAEmpresa
 * não filtra: cada nota carrega a própria empresa.
 *
 * Uma instância por requisição ou job (scoped, no AppServiceProvider).
 */
final class EmpresaAtual
{
    private ?int $fixada = null;

    public static function id(): ?int
    {
        $atual = app(self::class);

        if ($atual->fixada !== null) {
            return $atual->fixada;
        }

        // Só o usuário que já foi lido da sessão. Perguntar ao guard por um
        // que ainda não foi lido faria a consulta do próprio usuário passar
        // por aqui de novo, e o login não poderia achar ninguém.
        $auth = app('auth');

        if (! $auth->hasResolvedGuards() || ! $auth->guard()->hasUser()) {
            return null;
        }

        return $auth->guard()->user()->empresa_id;
    }

    public static function fixar(int $empresa): void
    {
        app(self::class)->fixada = $empresa;
    }

    /**
     * Roda a tarefa como se a empresa atual fosse outra, e volta à de antes
     * mesmo se ela falhar. É o que a plataforma usa para ler e cadastrar o
     * que é de uma empresa cliente (perfis e o primeiro master) sem desligar
     * o escopo nem a trava de PertenceAEmpresa.
     *
     * @template T
     *
     * @param  \Closure(): T  $tarefa
     * @return T
     */
    public static function dentroDe(int $empresa, \Closure $tarefa): mixed
    {
        $atual = app(self::class);
        $antes = $atual->fixada;
        $atual->fixada = $empresa;

        try {
            return $tarefa();
        } finally {
            $atual->fixada = $antes;
        }
    }
}

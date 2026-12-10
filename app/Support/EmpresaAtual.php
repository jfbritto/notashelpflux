<?php

namespace App\Support;

use App\Models\Empresa;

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
     * A empresa atual ou, sem ela, a HelpFlux. Só para o que a fase 2 ainda
     * vai passar a cada empresa: o certificado A1, que hoje é um só.
     */
    public static function ouPrincipal(): Empresa
    {
        return Empresa::findOrFail(self::id() ?? Empresa::PRINCIPAL);
    }
}

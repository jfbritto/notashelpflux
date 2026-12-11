<?php

namespace App\Console\Commands;

use App\Models\Empresa;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Liga ou desliga o papel da plataforma (multiempresa, decisão 7): a aba
 * Empresas, que cadastra empresas clientes, os perfis delas e o primeiro
 * master de cada uma.
 *
 *   php artisan usuario:plataforma email@exemplo.com
 *   php artisan usuario:plataforma email@exemplo.com --revogar
 *
 * Não há tela para isso de propósito: quem é da plataforma cria o primeiro
 * master de qualquer empresa, e esse poder não se dá com um clique. Só vale
 * para master da HelpFlux (User::ehDaPlataforma).
 */
class PlataformaDoUsuarioCommand extends Command
{
    protected $signature = 'usuario:plataforma
        {email : e-mail de acesso de quem é da HelpFlux}
        {--revogar : tira o papel em vez de dar}';

    protected $description = 'Dá ou tira o papel da plataforma (cadastro de empresas e perfis)';

    public function handle(): int
    {
        // Sem sessão não há empresa atual, e a consulta alcança todas: a
        // conferência da empresa é a de baixo.
        $usuario = User::where('email', mb_strtolower(trim((string) $this->argument('email'))))->first();

        if ($usuario === null) {
            $this->error('Não há usuário com esse e-mail.');

            return self::FAILURE;
        }

        $revogar = (bool) $this->option('revogar');

        if (! $revogar && ((int) $usuario->empresa_id !== Empresa::PRINCIPAL || ! $usuario->ehAdmin())) {
            $this->error('Só master da HelpFlux pode ser da plataforma.');

            return self::FAILURE;
        }

        if (! $revogar && ! $usuario->estaAtivo()) {
            $this->error('Esse usuário está desativado. Reative antes, na aba Usuários.');

            return self::FAILURE;
        }

        $usuario->forceFill(['plataforma' => ! $revogar])->save();

        $this->info($revogar
            ? "{$usuario->name} não é mais da plataforma."
            : "{$usuario->name} agora é da plataforma: a aba Empresas aparece no próximo carregamento.");

        return self::SUCCESS;
    }
}

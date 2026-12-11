<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\DoisFatores;
use Illuminate\Console\Command;

/**
 * Zera a verificação em duas etapas de alguém que perdeu o celular e os
 * códigos de recuperação (11/12/2026). No próximo login a pessoa liga o
 * aplicativo de novo, só com a senha.
 *
 *   php artisan usuario:zerar-dois-fatores email@exemplo.com
 *
 * Na tela, o master zera os da empresa dele (aba Usuários). Este é o
 * caminho de quem não tem outro master para pedir, e o único para quem é da
 * plataforma.
 */
class ZerarDoisFatoresCommand extends Command
{
    protected $signature = 'usuario:zerar-dois-fatores
        {email : e-mail de acesso de quem perdeu o aplicativo}';

    protected $description = 'Zera a verificação em duas etapas de um usuário';

    public function handle(): int
    {
        // Sem sessão não há empresa atual, e a consulta alcança todas.
        $usuario = User::where('email', mb_strtolower(trim((string) $this->argument('email'))))->first();

        if ($usuario === null) {
            $this->error('Não há usuário com esse e-mail.');

            return self::FAILURE;
        }

        DoisFatores::zerar($usuario);

        $this->info("A verificação de {$usuario->name} foi zerada: no próximo login ele liga o aplicativo de novo.");

        return self::SUCCESS;
    }
}

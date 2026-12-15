<?php

namespace Database\Seeders;

use App\Models\Empresa;
use App\Models\Nota;
use App\Models\User;
use App\Support\EmpresaAtual;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Usuário de senha conhecida para o Playwright entrar.
 *
 * Não há cadastro aberto e a senha do comando é sorteada, então sem isto o E2E
 * não teria como fazer login.
 */
class E2ESeeder extends Seeder
{
    public const EMAIL = 'emissora@e2e.test';

    public const SENHA = 'senha-de-e2e';

    /**
     * O segredo do aplicativo autenticador dos usuários do E2E (11/12/2026):
     * o Playwright calcula o código com ele, como o celular faria
     * (e2e/helpers/auth.ts). Só vale aqui, como a senha.
     */
    public const SEGREDO_DOIS_FATORES = 'NOTASE2EHELPFLUXNOTASE2EHELPFLUX';

    public function run(): void
    {
        // Usuário com senha conhecida em produção é conta aberta. A trava vem
        // antes de qualquer coisa.
        if (! app()->environment(['local', 'testing', 'e2e'])) {
            throw new \RuntimeException('E2ESeeder não roda fora de ambiente de teste.');
        }

        // Tudo da HelpFlux: o seeder roda sem sessão, então diz a empresa.
        EmpresaAtual::fixar(Empresa::PRINCIPAL);

        $emissora = User::updateOrCreate(
            ['email' => self::EMAIL],
            [
                'name' => 'Emissora E2E',
                'papel' => 'emissor',
                'password' => Hash::make(self::SENHA),
                'email_verified_at' => now(),
            ],
        );

        User::updateOrCreate(
            ['email' => 'admin@e2e.test'],
            [
                'name' => 'Admin E2E',
                'papel' => 'admin',
                'password' => Hash::make(self::SENHA),
                'email_verified_at' => now(),
            ],
        );

        // Uma nota já autorizada, para o E2E exercitar o cancelamento sem
        // depender de emitir e fechar dentro do teste. É da emissora: desde
        // 10/12/2026 o emissor só vê as notas que ele mesmo emitiu.
        Nota::updateOrCreate(
            ['id_no_emissor' => 'fake-semente-emitida'],
            array_merge(Nota::factory()->emitida()->raw(), [
                'origem' => 'manual',
                'referencia_externa' => null,
                'tomador_nome' => 'Cliente Semente Ltda',
                'criada_por' => $emissora->id,
                'motivo_cancelamento' => null,
                'status' => 'emitida',
            ]),
        );

        // A nota mensal do mês passado, com o mês na descrição: o E2E copia e
        // acha o cliente por ela. É do admin, para não mudar a lista que os
        // testes da emissora contam.
        $mesPassado = now('America/Sao_Paulo')->startOfMonth()->subMonth();
        Nota::updateOrCreate(
            ['id_no_emissor' => 'fake-semente-mensal'],
            array_merge(Nota::factory()->emitida()->raw(), [
                'perfil' => 'desenvolvimento',
                'tomador_documento' => '11444777000161',
                'tomador_nome' => 'Cliente Mensal Ltda',
                'tomador_complemento' => 'Sala 12',
                'descricao' => 'Desenvolvimento de sistemas, '.$mesPassado->format('m/Y'),
                'valor' => 1234.56,
                'numero' => '60',
                'competencia' => $mesPassado->format('Y-m'),
                'criada_por' => User::firstWhere('email', 'admin@e2e.test')->id,
                'created_at' => $mesPassado->addDays(9)->setTime(12, 0),
            ]),
        );

        // Quem é da plataforma (a aba Empresas). A marca fica fora do
        // Fillable, por isso o forceFill.
        User::updateOrCreate(
            ['email' => 'plataforma@e2e.test'],
            [
                'name' => 'Plataforma E2E',
                'papel' => 'admin',
                'password' => Hash::make(self::SENHA),
                'email_verified_at' => now(),
            ],
        )->forceFill(['plataforma' => true])->save();

        // O segundo fator fica fora do Fillable, como a marca da plataforma.
        User::whereIn('email', [self::EMAIL, 'admin@e2e.test', 'plataforma@e2e.test'])->get()
            ->each(fn (User $usuario) => $usuario->forceFill([
                'dois_fatores_segredo' => self::SEGREDO_DOIS_FATORES,
                'dois_fatores_confirmado_em' => now(),
            ])->save());

        // Quem ainda não ligou o aplicativo: o primeiro login pede para ligar.
        User::updateOrCreate(
            ['email' => 'novata@e2e.test'],
            [
                'name' => 'Novata E2E',
                'papel' => 'emissor',
                'password' => Hash::make(self::SENHA),
                'email_verified_at' => now(),
            ],
        );

        // Uma empresa cliente fictícia, ainda sem perfil nem usuário.
        Empresa::updateOrCreate(['cnpj' => '11444777000161'], Empresa::factory()->raw());
    }
}

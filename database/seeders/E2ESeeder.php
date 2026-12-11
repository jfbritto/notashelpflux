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

        // Uma empresa cliente fictícia, ainda sem perfil nem usuário.
        Empresa::updateOrCreate(['cnpj' => '11444777000161'], Empresa::factory()->raw());
    }
}

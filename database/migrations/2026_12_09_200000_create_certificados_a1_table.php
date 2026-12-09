<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * O certificado A1 enviado pela tela do admin (09/12/2026), para a troca de
 * todo ano não depender de alguém no servidor.
 *
 * O .pfx e a senha ficam cifrados com a APP_KEY (cast `encrypted`): o backup
 * do banco, que sai do servidor toda noite, leva só o cifrado. Sem a APP_KEY
 * não se lê nada. A linha ativa é a sem `substituido_em`; quando outra entra
 * no lugar, a anterior fica só com os dados de leitura (titular, validade,
 * quem enviou) e perde o .pfx e a senha: um certificado trocado não tem por
 * que continuar guardado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('certificados_a1', function (Blueprint $table) {
            $table->id();

            $table->string('titular');
            $table->string('cnpj', 14);
            $table->string('emitido_por')->nullable();
            $table->char('impressao_digital', 64);
            $table->timestamp('valido_de')->nullable();
            $table->timestamp('valido_ate');

            // Cifrados; nulos depois da troca.
            $table->longText('pfx')->nullable();
            $table->text('senha')->nullable();

            $table->foreignId('enviado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('substituido_em')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('certificados_a1');
    }
};

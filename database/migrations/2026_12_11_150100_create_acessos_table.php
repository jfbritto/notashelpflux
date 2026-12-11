<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * O histórico de acessos de cada usuário (11/12/2026): cada entrada, com IP
 * e navegador, e cada código errado digitado depois da senha certa. Este
 * último é o sinal de que alguém tem a senha: o perfil mostra os dois para a
 * pessoa conferir.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('acessos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('evento', 30);
            $table->string('ip', 45)->nullable();
            $table->string('navegador', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('acessos');
    }
};

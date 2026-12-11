<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A verificação em duas etapas, obrigatória para todos (11/12/2026): depois
 * da senha, o código de seis dígitos do aplicativo autenticador. Desde a aba
 * Empresas, uma senha vazada da plataforma cria o master de qualquer empresa
 * e emite nota em nome dela.
 *
 * O segredo e os códigos de recuperação ficam cifrados com o `APP_KEY`, como
 * o certificado A1: o banco sozinho não basta para gerar um código. O
 * `ultimo_passo` é o intervalo de 30 s do último código aceito, para o mesmo
 * código não servir duas vezes.
 *
 * Vem num deploy antes do código que a lê, porque entre o `git reset` e o
 * `migrate` o código novo roda sobre o banco antigo (CLAUDE.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->text('dois_fatores_segredo')->nullable()->after('plataforma');
            $table->text('dois_fatores_recuperacao')->nullable()->after('dois_fatores_segredo');
            $table->timestamp('dois_fatores_confirmado_em')->nullable()->after('dois_fatores_recuperacao');
            $table->unsignedBigInteger('dois_fatores_ultimo_passo')->nullable()->after('dois_fatores_confirmado_em');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'dois_fatores_segredo',
                'dois_fatores_recuperacao',
                'dois_fatores_confirmado_em',
                'dois_fatores_ultimo_passo',
            ]);
        });
    }
};

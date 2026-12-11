<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * O papel da plataforma (multiempresa, decisão 7): a equipe da HelpFlux que
 * cadastra empresas e perfis. É uma marca à parte do `papel`, que continua
 * dizendo o que a pessoa alcança dentro da própria empresa: quem é da
 * plataforma pode ser master ou emissor da HelpFlux.
 *
 * Vem num deploy antes do código que a lê, porque entre o `git reset` e o
 * `migrate` o código novo roda sobre o banco antigo (CLAUDE.md). Ninguém
 * nasce com ela: só o comando `usuario:plataforma` a liga.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('plataforma')->default(false)->after('papel');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('plataforma');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Multiempresa, fase 2: o nome de exibição e a série da DPS de cada empresa.
 *
 * A série é da empresa (decisão 10): a HelpFlux fica com a de hoje
 * (NACIONAL_SERIE). O nome é o de exibição (assunto do aviso do
 * certificado, telas da plataforma); a razão social continua sendo a do
 * cadastro.
 *
 * Vai num deploy antes do código que usa as duas colunas: entre o git reset
 * e o migrate o código novo roda sobre o banco antigo (deploy-notas.sh), e a
 * DPS sairia sem série. O código de antes não lê nenhuma delas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->string('nome', 60)->after('id');
            $table->string('serie_dps', 5)->after('reg_esp_trib');
        });

        // O deploy roda a migração antes do config:cache: NACIONAL_SERIE já
        // estava no cache do deploy anterior.
        DB::table('empresas')->where('id', 1)->update([
            'nome' => 'HelpFlux',
            'serie_dps' => str_pad((string) (config('fiscal.nacional.serie') ?: '00001'), 5, '0', STR_PAD_LEFT),
        ]);
    }

    public function down(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->dropColumn(['nome', 'serie_dps']);
        });
    }
};

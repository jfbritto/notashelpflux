<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Usuário se desativa, não se apaga (10/12/2026): as notas guardam quem as
 * emitiu (`notas.criada_por`), e o histórico fiscal não pode perder o autor.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('desativado_em')->nullable()->after('papel');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('desativado_em');
        });
    }
};

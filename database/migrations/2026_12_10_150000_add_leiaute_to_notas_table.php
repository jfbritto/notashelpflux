<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * O leiaute da DPS de cada nota do Portal Nacional (10/12/2026): 1.02, ou o
 * 1.01 da reserva do E0657. Como o gateway, ele não muda depois do envio:
 * consulta, reenvio e cancelamento vão pelo endereço do leiaute da nota.
 * Nulo é o 1.02 (as notas do nacional de antes desta coluna, e as da Notaas,
 * que não usam).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notas', function (Blueprint $table) {
            $table->string('leiaute', 4)->nullable()->after('emissor');
        });
    }

    public function down(): void
    {
        Schema::table('notas', function (Blueprint $table) {
            $table->dropColumn('leiaute');
        });
    }
};

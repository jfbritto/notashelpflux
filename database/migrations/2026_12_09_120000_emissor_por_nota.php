<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * O segundo gateway (Portal Nacional, 09/12/2026).
 *
 *   - `emissor`: o gateway que emitiu a nota, gravado na criação. Consulta,
 *     reenvio e cancelamento passam sempre por ele; a nota nunca troca de
 *     gateway no meio, ou o mesmo serviço sairia em duas notas. As que já
 *     existem são todas da Notaas.
 *   - `notaas_invoice_id` vira `id_no_emissor`: o elo com o emissor. Na
 *     Notaas é o invoiceId; no nacional, a chave de acesso.
 *   - `sequencias`: o número da DPS no nacional. A série é nossa, e o número
 *     não pode repetir dentro dela (E0014).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notas', function (Blueprint $table) {
            $table->renameColumn('notaas_invoice_id', 'id_no_emissor');
        });

        Schema::table('notas', function (Blueprint $table) {
            $table->string('emissor', 20)->default('notaas')->after('status');
        });

        Schema::create('sequencias', function (Blueprint $table) {
            $table->string('nome', 60)->primary();
            $table->unsignedBigInteger('valor');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sequencias');

        Schema::table('notas', function (Blueprint $table) {
            $table->dropColumn('emissor');
        });

        Schema::table('notas', function (Blueprint $table) {
            $table->renameColumn('id_no_emissor', 'notaas_invoice_id');
        });
    }
};

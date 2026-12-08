<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Três colunas que a documentação da Notaas pediu (conferida em 08/12/2026).
 *
 *   - `chave_idempotencia`: a Idempotency-Key do envio. A mesma chave com o
 *     mesmo corpo devolve a nota que a Notaas já recebeu, em vez de emitir
 *     outra. É gravada ANTES do primeiro envio, e é por ela que se sabe que
 *     uma nota sem resposta pode ser reenviada sem duplicar: nota antiga,
 *     sem chave, nunca é reenviada.
 *   - `corpo_enviado`: o corpo exato do primeiro envio. O reenvio manda este,
 *     e não um remontado: se o perfil mudar no config entre os dois (um
 *     grupo IBS/CBS novo, por exemplo), o corpo remontado seria outro, e a
 *     Notaas responderia 409 a uma nota que pode já ter saído.
 *   - `cancelamento_recusado`: o motivo de a prefeitura recusar o
 *     cancelamento. A nota continua emitida (o documento vale), e a recusa
 *     fica à vista na lista até alguém pedir de novo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notas', function (Blueprint $table) {
            $table->string('chave_idempotencia', 80)->nullable()->unique()->after('notaas_invoice_id');
            // Texto, e não json: a coluna json do MySQL reordena as chaves, e
            // o reenvio precisa ser byte a byte o primeiro.
            $table->text('corpo_enviado')->nullable()->after('chave_idempotencia');
            $table->text('cancelamento_recusado')->nullable()->after('cancelamento_solicitado_em');
        });
    }

    public function down(): void
    {
        Schema::table('notas', function (Blueprint $table) {
            $table->dropUnique(['chave_idempotencia']);
            $table->dropColumn(['chave_idempotencia', 'corpo_enviado', 'cancelamento_recusado']);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Até 08/12/2026 o `numero` das notas guardava a chave de acesso (pelo
 * webhook) ou o id da DPS (pela consulta), e não o número do DANFSe. Esta
 * migração tira o número da chave nacional, a mesma regra de
 * App\Support\ChaveDeAcesso, copiada aqui para a migração não mudar se a
 * classe mudar.
 *
 * A chave é procurada nas duas colunas, porque nas notas antigas ela pode
 * estar em qualquer uma. Nota sem chave nacional em nenhuma das duas fica
 * como está. Não usa o Eloquent: o `updated_at` continua o do último
 * desfecho, e nenhum retorno sai para os SaaS.
 */
return new class extends Migration
{
    private const NACIONAL = '/^\d{9}[0-9A-Z]{14}(\d{13})\d{14}$/';

    public function up(): void
    {
        DB::table('notas')
            ->where(fn ($q) => $q->whereNotNull('chave_acesso')->orWhereNotNull('numero'))
            ->orderBy('id')
            ->select(['id', 'numero', 'chave_acesso'])
            ->each(function (object $nota) {
                foreach ([$nota->chave_acesso, $nota->numero] as $candidata) {
                    if ($candidata !== null && preg_match(self::NACIONAL, $candidata, $partes)) {
                        DB::table('notas')->where('id', $nota->id)->update([
                            'chave_acesso' => $candidata,
                            'numero' => ltrim($partes[1], '0') ?: null,
                        ]);

                        return;
                    }
                }
            });
    }

    /** Volta ao que a maioria tinha antes: a chave no lugar do número. */
    public function down(): void
    {
        DB::table('notas')
            ->whereNotNull('chave_acesso')
            ->whereRaw('CHAR_LENGTH(chave_acesso) = 50')
            ->update(['numero' => DB::raw('chave_acesso')]);
    }
};

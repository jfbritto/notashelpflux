<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Contador que nunca entrega o mesmo número duas vezes, com a linha travada
 * no MySQL (tabela `sequencias`).
 *
 * Usado pelo número da DPS do Portal Nacional: dois envios ao mesmo tempo com
 * o mesmo número fariam a Sefin recusar o segundo (E0014) como se fosse a
 * repetição do primeiro. Buraco na sequência (um processo que morreu depois
 * de pegar o número) não tem problema; repetição tem.
 */
final class Sequencia
{
    public static function proximo(string $nome): int
    {
        return DB::transaction(function () use ($nome) {
            DB::table('sequencias')->insertOrIgnore(['nome' => $nome, 'valor' => 0]);

            $atual = (int) DB::table('sequencias')->where('nome', $nome)->lockForUpdate()->value('valor');
            DB::table('sequencias')->where('nome', $nome)->update(['valor' => $atual + 1]);

            return $atual + 1;
        });
    }
}

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Multiempresa, fase 1 (docs/superpowers/specs/2026-12-10-multiempresa.md).
 *
 * A empresa é o emitente: um CNPJ, uma empresa. A HelpFlux vira a nº 1 com
 * os valores que o config/fiscal.php tinha nesta data, e tudo o que já
 * existe (notas, usuários, aplicações e certificados) passa a ser dela.
 * Nenhuma nota muda: a DPS sai igual, byte a byte (EmpresaNaDpsTest).
 *
 * A idempotência da API passa a ser por empresa (decisão 11): a mesma
 * referência de outra empresa é outra nota.
 */
return new class extends Migration
{
    private const TABELAS = ['users', 'aplicacoes', 'certificados_a1', 'notas'];

    public function up(): void
    {
        Schema::create('empresas', function (Blueprint $table) {
            $table->id();
            $table->string('cnpj', 14)->unique();
            $table->string('razao_social');
            // O município do emitente: vai no id da DPS e no cLocEmi, e é o
            // local da prestação padrão das notas da API.
            $table->string('codigo_municipio', 7);
            $table->string('nome_municipio');
            // A situação no Simples (prest/regTrib da DPS), que precisa bater
            // com o cadastro do Simples na competência (E0160).
            $table->unsignedTinyInteger('op_simp_nac');
            $table->unsignedTinyInteger('reg_ap_trib_sn');
            $table->unsignedTinyInteger('reg_esp_trib');
            $table->timestamps();
        });

        // O deploy roda a migração antes do config:cache, ainda com o cache
        // do deploy anterior, que não tem a razão social (chave nova): daí o
        // valor de reserva. As outras chaves já estavam lá.
        DB::table('empresas')->insert([
            'id' => 1,
            'cnpj' => (string) config('fiscal.prestador.cnpj'),
            'razao_social' => (string) (config('fiscal.prestador.razao_social') ?: 'HELPFLUX SOLUCOES EM TECNOLOGIA LTDA'),
            'codigo_municipio' => (string) config('fiscal.prestador.codigo_municipio'),
            'nome_municipio' => (string) config('fiscal.prestador.nome_municipio'),
            'op_simp_nac' => (int) config('fiscal.prestador.simples_nacional.op_simp_nac'),
            'reg_ap_trib_sn' => (int) config('fiscal.prestador.simples_nacional.reg_ap_trib_sn'),
            'reg_esp_trib' => (int) config('fiscal.prestador.simples_nacional.reg_esp_trib'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Em três passos porque as tabelas já têm linhas em produção: a
        // coluna nasce vazia, recebe a empresa nº 1 e só então fica
        // obrigatória, com a chave estrangeira.
        foreach (self::TABELAS as $tabela) {
            Schema::table($tabela, function (Blueprint $table) {
                $table->unsignedBigInteger('empresa_id')->nullable()->after('id');
            });

            DB::table($tabela)->update(['empresa_id' => 1]);

            Schema::table($tabela, function (Blueprint $table) {
                $table->unsignedBigInteger('empresa_id')->nullable(false)->change();
                $table->foreign('empresa_id')->references('id')->on('empresas');
            });
        }

        Schema::table('notas', function (Blueprint $table) {
            $table->unique(['empresa_id', 'origem', 'referencia_externa']);
            $table->dropUnique(['origem', 'referencia_externa']);
        });
    }

    public function down(): void
    {
        // As chaves estrangeiras primeiro: o MySQL passa a usar o índice
        // único novo para a de `notas.empresa_id` e não deixa apagá-lo antes.
        foreach (self::TABELAS as $tabela) {
            Schema::table($tabela, function (Blueprint $table) {
                $table->dropForeign(['empresa_id']);
            });
        }

        Schema::table('notas', function (Blueprint $table) {
            $table->unique(['origem', 'referencia_externa']);
            $table->dropUnique(['empresa_id', 'origem', 'referencia_externa']);
        });

        foreach (self::TABELAS as $tabela) {
            Schema::table($tabela, function (Blueprint $table) {
                $table->dropColumn('empresa_id');
            });
        }

        Schema::dropIfExists('empresas');
    }
};

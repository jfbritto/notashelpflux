<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Multiempresa, fase 2: os perfis de serviço saem do config/fiscal.php e
 * passam a ser de cada empresa (decisão 4 do desenho). A nota e a aplicação
 * continuam guardando a chave do perfil (`software`, `nutricao`), que vale
 * dentro da empresa delas.
 *
 * Os três perfis da HelpFlux entram com os valores do config de hoje,
 * copiados aqui, e não lidos de lá: o config vai perder os perfis, e esta
 * migração precisa continuar criando o banco dos testes do mesmo jeito. O
 * PR #39 conferiu a cópia campo a campo contra o config (PerfisNoBancoTest
 * daquela versão), e os gabaritos do EmpresaNaDpsTest seguram as notas.
 *
 * Vai num deploy antes do código que lê a tabela: entre o git reset e o
 * migrate o código novo roda sobre o banco antigo (deploy-notas.sh). O
 * código de antes não lê esta tabela.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('perfis', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            // A chave gravada em `notas.perfil` e `aplicacoes.perfil`.
            $table->string('chave', 40);
            $table->string('rotulo', 80);
            // Metadado para gente: o item da LC 116 não vai na DPS nem no
            // corpo da Notaas (PayloadDaNota).
            $table->string('item_lista_servico', 10)->nullable();
            $table->string('codigo_tributacao_nacional', 6);
            $table->string('nbs', 12)->nullable();
            $table->string('descricao_padrao');
            // O que a tela SUGERE como local da prestação; a nota grava o
            // município escolhido.
            $table->string('local_prestacao_padrao', 10);
            // O ISS (2,01% na HelpFlux), que só a Notaas usa. Não é a
            // alíquota do Simples Nacional.
            $table->decimal('aliquota', 5, 2);
            // Falso tira o perfil do formulário: o que sai sozinho pela API
            // não fica à mão para alguém emitir em duplicidade.
            $table->boolean('manual')->default(true);
            $table->boolean('exige_endereco_do_tomador')->default(false);
            // A tupla IBS/CBS, só copiada de nota real do mesmo serviço e do
            // mesmo prestador. Sem ela (os três nulos), o grupo não vai.
            $table->string('ibscbs_cst', 3)->nullable();
            $table->string('ibscbs_classificacao_tributaria', 6)->nullable();
            $table->string('ibscbs_indicador_operacao', 6)->nullable();
            // De que notas reais os códigos e a tupla saíram.
            $table->text('procedencia')->nullable();
            $table->timestamps();

            $table->unique(['empresa_id', 'chave']);
        });

        $agora = now();

        DB::table('perfis')->insert(array_map(fn (array $perfil) => $perfil + [
            'empresa_id' => 1,
            'created_at' => $agora,
            'updated_at' => $agora,
        ], [
            [
                'chave' => 'software',
                'rotulo' => 'Licenciamento de software',
                'item_lista_servico' => '1.05',
                'codigo_tributacao_nacional' => '010501',
                'nbs' => '1.1103.22.00',
                'descricao_padrao' => 'Licenciamento de uso de software',
                'local_prestacao_padrao' => 'prestador',
                'aliquota' => 2.01,
                'manual' => false,
                'exige_endereco_do_tomador' => true,
                'ibscbs_cst' => '000',
                'ibscbs_classificacao_tributaria' => '000001',
                'ibscbs_indicador_operacao' => '100501',
                'procedencia' => 'Códigos e NBS conferidos na RPS 189 (04/08/2026, mensalidade do HelpDiet). '
                    .'IBS/CBS de uma NFS-e real emitida no Emissor Nacional para o mesmo serviço (01.05.01, NBS 1.1103.22.00).',
            ],
            [
                'chave' => 'desenvolvimento',
                'rotulo' => 'Desenvolvimento de sistemas',
                'item_lista_servico' => '1.01',
                'codigo_tributacao_nacional' => '010101',
                'nbs' => '1.1502.20.00',
                'descricao_padrao' => 'Análise e desenvolvimento de sistemas.',
                'local_prestacao_padrao' => 'prestador',
                'aliquota' => 2.01,
                'manual' => true,
                'exige_endereco_do_tomador' => true,
                'ibscbs_cst' => '000',
                'ibscbs_classificacao_tributaria' => '000001',
                'ibscbs_indicador_operacao' => '100501',
                'procedencia' => 'Códigos conferidos na RPS 181 (06/07/2026). '
                    .'Descrição e IBS/CBS da NFS-e nº 25 do portal (23/09/2026, 01.01.01, NBS 1.1502.20.00).',
            ],
            [
                'chave' => 'nutricao',
                'rotulo' => 'Atendimento nutricional',
                'item_lista_servico' => '4.10',
                'codigo_tributacao_nacional' => '041001',
                'nbs' => '1.2301.99.00',
                'descricao_padrao' => 'Atendimentos nutricionais',
                'local_prestacao_padrao' => 'tomador',
                'aliquota' => 2.01,
                'manual' => true,
                'exige_endereco_do_tomador' => false,
                'ibscbs_cst' => '200',
                'ibscbs_classificacao_tributaria' => '200029',
                'ibscbs_indicador_operacao' => '030101',
                'procedencia' => 'Códigos conferidos na DANFSe de 06/08/2026. '
                    .'IBS/CBS da NFS-e nº 26 do portal (05/10/2026, 04.10.01, NBS 1.2301.99.00).',
            ],
        ]));
    }

    public function down(): void
    {
        Schema::dropIfExists('perfis');
    }
};

<?php

namespace Tests\Feature;

use App\Models\Nota;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ListaDeNotasTest extends TestCase
{
    use RefreshDatabase;

    public function test_visitante_nao_ve_a_lista(): void
    {
        $this->get(route('notas.index'))->assertRedirect(route('login'));
    }

    public function test_a_lista_mostra_situacao_e_os_links_de_documento(): void
    {
        Nota::factory()->emitida()->create([
            'tomador_nome' => 'Clínica Exemplo Ltda',
            'pdf_url' => 'https://storage.notaas.test/n.pdf',
            'xml_url' => 'https://storage.notaas.test/n.xml',
        ]);

        $this->actingAs(User::factory()->create(['papel' => 'admin']))
            ->get(route('notas.index'))
            ->assertOk()
            ->assertSee('Clínica Exemplo Ltda')
            ->assertSee('Emitida')
            ->assertSee('https://storage.notaas.test/n.pdf');
    }

    /** A coluna guarda só os dígitos; a lista mostra o documento como se lê. */
    public function test_a_lista_mostra_o_documento_do_cliente_com_mascara(): void
    {
        Nota::factory()->create(['tomador_tipo' => 'pj', 'tomador_documento' => '11222333000181']);
        Nota::factory()->create(['tomador_tipo' => 'pf', 'tomador_documento' => '52998224725']);

        $this->actingAs(User::factory()->create(['papel' => 'admin']))
            ->get(route('notas.index'))
            ->assertSee('11.222.333/0001-81')
            ->assertSee('529.982.247-25');
    }

    /**
     * Nota recusada não pode se passar por pendente. No TreinaEdu isso
     * escondeu uma nota parada por um dia: quem olhava a tela para entender o
     * que houve não descobria nada.
     */
    public function test_nota_com_erro_nao_aparece_como_em_emissao(): void
    {
        Nota::factory()->create(['status' => 'erro', 'erro' => 'E0120 inscricao do prestador']);

        // O seletor de situação tem "Não emitidas" e "e em emissão" nas
        // opções: a conferência é no selo da linha.
        $this->actingAs(User::factory()->create(['papel' => 'admin']))
            ->get(route('notas.index', ['situacao' => 'erro']))
            ->assertSee('E0120 inscricao do prestador')
            ->assertSee('font-medium bg-red-50 text-red-700 border-red-200">Não emitida</span>', false)
            ->assertDontSee('>Em emissão</span>', false);
    }

    // ------------------------------------------------- filtro de situação

    private function umaDeCadaSituacao(): void
    {
        Nota::factory()->emitida()->create(['tomador_nome' => 'Cliente Emitida']);
        Nota::factory()->create(['tomador_nome' => 'Cliente Em Emissao']);
        Nota::factory()->create(['status' => 'erro', 'erro' => 'recusada', 'tomador_nome' => 'Cliente Recusada']);
        Nota::factory()->emitida()->create(['status' => 'cancelada', 'tomador_nome' => 'Cliente Cancelada']);
    }

    /**
     * O padrão traz as que deram certo e as que estão a caminho: esconder a
     * nota em emissão logo depois do envio convidaria a emitir de novo.
     */
    public function test_a_lista_comeca_nas_emitidas_e_em_emissao(): void
    {
        $this->umaDeCadaSituacao();

        $this->actingAs(User::factory()->create(['papel' => 'admin']))
            ->get(route('notas.index'))
            ->assertSee('Cliente Emitida')
            ->assertSee('Cliente Em Emissao')
            ->assertDontSee('Cliente Recusada')
            ->assertDontSee('Cliente Cancelada')
            ->assertDontSee('Limpar filtros');
    }

    public function test_o_filtro_de_situacao_separa_as_notas(): void
    {
        $this->umaDeCadaSituacao();
        $usuario = User::factory()->create(['papel' => 'admin']);
        $nomes = ['Cliente Emitida', 'Cliente Em Emissao', 'Cliente Recusada', 'Cliente Cancelada'];

        $esperado = [
            'erro' => ['Cliente Recusada'],
            'cancelada' => ['Cliente Cancelada'],
            'todas' => $nomes,
            // Valor fora da lista cai no padrão, como os outros filtros.
            'qualquer' => ['Cliente Emitida', 'Cliente Em Emissao'],
        ];

        foreach ($esperado as $situacao => $visiveis) {
            $resposta = $this->actingAs($usuario)->get(route('notas.index', ['situacao' => $situacao]))->assertOk();
            foreach ($nomes as $nome) {
                in_array($nome, $visiveis, true) ? $resposta->assertSee($nome) : $resposta->assertDontSee($nome);
            }
        }

        $this->actingAs($usuario)->get(route('notas.index', ['situacao' => 'erro']))
            ->assertSee('<option value="erro" selected', false)
            ->assertSee('Limpar filtros');
    }

    // ------------------------------------------------- coluna do emissor

    /** O gateway de cada nota, para o admin, que é quem escolhe. */
    public function test_a_coluna_do_emissor_e_do_admin(): void
    {
        Nota::factory()->emitida()->create(['emissor' => 'nacional']);
        Nota::factory()->emitida()->create(['emissor' => 'notaas']);

        $this->actingAs(User::factory()->create(['papel' => 'admin']))
            ->get(route('notas.index'))
            ->assertSee('>Emissor</th>', false)
            ->assertSee('data-emissor="nacional">Portal Nacional</td>', false)
            ->assertSee('data-emissor="notaas">Notaas</td>', false);

        $this->actingAs(User::factory()->create(['papel' => 'emissor']))
            ->get(route('notas.index'))
            ->assertDontSee('data-emissor', false);
    }

    /**
     * A emissora vê as notas dela; o admin acompanha a operação inteira. É a
     * diferença entre emitir e administrar.
     */
    /**
     * Desde 10/12/2026 o emissor vê só as notas que ele mesmo emitiu; antes
     * via todas as manuais, de qualquer um. O master vê todas.
     */
    public function test_emissor_ve_so_as_dele_e_master_ve_todas(): void
    {
        $brunelli = User::factory()->create(['papel' => 'emissor']);
        $outra = User::factory()->create(['papel' => 'emissor']);
        $master = User::factory()->create(['papel' => 'admin']);

        Nota::factory()->create(['origem' => 'manual', 'criada_por' => $brunelli->id, 'tomador_nome' => 'Paciente da Brunelli']);
        Nota::factory()->create(['origem' => 'manual', 'criada_por' => $outra->id, 'tomador_nome' => 'Paciente da Outra']);
        Nota::factory()->create(['origem' => 'manual', 'criada_por' => $master->id, 'tomador_nome' => 'Cliente do Master']);
        Nota::factory()->create([
            'origem' => 'treinaedu', 'referencia_externa' => 'inv-1', 'tomador_nome' => 'Empresa Assinante',
        ]);

        $this->actingAs($brunelli)
            ->get(route('notas.index'))
            ->assertSee('Paciente da Brunelli')
            ->assertDontSee('Paciente da Outra')
            ->assertDontSee('Cliente do Master')
            ->assertDontSee('Empresa Assinante');

        $this->actingAs($master)
            ->get(route('notas.index'))
            ->assertSee('Paciente da Brunelli')
            ->assertSee('Paciente da Outra')
            ->assertSee('Cliente do Master')
            ->assertSee('Empresa Assinante');
    }

    /**
     * O que resolve o paciente recorrente sem construir cadastro de pacientes.
     */
    public function test_repetir_nota_abre_o_formulario_com_o_cliente_preenchido(): void
    {
        $nota = Nota::factory()->create([
            'tomador_nome' => 'Clínica Exemplo Ltda',
            'tomador_documento' => '11222333000181',
        ]);

        $this->actingAs(User::factory()->create(['papel' => 'admin']))
            ->get(route('notas.create', ['repetir' => $nota->id]))
            ->assertOk()
            ->assertSee('Clínica Exemplo Ltda')
            ->assertSee('Repetindo a nota', false);
    }

    /**
     * De quem foi a geração: o tipo de serviço aparece por extenso e a origem
     * como selo, separando o que nasceu na tela do que chegou pela API.
     */
    public function test_a_lista_diz_o_servico_e_a_origem_de_cada_nota(): void
    {
        Nota::factory()->create(['perfil' => 'nutricao', 'origem' => 'manual']);
        Nota::factory()->create([
            'perfil' => 'software', 'origem' => 'treinaedu', 'referencia_externa' => 'inv-1',
        ]);

        $this->actingAs(User::factory()->create(['papel' => 'admin']))
            ->get(route('notas.index'))
            ->assertSee('Atendimento nutricional')
            ->assertSee('Licenciamento de software')
            ->assertSee('Manual')
            ->assertSee('API · TreinaEdu');
    }

    /**
     * Quem emitiu só faz sentido pra nota manual, que tem um usuário por
     * trás. A de API não tem: o selo de origem já diz que foi automático.
     */
    public function test_a_lista_diz_quem_emitiu_a_nota_manual(): void
    {
        $emissora = User::factory()->create(['name' => 'Brunelli Santos']);
        Nota::factory()->create([
            'origem' => 'manual', 'criada_por' => $emissora->id, 'tomador_nome' => 'Paciente da Brunelli',
        ]);

        $this->actingAs(User::factory()->create(['papel' => 'admin']))
            ->get(route('notas.index'))
            ->assertSee('Manual · Brunelli');
    }

    /** Nota manual sem autor conhecido (dado antigo) não quebra o selo. */
    public function test_nota_manual_sem_autor_mostra_so_o_selo(): void
    {
        Nota::factory()->create([
            'origem' => 'manual', 'criada_por' => null, 'tomador_nome' => 'Paciente Sem Autor',
        ]);

        $this->actingAs(User::factory()->create(['papel' => 'admin']))
            ->get(route('notas.index'))
            ->assertSee('Paciente Sem Autor')
            // O filtro de origem sempre lista "API · TreinaEdu" nas opções,
            // então o "·" sozinho aparece na página. O que não pode
            // acontecer é o selo desta nota ficar "Manual ·" com nada depois.
            ->assertDontSee('Manual · ');
    }

    public function test_o_filtro_por_servico_separa_as_notas(): void
    {
        Nota::factory()->create(['perfil' => 'nutricao', 'tomador_nome' => 'Paciente da Nutricao']);
        Nota::factory()->create(['perfil' => 'desenvolvimento', 'tomador_nome' => 'Cliente do Sistema']);

        $this->actingAs(User::factory()->create(['papel' => 'admin']))
            ->get(route('notas.index', ['perfil' => 'nutricao']))
            ->assertSee('Paciente da Nutricao')
            ->assertDontSee('Cliente do Sistema');
    }

    public function test_o_filtro_por_origem_e_do_admin(): void
    {
        Nota::factory()->create(['origem' => 'manual', 'tomador_nome' => 'Paciente Manual']);
        Nota::factory()->create([
            'origem' => 'treinaedu', 'referencia_externa' => 'inv-2', 'tomador_nome' => 'Assinante Api',
        ]);

        $this->actingAs(User::factory()->create(['papel' => 'admin']))
            ->get(route('notas.index', ['origem' => 'treinaedu']))
            ->assertSee('Assinante Api')
            ->assertDontSee('Paciente Manual');
    }

    /** O Hotel em Dia entra no selo e no filtro como os outros SaaS. */
    public function test_a_origem_hotel_em_dia_tem_selo_e_filtro(): void
    {
        Nota::factory()->create(['origem' => 'manual', 'tomador_nome' => 'Paciente Manual']);
        Nota::factory()->create([
            'origem' => 'hotelemdia', 'perfil' => 'software', 'referencia_externa' => 'f-1', 'tomador_nome' => 'Hotel Assinante',
        ]);

        $this->actingAs(User::factory()->create(['papel' => 'admin']))
            ->get(route('notas.index', ['origem' => 'hotelemdia']))
            ->assertSee('Hotel Assinante')
            ->assertSee('API · Hotel em Dia')
            ->assertSee('<option value="hotelemdia" selected', false)
            ->assertDontSee('Paciente Manual');
    }

    /**
     * Cada SaaS aparece com o próprio ícone, e o arquivo existe: um SaaS novo
     * em config/fiscal.php sem ícone em public/img/origens quebra aqui.
     */
    public function test_cada_saas_aparece_com_o_proprio_icone(): void
    {
        $saas = array_diff(array_keys(config('fiscal.origens')), ['manual']);
        foreach ($saas as $i => $origem) {
            Nota::factory()->create(['origem' => $origem, 'perfil' => 'software', 'referencia_externa' => 'ref-'.$i]);
        }
        Nota::factory()->create(['origem' => 'manual', 'tomador_nome' => 'Paciente Manual']);

        $html = $this->actingAs(User::factory()->create(['papel' => 'admin']))
            ->get(route('notas.index'))
            ->assertOk()
            ->assertSee('API · Nutriii')
            ->getContent();

        preg_match_all('#/img/origens/([a-z]+)\.(svg|png)"#', $html, $icones, PREG_SET_ORDER);
        $this->assertEqualsCanonicalizing(array_values($saas), array_column($icones, 1));
        foreach ($icones as [, $origem, $extensao]) {
            $this->assertFileExists(public_path("img/origens/{$origem}.{$extensao}"));
        }
    }

    /** Repetir só vale para nota manual: as dos SaaS vêm da cobrança deles. */
    public function test_nota_de_saas_nao_e_repetivel(): void
    {
        $nota = Nota::factory()->create([
            'origem' => 'treinaedu', 'referencia_externa' => 'inv-1', 'tomador_nome' => 'Empresa Assinante',
        ]);

        $this->actingAs(User::factory()->create(['papel' => 'admin']))
            ->get(route('notas.create', ['repetir' => $nota->id]))
            ->assertOk()
            ->assertDontSee('Repetindo a nota', false);
    }

    /** Sem o botão, a nota emitida sem PDF não tinha como buscá-lo. */
    public function test_nota_emitida_sem_pdf_mostra_buscar_pdf(): void
    {
        Nota::factory()->emitida()->create(['id_no_emissor' => 'abc-1']);

        $this->actingAs(User::factory()->create(['papel' => 'admin']))
            ->get(route('notas.index'))
            ->assertSee('Buscar PDF');
    }

    public function test_nota_emitida_com_pdf_nao_mostra_buscar_pdf(): void
    {
        Nota::factory()->emitida()->create([
            'id_no_emissor' => 'abc-1',
            'pdf_url' => 'https://storage.notaas.test/n.pdf',
        ]);

        $this->actingAs(User::factory()->create(['papel' => 'admin']))
            ->get(route('notas.index'))
            ->assertDontSee('Buscar PDF');
    }

    // ------------------------------------------------- contador do mês

    private function contador(User $usuario): ?string
    {
        $html = $this->actingAs($usuario)->get(route('notas.index'))->assertOk()->getContent();

        return preg_match('/<span[^>]*data-contador-do-mes[^>]*>(.*?)<\/span>/s', $html, $m)
            ? trim(preg_replace('/\s+/', ' ', strip_tags($m[1])))
            : null;
    }

    /**
     * O plano da Notaas é por mês e as origens somam. Conta o que foi à
     * Notaas neste mês de Brasília; a nota sem id do emissor não gastou nada.
     */
    public function test_o_admin_ve_quantas_notas_a_notaas_recebeu_no_mes(): void
    {
        $this->travelTo(Carbon::create(2026, 12, 15, 13, 0, 0, 'UTC'));

        Nota::factory()->count(2)->create(['id_no_emissor' => fn () => 'inv-'.uniqid()]);
        Nota::factory()->create(['origem' => 'treinaedu', 'referencia_externa' => 'f-1', 'id_no_emissor' => 'inv-api']);
        Nota::factory()->create(['id_no_emissor' => null]);
        // A do Portal Nacional não passa pela Notaas.
        Nota::factory()->create(['emissor' => 'nacional', 'id_no_emissor' => '32045592258063432000121000000000000726121234567890']);
        // 30/11 às 22h em Brasília já é 01/12 em UTC, e é do mês passado.
        Nota::factory()->create([
            'id_no_emissor' => 'inv-velha',
            'created_at' => Carbon::create(2026, 12, 1, 1, 0, 0, 'UTC'),
        ]);

        $this->assertSame('Notaas neste mês: 3 de 20', $this->contador(User::factory()->create(['papel' => 'admin'])));
    }

    public function test_a_emissora_nao_ve_o_contador(): void
    {
        Nota::factory()->create(['id_no_emissor' => 'inv-1']);

        $this->assertNull($this->contador(User::factory()->create()));
    }

    public function test_no_limite_do_plano_o_contador_avisa(): void
    {
        config(['fiscal.notaas.limite_mensal' => 2]);
        Nota::factory()->count(2)->create(['id_no_emissor' => fn () => 'inv-'.uniqid()]);

        $this->assertStringContainsString(
            'limite do plano atingido',
            $this->contador(User::factory()->create(['papel' => 'admin'])),
        );
    }

    public function test_sem_limite_configurado_mostra_so_a_contagem(): void
    {
        config(['fiscal.notaas.limite_mensal' => 0]);
        Nota::factory()->create(['id_no_emissor' => 'inv-1']);

        $this->assertSame('Notaas neste mês: 1', $this->contador(User::factory()->create(['papel' => 'admin'])));
    }
}

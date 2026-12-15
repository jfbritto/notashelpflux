<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Nota;
use App\Models\Perfil;
use App\Models\User;
use App\Services\Emissor\EmissorFalso;
use App\Services\Emissor\PayloadDaNota;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class EmissaoManualTest extends TestCase
{
    use RefreshDatabase;

    private User $emissora;

    protected function setUp(): void
    {
        parent::setUp();
        $this->emissora = User::factory()->create(['papel' => 'emissor']);
    }

    protected function tearDown(): void
    {
        EmissorFalso::esquecer();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function formulario(array $extra = []): array
    {
        return array_merge([
            'perfil' => 'nutricao',
            'tomador_tipo' => 'pj',
            'tomador_documento' => '11.222.333/0001-81',
            'tomador_nome' => 'Clínica Exemplo Ltda',
            'tomador_email' => 'financeiro@exemplo.test',
            'tomador_cep' => '29055-450',
            'tomador_logradouro' => 'Rua Exemplo',
            'tomador_numero' => '78',
            'tomador_bairro' => 'Praia do Canto',
            'tomador_cidade' => 'Vitória',
            'tomador_uf' => 'ES',
            'tomador_ibge' => '3205309',
            'local_prestacao_nome' => 'Vitória',
            'local_prestacao_ibge' => '3205309',
            'descricao' => 'Atendimentos nutricionais - projeto X',
            'valor' => '2100.00',
        ], $extra);
    }

    public function test_visitante_nao_chega_na_tela(): void
    {
        $this->get(route('notas.create'))->assertRedirect(route('login'));
        $this->post(route('notas.store'), $this->formulario())->assertRedirect(route('login'));
    }

    public function test_emitir_pela_tela_cria_a_nota_com_o_perfil_de_nutricao(): void
    {
        $this->actingAs($this->emissora)
            ->post(route('notas.store'), $this->formulario())
            ->assertRedirect(route('notas.index'));

        $nota = Nota::first();

        $this->assertSame('manual', $nota->origem);
        $this->assertSame('nutricao', $nota->perfil);
        $this->assertSame('11222333000181', $nota->tomador_documento); // sem máscara
        $this->assertSame($this->emissora->id, $nota->criada_por);
        $this->assertNotNull($nota->id_no_emissor);
    }

    /**
     * A tela escolhe ENTRE os perfis do servidor, nunca os códigos em si.
     */
    public function test_a_tela_emite_nos_tipos_manuais(): void
    {
        $this->actingAs($this->emissora)->post(route('notas.store'), $this->formulario(['perfil' => 'nutricao']));
        $this->assertSame('041001', Nota::first()->perfilDeServico()['codigo_tributacao_nacional']);

        Nota::query()->delete();

        $this->actingAs($this->emissora)->post(route('notas.store'), $this->formulario(['perfil' => 'desenvolvimento']));
        $this->assertSame('desenvolvimento', Nota::first()->perfil);
        $this->assertSame('010101', Nota::first()->perfilDeServico()['codigo_tributacao_nacional']);
    }

    /**
     * Licenciamento de SaaS sai sozinho a cada cobrança paga. Emitir à mão o
     * que a cobrança já emite é nota em duplicidade, então nem pela tela nem
     * por requisição forjada.
     */
    public function test_o_licenciamento_automatico_nao_sai_pela_tela(): void
    {
        $this->actingAs($this->emissora)
            ->get(route('notas.create'))
            ->assertOk()
            ->assertSee('Desenvolvimento de sistemas')
            ->assertSee('Atendimento nutricional')
            ->assertDontSee('Licenciamento de software');

        $this->actingAs($this->emissora)
            ->post(route('notas.store'), $this->formulario(['perfil' => 'software']))
            ->assertSessionHasErrors('perfil');

        $this->assertSame(0, Nota::count());
    }

    /**
     * Desenvolvimento sai do estabelecimento da empresa, como o software, e
     * não da cidade do cliente.
     */
    public function test_desenvolvimento_sugere_o_municipio_do_prestador(): void
    {
        $this->assertSame('prestador', Perfil::daEmpresa(Empresa::PRINCIPAL, 'desenvolvimento')->local_prestacao_padrao);
        $this->assertSame('tomador', Perfil::daEmpresa(Empresa::PRINCIPAL, 'nutricao')->local_prestacao_padrao);
    }

    /**
     * Perfil inventado é recusado. Sem isso, o navegador escolheria a
     * tributação da nota.
     */
    public function test_perfil_desconhecido_e_recusado(): void
    {
        $this->actingAs($this->emissora)
            ->post(route('notas.store'), $this->formulario(['perfil' => 'imposto-zero']))
            ->assertSessionHasErrors('perfil');

        $this->assertSame(0, Nota::count());
    }

    public function test_sem_tipo_de_servico_a_nota_nao_sai(): void
    {
        $this->actingAs($this->emissora)
            ->post(route('notas.store'), $this->formulario(['perfil' => '']))
            ->assertSessionHasErrors('perfil');
    }

    /**
     * O código do serviço acompanha o tipo até dentro do corpo mandado ao
     * emissor, que é onde ele vira nota de verdade.
     */
    public function test_o_codigo_no_payload_acompanha_o_tipo_escolhido(): void
    {
        $this->actingAs($this->emissora)->post(route('notas.store'), $this->formulario(['perfil' => 'desenvolvimento']));

        $servico = (new PayloadDaNota)->montar(Nota::first())['servico'];

        $this->assertSame('010101', $servico['codigo']);
        // Não existe campo para o item da LC 116 (tipo "1.01") no contrato da
        // Notaas: só o cTribNac de 6 dígitos acima. Ver PayloadDaNotaTest.
        $this->assertArrayNotHasKey('itemListaServico', $servico);
        // Confirmado contra nota real da IJR Media Holdings (RPS 181, 06/07/2026).
        $this->assertSame('115022000', $servico['nbs']);
    }

    /**
     * O campo que existe porque local da prestação e município de incidência
     * do ISS divergem.
     */
    public function test_o_local_do_atendimento_pode_diferir_da_cidade_do_cliente(): void
    {
        $this->actingAs($this->emissora)->post(route('notas.store'), $this->formulario([
            'tomador_cidade' => 'Vitória', 'tomador_ibge' => '3205309',
            'local_prestacao_nome' => 'Santa Maria de Jetibá', 'local_prestacao_ibge' => '3204559',
        ]));

        $nota = Nota::first();

        $this->assertSame('3204559', $nota->local_prestacao_ibge);
        $this->assertSame('3205309', $nota->tomador_ibge);
    }

    public function test_valor_zerado_e_recusado(): void
    {
        $this->actingAs($this->emissora)
            ->post(route('notas.store'), $this->formulario(['valor' => '0']))
            ->assertSessionHasErrors('valor');

        $this->assertSame(0, Nota::count());
    }

    /** "CONJ 107" estava na nota do portal e faltava na da plataforma. */
    public function test_o_complemento_do_endereco_vai_para_a_nota(): void
    {
        $this->actingAs($this->emissora)
            ->post(route('notas.store'), $this->formulario(['tomador_complemento' => 'CONJ 107']))
            ->assertSessionHasNoErrors();

        $nota = Nota::first();
        $this->assertSame('CONJ 107', $nota->tomador_complemento);
        $this->assertSame('CONJ 107', (new PayloadDaNota)->montar($nota)['tomador']['endereco']['complemento']);
    }

    /** O valor chega da tela com a máscara de reais. */
    public function test_valor_com_mascara_de_reais_vira_numero(): void
    {
        $this->actingAs($this->emissora)
            ->post(route('notas.store'), $this->formulario(['valor' => 'R$ 12.345,67']))
            ->assertSessionHasNoErrors();

        $this->assertSame('12345.67', Nota::first()->valor);
    }

    public function test_valor_zerado_com_mascara_tambem_e_recusado(): void
    {
        $this->actingAs($this->emissora)
            ->post(route('notas.store'), $this->formulario(['valor' => '0,00']))
            ->assertSessionHasErrors('valor');
    }

    /** Acima do teto da coluna era erro de banco, e a tela caía no erro 500. */
    public function test_valor_acima_do_teto_da_coluna_e_recusado(): void
    {
        $this->actingAs($this->emissora)
            ->post(route('notas.store'), $this->formulario(['valor' => '100.000.000,00']))
            ->assertSessionHasErrors('valor');

        $this->assertSame(0, Nota::count());
    }

    /** Documento inválido derruba a emissão lá na frente, na prefeitura. */
    public function test_documento_invalido_e_recusado(): void
    {
        $this->actingAs($this->emissora)
            ->post(route('notas.store'), $this->formulario(['tomador_documento' => '11222333000100']))
            ->assertSessionHasErrors('tomador_documento');
    }

    public function test_cidade_e_uf_sao_obrigatorias_porque_o_emissor_exige(): void
    {
        $this->actingAs($this->emissora)
            ->post(route('notas.store'), $this->formulario(['tomador_cidade' => '', 'tomador_uf' => '']))
            ->assertSessionHasErrors(['tomador_cidade', 'tomador_uf']);
    }

    /**
     * O clique duplo em "Emitir nota" mandava o formulário duas vezes e saíam
     * duas notas para o mesmo cliente. O segundo envio do mesmo formulário
     * devolve a nota do primeiro, sem passar pelo emissor.
     */
    public function test_o_mesmo_formulario_enviado_duas_vezes_emite_uma_nota(): void
    {
        $formulario = $this->formulario(['envio' => (string) Str::uuid()]);

        $this->actingAs($this->emissora)->post(route('notas.store'), $formulario)
            ->assertSessionHas('sucesso', fn ($m) => str_starts_with($m, 'Nota enviada'));
        $this->actingAs($this->emissora)->post(route('notas.store'), $formulario)
            ->assertRedirect(route('notas.index'))
            ->assertSessionHas('sucesso', fn ($m) => str_contains($m, 'já tinha sido enviada'));

        $this->assertSame(1, Nota::count());
        $this->assertCount(1, EmissorFalso::chavesEnviadas());
        $this->assertSame('tela-'.$formulario['envio'], Nota::first()->referencia_externa);
    }

    /** Cada formulário aberto é um envio: emitir de novo pela tela continua possível. */
    public function test_formularios_diferentes_emitem_notas_diferentes(): void
    {
        $this->actingAs($this->emissora)->post(route('notas.store'), $this->formulario(['envio' => (string) Str::uuid()]));
        $this->actingAs($this->emissora)->post(route('notas.store'), $this->formulario(['envio' => (string) Str::uuid()]));

        $this->assertSame(2, Nota::count());
    }

    /** Uma tela aberta antes do deploy chega sem o campo, e emite como antes. */
    public function test_formulario_sem_identificador_ainda_emite(): void
    {
        $this->actingAs($this->emissora)->post(route('notas.store'), $this->formulario())
            ->assertSessionHasNoErrors();

        $this->assertNull(Nota::first()->referencia_externa);
    }

    public function test_identificador_que_nao_e_uuid_e_recusado(): void
    {
        $this->actingAs($this->emissora)
            ->post(route('notas.store'), $this->formulario(['envio' => 'qualquer-coisa']))
            ->assertSessionHasErrors('envio');

        $this->assertSame(0, Nota::count());
    }

    public function test_a_tela_traz_um_identificador_por_formulario(): void
    {
        $primeira = $this->actingAs($this->emissora)->get(route('notas.create'))->assertOk()->getContent();
        $segunda = $this->actingAs($this->emissora)->get(route('notas.create'))->getContent();

        preg_match('/name="envio" value="([^"]+)"/', $primeira, $a);
        preg_match('/name="envio" value="([^"]+)"/', $segunda, $b);

        $this->assertTrue(Str::isUuid($a[1] ?? ''));
        $this->assertNotSame($a[1], $b[1] ?? null);
    }

    public function test_a_tela_abre_com_a_descricao_padrao_do_perfil(): void
    {
        $this->actingAs($this->emissora)
            ->get(route('notas.create'))
            ->assertOk()
            ->assertSee('Atendimentos nutricionais');
    }

    /** Conveniência, não dependência: serviço fora do ar não trava a tela. */
    public function test_busca_de_cep_fora_do_ar_devolve_204(): void
    {
        Http::fake(['*viacep*' => Http::response([], 500)]);

        $this->actingAs($this->emissora)
            ->get(route('consultas.cep', ['cep' => '29055450']))
            ->assertNoContent();
    }

    public function test_busca_de_cep_traz_o_codigo_ibge(): void
    {
        Http::fake(['*viacep*' => Http::response([
            'logradouro' => 'Rua Exemplo', 'bairro' => 'Praia do Canto',
            'localidade' => 'Vitória', 'uf' => 'ES', 'ibge' => '3205309',
        ], 200)]);

        $this->actingAs($this->emissora)
            ->get(route('consultas.cep', ['cep' => '29055450']))
            ->assertOk()
            ->assertJson(['cidade' => 'Vitória', 'ibge' => '3205309']);
    }

    public function test_busca_de_cnpj_traz_razao_social(): void
    {
        Http::fake(['*brasilapi*' => Http::response([
            'razao_social' => 'CLINICA EXEMPLO LTDA', 'municipio' => 'VITORIA', 'uf' => 'ES',
        ], 200)]);

        $this->actingAs($this->emissora)
            ->get(route('consultas.cnpj', ['cnpj' => '11222333000181']))
            ->assertOk()
            ->assertJson(['nome' => 'CLINICA EXEMPLO LTDA']);
    }

    /** O BrasilAPI recusa com 429 com frequência; a mesma base vem da reserva. */
    public function test_busca_de_cnpj_usa_a_reserva_quando_o_brasilapi_recusa(): void
    {
        Http::fake([
            '*brasilapi*' => Http::response(['message' => 'Too Many Requests'], 429),
            '*minhareceita*' => Http::response([
                'razao_social' => 'CLINICA EXEMPLO LTDA',
                'email' => 'Financeiro@Exemplo.test',
                'descricao_tipo_de_logradouro' => 'AVENIDA',
                'logradouro' => 'NOSSA SENHORA DA PENHA',
                'numero' => '1000',
                'complemento' => 'CONJ 107',
                'bairro' => 'PRAIA DO CANTO',
                'municipio' => 'VITORIA',
                'uf' => 'ES',
                'cep' => '29055-450',
                'codigo_municipio_ibge' => 3205309,
                'descricao_situacao_cadastral' => 'ATIVA',
            ], 200),
        ]);

        $this->actingAs($this->emissora)
            ->get(route('consultas.cnpj', ['cnpj' => '11222333000181']))
            ->assertOk()
            ->assertJson([
                'nome' => 'CLINICA EXEMPLO LTDA',
                'email' => 'financeiro@exemplo.test',
                'logradouro' => 'AVENIDA NOSSA SENHORA DA PENHA',
                'numero' => '1000',
                'complemento' => 'CONJ 107',
                'cep' => '29055450',
                'ibge' => '3205309',
                'situacao' => 'ATIVA',
            ]);
    }

    public function test_logradouro_que_ja_traz_o_tipo_nao_o_repete(): void
    {
        Http::fake(['*brasilapi*' => Http::response([
            'razao_social' => 'CLINICA EXEMPLO LTDA',
            'descricao_tipo_de_logradouro' => 'RUA',
            'logradouro' => 'RUA JOAO DA SILVA ABREU',
        ], 200)]);

        $this->actingAs($this->emissora)
            ->get(route('consultas.cnpj', ['cnpj' => '11222333000181']))
            ->assertJson(['logradouro' => 'RUA JOAO DA SILVA ABREU']);
    }

    /**
     * Falha não fica guardada: com os dois fora do ar, a próxima tentativa
     * consulta de novo, em vez de responder "não achei" o dia inteiro.
     */
    public function test_busca_de_cnpj_sem_resposta_responde_vazio_e_tenta_de_novo_depois(): void
    {
        Http::fakeSequence('*brasilapi*')
            ->push(['message' => 'Too Many Requests'], 429)
            ->push(['razao_social' => 'CLINICA EXEMPLO LTDA'], 200);
        Http::fake(['*minhareceita*' => Http::response(['message' => 'fora do ar'], 503)]);

        $this->actingAs($this->emissora)
            ->get(route('consultas.cnpj', ['cnpj' => '11222333000181']))
            ->assertNoContent();

        $this->actingAs($this->emissora)
            ->get(route('consultas.cnpj', ['cnpj' => '11222333000181']))
            ->assertOk()
            ->assertJson(['nome' => 'CLINICA EXEMPLO LTDA']);
    }

    /** O cliente recorrente não gasta a cota do serviço a cada nota. */
    public function test_busca_de_cnpj_fica_guardada_por_um_dia(): void
    {
        Http::fake(['*brasilapi*' => Http::response(['razao_social' => 'CLINICA EXEMPLO LTDA'], 200)]);

        foreach ([1, 2] as $vez) {
            $this->actingAs($this->emissora)
                ->get(route('consultas.cnpj', ['cnpj' => '11222333000181']))
                ->assertJson(['nome' => 'CLINICA EXEMPLO LTDA']);
        }

        Http::assertSentCount(1);
    }

    // ------------------------------------------------- escolha do emissor

    private const CERTIFICADO = '/caminho/do/certificado-a1.pfx';

    /** Sem endereço do tomador, como chega a nota de pessoa sem CEP. */
    private const SEM_ENDERECO = ['tomador_cep' => '', 'tomador_logradouro' => '', 'tomador_bairro' => '', 'tomador_ibge' => ''];

    /**
     * Só o admin escolhe por onde a nota sai, e só quando há o que escolher:
     * sem o certificado A1, o Portal Nacional não emite.
     */
    public function test_o_admin_escolhe_o_emissor_quando_o_portal_esta_disponivel(): void
    {
        $admin = User::factory()->create(['papel' => 'admin']);

        config(['fiscal.nacional.certificado' => null]);
        $this->actingAs($admin)->get(route('notas.create'))
            ->assertOk()
            ->assertDontSee('data-escolha-do-emissor', false);

        config(['fiscal.nacional.certificado' => self::CERTIFICADO]);
        $this->actingAs($admin)->get(route('notas.create'))
            ->assertSee('data-escolha-do-emissor', false)
            ->assertSee('Portal Nacional')
            ->assertViewHas('emissorPadrao', 'notaas');

        $this->actingAs($this->emissora)->get(route('notas.create'))
            ->assertDontSee('data-escolha-do-emissor', false);
    }

    /**
     * A cópia sugere o padrão de hoje, e não o gateway da original: a nota
     * mensal que saiu pela Notaas voltaria para ela todo mês.
     */
    public function test_copiar_sugere_o_emissor_padrao_e_nao_o_da_original(): void
    {
        config(['fiscal.nacional.certificado' => self::CERTIFICADO, 'fiscal.emissor' => 'nacional']);
        $nota = Nota::factory()->emitida()->create(['emissor' => 'notaas']);

        $this->actingAs(User::factory()->create(['papel' => 'admin']))
            ->get(route('notas.create', ['repetir' => $nota->id]))
            ->assertViewHas('emissorPadrao', 'nacional');
    }

    /** O falso vence a escolha também: teste que emite nota de verdade é problema fiscal. */
    public function test_a_escolha_do_portal_nao_escapa_do_emissor_falso(): void
    {
        Http::preventStrayRequests();
        config(['fiscal.nacional.certificado' => self::CERTIFICADO]);

        $this->actingAs(User::factory()->create(['papel' => 'admin']))
            ->post(route('notas.store'), $this->formulario(['emissor' => 'nacional']))
            ->assertSessionHasNoErrors();

        $this->assertSame('fake', Nota::sole()->emissor);
    }

    public function test_emissor_indisponivel_e_recusado(): void
    {
        config(['fiscal.nacional.certificado' => null]);

        $this->actingAs(User::factory()->create(['papel' => 'admin']))
            ->post(route('notas.store'), $this->formulario(['emissor' => 'nacional']))
            ->assertSessionHasErrors('emissor');

        $this->assertSame(0, Nota::count());
    }

    /**
     * Da emissora o campo é ignorado, e com ele a exigência de endereço do
     * portal: a nota segue o FISCAL_EMISSOR.
     */
    public function test_a_emissora_nao_escolhe_o_emissor(): void
    {
        config(['fiscal.nacional.certificado' => self::CERTIFICADO]);

        $this->actingAs($this->emissora)
            ->post(route('notas.store'), $this->formulario(['emissor' => 'nacional', 'perfil' => 'desenvolvimento'] + self::SEM_ENDERECO))
            ->assertSessionHasNoErrors();
    }

    /** A nutrição incide no prestador: pelo portal, dispensa o endereço do tomador. */
    public function test_a_nutricao_pelo_portal_dispensa_o_endereco(): void
    {
        config(['fiscal.nacional.certificado' => self::CERTIFICADO]);

        $this->actingAs(User::factory()->create(['papel' => 'admin']))
            ->post(route('notas.store'), $this->formulario(['emissor' => 'nacional'] + self::SEM_ENDERECO))
            ->assertSessionHasNoErrors();
    }
}

<?php

namespace Tests\Feature;

use App\Models\Aplicacao;
use App\Models\CertificadoA1;
use App\Models\Empresa;
use App\Models\Nota;
use App\Models\Perfil;
use App\Models\User;
use App\Services\Emissor\EmissorFalso;
use App\Services\Emissor\Nacional\DocumentosDaNota;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as Rota;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Multiempresa, decisão 9: o isolamento não depende de lembrar.
 *
 * Duas empresas: a HelpFlux (nº 1, marcador "Ipeazul" nos dados dela) e a
 * Quintavale. Nada da Quintavale pode aparecer para quem é da HelpFlux, nem
 * ser alcançado por ele, pela tela ou pela API; e o contrário.
 *
 * O teste das rotas percorre todas as que exigem login, e não uma lista
 * escrita à mão: rota nova entra sozinha. Rota com parâmetro que ele não
 * conhece falha até alguém dizer aqui com que registro da outra empresa ela
 * é testada.
 */
class IsolamentoEntreEmpresasTest extends TestCase
{
    use RefreshDatabase;

    private const CHAVE_DA_QUINTAVALE = 'chave-da-quintavale';

    private Empresa $quintavale;

    private User $masterDaHelpflux;

    private User $masterDaQuintavale;

    private User $emissoraDaQuintavale;

    private Nota $notaDaQuintavale;

    private Nota $recusadaDaQuintavale;

    private Nota $notaDaHelpflux;

    private Perfil $perfilDaQuintavale;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->quintavale = Empresa::factory()->create(['nome' => 'Quintavale', 'razao_social' => 'QUINTAVALE SERVICOS LTDA']);
        $q = ['empresa_id' => $this->quintavale->id];
        // Os perfis levam o nome no rótulo: a varredura das rotas pega o
        // perfil de uma empresa aparecendo na tela da outra.
        $this->perfilDaQuintavale = Perfil::factory()->create($q + ['rotulo' => 'Software Quintavale']);
        Perfil::factory()->create($q + [
            'chave' => 'nutricao', 'rotulo' => 'Nutrição Quintavale',
            'local_prestacao_padrao' => 'tomador', 'exige_endereco_do_tomador' => false,
        ]);

        $this->masterDaHelpflux = User::factory()->create(['papel' => 'admin', 'name' => 'Master Ipeazul']);
        $this->notaDaHelpflux = Nota::factory()->emitida()->create([
            'tomador_nome' => 'Cliente Ipeazul', 'id_no_emissor' => 'ipeazul-1', 'valor' => 111.11,
            'origem' => 'hotelemdia', 'referencia_externa' => 'fatura-ipeazul',
        ]);
        Aplicacao::factory()->create(['nome' => 'App Ipeazul']);

        $this->masterDaQuintavale = User::factory()->create($q + ['papel' => 'admin', 'name' => 'Master Quintavale', 'email' => 'master@quintavale.test']);
        $this->emissoraDaQuintavale = User::factory()->create($q + ['papel' => 'emissor', 'name' => 'Emissora Quintavale', 'email' => 'emissora@quintavale.test']);
        $this->notaDaQuintavale = Nota::factory()->emitida()->create($q + [
            'tomador_nome' => 'Cliente Quintavale', 'id_no_emissor' => 'quintavale-1', 'valor' => 222.22,
            'criada_por' => $this->emissoraDaQuintavale->id,
        ]);
        $this->recusadaDaQuintavale = Nota::factory()->create($q + [
            'tomador_nome' => 'Recusada Quintavale', 'status' => 'erro', 'erro' => 'E0657',
            'origem' => 'hotelemdia', 'referencia_externa' => 'fatura-quintavale',
        ]);
        Aplicacao::factory()->comChave(self::CHAVE_DA_QUINTAVALE)->create($q + ['nome' => 'App Quintavale']);
        CertificadoA1::create($q + [
            'titular' => 'QUINTAVALE SERVICOS LTDA:11444777000161', 'cnpj' => '11444777000161',
            'impressao_digital' => str_repeat('a', 64), 'valido_ate' => now()->addYear(), 'substituido_em' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        EmissorFalso::esquecer();
        parent::tearDown();
    }

    public function test_nenhuma_rota_da_tela_mostra_ou_alcanca_o_que_e_da_outra_empresa(): void
    {
        $percorridas = 0;

        foreach (Route::getRoutes() as $rota) {
            if (! in_array('auth', $rota->gatherMiddleware(), true)) {
                continue;
            }

            $metodo = collect($rota->methods())->reject(fn ($m) => $m === 'HEAD')->first();
            $parametros = $rota->parameterNames();

            if (array_intersect($parametros, ['cep', 'cnpj', 'id']) !== []) {
                // CEP e CNPJ consultam serviço de fora, sem dado de empresa
                // nenhuma; a verificação de e-mail confere o usuário logado,
                // não o id do link.
                continue;
            }

            if ($parametros === [] && $metodo !== 'GET') {
                // Criar, sair, trocar senha: mexem só no que é de quem pede.
                continue;
            }

            $percorridas++;
            $resposta = $this->comoMasterDaHelpflux()->call($metodo, $this->endereco($rota));

            if (str_starts_with((string) $rota->getName(), 'plataforma.')) {
                // A aba Empresas mostra as outras empresas de propósito, e
                // por isso fica fechada para quem não é da plataforma, mesmo
                // master. O que ela mostra a quem é, confere o teste abaixo.
                $this->assertSame(403, $resposta->status(), "{$metodo} {$rota->uri()} abriu para quem não é da plataforma.");
            } elseif ($parametros === []) {
                $this->assertNotSame(500, $resposta->status(), "{$metodo} {$rota->uri()}");
                $this->assertStringNotContainsString('Quintavale', $resposta->getContent(), "{$metodo} {$rota->uri()} mostrou dado da outra empresa.");
            } else {
                $this->assertSame(404, $resposta->status(), "{$metodo} {$rota->uri()} alcançou registro da outra empresa.");
            }
        }

        $this->assertGreaterThan(15, $percorridas);
        $this->assertSame('emitida', $this->notaDaQuintavale->refresh()->status);
        $this->assertSame('fatura-quintavale', $this->recusadaDaQuintavale->refresh()->referencia_externa);
        $this->assertNull($this->emissoraDaQuintavale->refresh()->desativado_em);
        $this->assertTrue($this->emissoraDaQuintavale->temDoisFatores());
    }

    /**
     * A plataforma vê a Quintavale (empresa, perfis, usuários), mas não as
     * notas dela (11/12/2026): nem nas telas da aba Empresas, nem na lista e
     * no painel, que para quem é da plataforma continuam os da HelpFlux.
     */
    public function test_a_plataforma_ve_a_empresa_mas_nao_as_notas_dela(): void
    {
        $plataforma = User::factory()->create(['papel' => 'admin', 'name' => 'Equipe Ipeazul', 'email' => 'equipe@ipeazul.test', 'plataforma' => true]);
        $comoPlataforma = $this->actingAs($plataforma)->withSession(['auth.password_confirmed_at' => now()->unix()]);
        $percorridas = 0;

        foreach (Route::getRoutes() as $rota) {
            if (! str_starts_with((string) $rota->getName(), 'plataforma.') || ! in_array('GET', $rota->methods(), true)) {
                continue;
            }

            $percorridas++;
            $resposta = $comoPlataforma->get($this->endereco($rota));
            // O primeiro master de quem já tem master volta para a empresa.
            $this->assertContains($resposta->status(), [200, 302], $rota->uri());
            $conteudo = $resposta->getContent();

            foreach (['Cliente Quintavale', 'Recusada Quintavale', 'fatura-quintavale', '222,22', 'quintavale-1'] as $daNota) {
                $this->assertStringNotContainsString($daNota, $conteudo, "{$rota->uri()} mostrou nota da Quintavale.");
            }
        }

        $this->assertGreaterThanOrEqual(6, $percorridas);
        $comoPlataforma->get(route('plataforma.empresas.show', $this->quintavale))->assertSee('Software Quintavale')->assertSee('Emissora Quintavale');
        $comoPlataforma->get(route('notas.index', ['situacao' => 'todas']))->assertSee('Cliente Ipeazul')->assertDontSee('Quintavale');
        $this->assertSame(11111, $comoPlataforma->get(route('painel'))->viewData('r')['emitido']);
    }

    /** O mesmo, do outro lado: o master da Quintavale vê só as notas dela. */
    public function test_a_lista_e_o_painel_de_cada_empresa_so_tem_as_notas_dela(): void
    {
        $this->actingAs($this->masterDaQuintavale)->get(route('notas.index', ['situacao' => 'todas']))
            ->assertOk()->assertSee('Cliente Quintavale')->assertSee('Recusada Quintavale')->assertDontSee('Ipeazul');

        $this->assertSame(22222, $this->actingAs($this->masterDaQuintavale)->get(route('painel'))->viewData('r')['emitido']);
        $this->assertSame(11111, $this->actingAs($this->masterDaHelpflux)->get(route('painel'))->viewData('r')['emitido']);
    }

    public function test_a_aba_usuarios_e_a_do_certificado_sao_da_empresa(): void
    {
        $this->comoMasterDaHelpflux()->get(route('usuarios.index'))->assertSee('Master Ipeazul')->assertDontSee('Quintavale');
        $this->comoMasterDaHelpflux()->get(route('certificado.index'))->assertDontSee('QUINTAVALE');

        $this->actingAs($this->masterDaQuintavale)->withSession(['auth.password_confirmed_at' => now()->unix()])
            ->get(route('usuarios.index'))->assertSee('Emissora Quintavale')->assertDontSee('Ipeazul');
    }

    /**
     * Os clientes já atendidos saem das notas, e por isso só das da empresa.
     * É um POST sem parâmetro, que a varredura das rotas não percorre.
     */
    public function test_a_busca_de_clientes_so_acha_os_da_empresa(): void
    {
        Nota::factory()->emitida()->create(['tomador_nome' => 'Cliente Manual Ipeazul', 'id_no_emissor' => 'ipeazul-2']);

        foreach (['', 'Cliente', '11222333000181'] as $busca) {
            $this->assertSame(
                ['Cliente Manual Ipeazul'],
                $this->actingAs($this->masterDaHelpflux)->postJson(route('consultas.clientes'), ['busca' => $busca])->assertOk()->json('*.nome'),
            );
            $this->assertSame(
                ['Cliente Quintavale'],
                $this->actingAs($this->masterDaQuintavale)->postJson(route('consultas.clientes'), ['busca' => $busca])->assertOk()->json('*.nome'),
            );
        }
    }

    /** A nota nasce na empresa de quem emite, pela tela. */
    public function test_a_nota_da_tela_nasce_na_empresa_de_quem_emite(): void
    {
        $this->actingAs($this->emissoraDaQuintavale)->post(route('notas.store'), Nota::factory()->raw([
            'tomador_documento' => '11222333000181', 'envio' => 'b6f0f5d2-6a4c-4f0e-9a43-1b2c3d4e5f60',
        ]))->assertRedirect();

        $nota = Nota::withoutGlobalScope('empresa')->latest('id')->first();
        $this->assertSame($this->quintavale->id, $nota->empresa_id);
        $this->assertSame($this->emissoraDaQuintavale->id, $nota->criada_por);
    }

    public function test_a_api_so_alcanca_as_notas_da_empresa_da_aplicacao(): void
    {
        $api = $this->withHeaders(['x-api-key' => self::CHAVE_DA_QUINTAVALE]);

        $api->getJson('/api/notas/fatura-ipeazul')->assertNotFound();
        $api->getJson('/api/notas/fatura-quintavale')->assertOk();
        $this->assertStringNotContainsString('Ipeazul', $api->getJson('/api/notas')->assertOk()->getContent());
    }

    /**
     * A idempotência é por empresa (decisão 11): a mesma referência de outra
     * empresa é outra nota, e nunca devolve a da HelpFlux.
     */
    public function test_a_mesma_referencia_noutra_empresa_e_outra_nota(): void
    {
        $this->withHeaders(['x-api-key' => self::CHAVE_DA_QUINTAVALE])->postJson('/api/notas', [
            'referencia' => 'fatura-ipeazul',
            'tomador' => [
                'tipo' => 'pj', 'documento' => '11.222.333/0001-81', 'nome' => 'Hotel Quintavale',
                'endereco' => ['logradouro' => 'Rua A', 'numero' => '1', 'bairro' => 'Centro', 'cidade' => 'Vitória', 'uf' => 'ES', 'cep' => '29055-450'],
            ],
            'valor' => 50,
        ])->assertCreated();

        $nova = Nota::withoutGlobalScope('empresa')->where('empresa_id', $this->quintavale->id)
            ->where('referencia_externa', 'fatura-ipeazul')->sole();
        $this->assertNotSame($this->notaDaHelpflux->id, $nova->id);
        $this->assertSame('Cliente Ipeazul', $this->notaDaHelpflux->refresh()->tomador_nome);
        // O local da prestação padrão é o município da empresa da aplicação.
        $this->assertSame($this->quintavale->codigo_municipio, $nova->local_prestacao_ibge);
    }

    /** O link assinado do DANFSe vale para quem o recebeu, logado noutra empresa ou não. */
    public function test_o_link_assinado_vale_mesmo_para_quem_esta_logado_noutra_empresa(): void
    {
        DocumentosDaNota::guardar($this->notaDaQuintavale, 'pdf', '%PDF-1.4 teste');
        $link = URL::signedRoute('notas.documento', [$this->notaDaQuintavale->id, 'pdf']);

        $this->get($link)->assertOk();
        $this->actingAs($this->masterDaHelpflux)->get($link)->assertOk();
    }

    /** A reconciliação não tem empresa atual: trabalha nota a nota, de todas. */
    public function test_a_reconciliacao_alcanca_as_notas_de_todas_as_empresas(): void
    {
        $processando = fn (array $atributos) => Nota::factory()->create($atributos + [
            'status' => 'processando', 'emissor' => 'fake', 'created_at' => now()->subHour(),
        ]);
        $daHelpflux = $processando(['id_no_emissor' => 'r-1']);
        $daQuintavale = $processando(['id_no_emissor' => 'r-2', 'empresa_id' => $this->quintavale->id]);
        EmissorFalso::responderConsultaCom(['status' => 'emitida', 'numero' => '9', 'chave_acesso' => '9']);

        $this->artisan('notas:reconciliar')->assertSuccessful();

        $this->assertSame('emitida', $daHelpflux->refresh()->status);
        $this->assertSame('emitida', $daQuintavale->refresh()->status);
    }

    /** O registro sem empresa não nasce, e de dentro de uma empresa não se cria para outra. */
    public function test_ninguem_cria_registro_sem_empresa_ou_para_outra_empresa(): void
    {
        try {
            Nota::create(Nota::factory()->raw(['empresa_id' => null]));
            $this->fail('A nota sem empresa nasceu.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('sem empresa', $e->getMessage());
        }

        $this->actingAs($this->masterDaHelpflux);
        $this->expectException(\LogicException::class);
        Nota::factory()->create(['empresa_id' => $this->quintavale->id]);
    }

    private function comoMasterDaHelpflux(): static
    {
        return $this->actingAs($this->masterDaHelpflux)->withSession(['auth.password_confirmed_at' => now()->unix()]);
    }

    /** O endereço da rota com os registros da Quintavale nos parâmetros. */
    private function endereco(Rota $rota): string
    {
        $registros = [
            'nota' => $this->recusadaDaQuintavale->id,
            'usuario' => $this->emissoraDaQuintavale->id,
            'empresa' => $this->quintavale->id,
            'perfil' => $this->perfilDaQuintavale->id,
        ];

        $desconhecidos = array_diff($rota->parameterNames(), array_keys($registros));
        if ($desconhecidos !== []) {
            $this->fail("Rota {$rota->uri()} com parâmetro sem registro da outra empresa: ".implode(', ', $desconhecidos).'. Diga aqui com qual ela é testada.');
        }

        return route($rota->getName(), array_intersect_key($registros, array_flip($rota->parameterNames())));
    }
}

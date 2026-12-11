<?php

namespace Tests\Feature;

use App\Models\CertificadoA1;
use App\Models\Empresa;
use App\Models\Nota;
use App\Models\Perfil;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\EntraComDoisFatores;
use Tests\Concerns\FalaComPortalNacionalDeTeste;
use Tests\TestCase;

/**
 * A aba Empresas, da plataforma (multiempresa, decisões 4, 5, 7, 10 e 12):
 * quem entra, o cadastro da empresa com o convênio conferido no ADN, os
 * perfis com o cTribNac conferido nos serviços do município, e o primeiro
 * master. Que ela não vê as notas dos clientes, confere o
 * IsolamentoEntreEmpresasTest.
 */
class PlataformaTest extends TestCase
{
    use EntraComDoisFatores, FalaComPortalNacionalDeTeste, RefreshDatabase;

    private const SEM_EMISSOR = 'O município aderiu ao Ambiente Nacional, mas não ao emissor nacional. A primeira versão só atende município com as duas adesões, como Santa Maria de Jetibá.';

    private User $plataforma;

    private Empresa $quintavale;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ligarAdnDeTeste();

        $this->plataforma = User::factory()->create(['papel' => 'admin', 'plataforma' => true]);
        $this->quintavale = Empresa::factory()->create(['nome' => 'Quintavale', 'razao_social' => 'QUINTAVALE SERVICOS LTDA']);
    }

    public function test_so_quem_e_da_plataforma_e_da_helpflux_entra(): void
    {
        $masterSemPlataforma = User::factory()->create(['papel' => 'admin']);
        $emissoraDaPlataforma = User::factory()->create(['papel' => 'emissor', 'plataforma' => true]);
        $deOutraEmpresa = User::factory()->create(['empresa_id' => $this->quintavale->id, 'papel' => 'admin', 'plataforma' => true]);

        $this->comSenhaConfirmada($masterSemPlataforma)->get(route('plataforma.empresas.index'))->assertForbidden();
        $this->comSenhaConfirmada($deOutraEmpresa)->get(route('plataforma.empresas.index'))->assertForbidden();
        // A aba alcança a HelpFlux também: com a marca, o emissor passaria a
        // mexer no que o papel dele não alcança.
        $this->comSenhaConfirmada($emissoraDaPlataforma)->get(route('plataforma.empresas.index'))->assertForbidden();
        $this->comSenhaConfirmada($this->plataforma)->get(route('plataforma.empresas.index'))->assertOk()->assertSee('Quintavale');

        $this->actingAs($this->plataforma)->get(route('painel'))->assertSee(route('plataforma.empresas.index'));
        $this->actingAs($masterSemPlataforma)->get(route('painel'))->assertDontSee(route('plataforma.empresas.index'));
    }

    public function test_a_aba_pede_a_senha_confirmada(): void
    {
        $this->actingAs($this->plataforma)->get(route('plataforma.empresas.index'))->assertRedirect(route('password.confirm'));
    }

    public function test_cadastra_a_empresa_com_o_convenio_conferido(): void
    {
        Http::fake([self::ADN_DE_TESTE.'/3204559/convenio' => Http::response($this->convenioDoMunicipio())]);

        $resposta = $this->comSenhaConfirmada($this->plataforma)->post(route('plataforma.empresas.store'), $this->empresaNova());

        $empresa = Empresa::where('cnpj', '11222333000181')->sole();
        $resposta->assertRedirect(route('plataforma.empresas.show', $empresa));
        $this->assertSame('Ipeazul', $empresa->nome);
        $this->assertSame('00042', $empresa->serie_dps);
        $this->assertSame('3204559', $empresa->codigo_municipio);
        // A situação no Simples não se escolhe na primeira versão.
        $this->assertSame([3, 1, 0], [$empresa->op_simp_nac, $empresa->reg_ap_trib_sn, $empresa->reg_esp_trib]);
        Http::assertSentCount(1);
    }

    /** @return array<string, array{0: \Closure, 1: string}> */
    public static function conveniosQueNaoServem(): array
    {
        return [
            'sem convênio' => [fn ($t) => Http::response(['parametrosConvenio' => null, 'mensagem' => 'Convênio para o município não encontrado.'], 404),
                'O município não tem convênio com o Ambiente Nacional da NFS-e: as notas dele não saem por aqui.'],
            'sem adesão ao ambiente' => [fn ($t) => Http::response($t->convenioDoMunicipio(0, 1)),
                'O município não aderiu ao Ambiente Nacional da NFS-e: as notas dele não saem por aqui.'],
            'sem adesão ao emissor' => [fn ($t) => Http::response($t->convenioDoMunicipio(1, 0)), self::SEM_EMISSOR],
            'ADN fora do ar' => [fn ($t) => Http::response('', 503),
                'Não deu para conferir o convênio do município agora. O ADN não trouxe o convênio do município (HTTP 503).'],
        ];
    }

    #[DataProvider('conveniosQueNaoServem')]
    public function test_municipio_que_nao_serve_nao_cadastra(\Closure $resposta, string $mensagem): void
    {
        Http::fake([self::ADN_DE_TESTE.'/*' => $resposta($this)]);

        $this->comSenhaConfirmada($this->plataforma)->from(route('plataforma.empresas.create'))
            ->post(route('plataforma.empresas.store'), $this->empresaNova())
            ->assertSessionHasErrors(['codigo_municipio' => $mensagem]);

        $this->assertFalse(Empresa::where('cnpj', '11222333000181')->exists());
    }

    public function test_o_cadastro_pede_a_confirmacao_do_simples_e_a_serie_da_faixa(): void
    {
        Http::fake();
        $comoPlataforma = $this->comSenhaConfirmada($this->plataforma)->from(route('plataforma.empresas.create'));

        $comoPlataforma->post(route('plataforma.empresas.store'), $this->empresaNova(['confirma_simples' => null]))->assertSessionHasErrors('confirma_simples');
        $comoPlataforma->post(route('plataforma.empresas.store'), $this->empresaNova(['serie_dps' => '50000']))->assertSessionHasErrors('serie_dps');
        $comoPlataforma->post(route('plataforma.empresas.store'), $this->empresaNova(['serie_dps' => '0']))->assertSessionHasErrors('serie_dps');
        // Letra no meio não some em silêncio: "1a2" não vira a série 12.
        $comoPlataforma->post(route('plataforma.empresas.store'), $this->empresaNova(['serie_dps' => '1a2']))->assertSessionHasErrors(['serie_dps' => 'A série tem só números, até 5 (como 00001).']);
        $comoPlataforma->post(route('plataforma.empresas.store'), $this->empresaNova(['codigo_municipio' => '32-04559']))->assertSessionHasErrors('codigo_municipio');
        $comoPlataforma->post(route('plataforma.empresas.store'), $this->empresaNova(['cnpj' => Empresa::principal()->cnpj]))->assertSessionHasErrors('cnpj');

        Http::assertNothingSent();
    }

    public function test_empresa_que_ja_emitiu_so_troca_nome_e_razao_social(): void
    {
        Nota::factory()->create(['empresa_id' => $this->quintavale->id]);
        Http::fake();

        $this->comSenhaConfirmada($this->plataforma)->put(route('plataforma.empresas.update', $this->quintavale), [
            'cnpj' => '11222333000181', 'nome' => 'Quintavale Nova', 'razao_social' => 'QUINTAVALE NOVA LTDA',
            'codigo_municipio' => '3204559', 'nome_municipio' => 'Santa Maria de Jetibá', 'serie_dps' => '00099',
        ])->assertRedirect(route('plataforma.empresas.show', $this->quintavale));

        $this->quintavale->refresh();
        $this->assertSame(['Quintavale Nova', 'QUINTAVALE NOVA LTDA'], [$this->quintavale->nome, $this->quintavale->razao_social]);
        $this->assertSame(['11444777000161', '3205309', '00001'], [$this->quintavale->cnpj, $this->quintavale->codigo_municipio, $this->quintavale->serie_dps]);
        Http::assertNothingSent();
    }

    public function test_sem_nota_troca_a_serie_mas_com_certificado_nao_troca_o_cnpj(): void
    {
        CertificadoA1::create([
            'empresa_id' => $this->quintavale->id, 'titular' => 'QUINTAVALE:11444777000161', 'cnpj' => '11444777000161',
            'impressao_digital' => str_repeat('b', 64), 'valido_ate' => now()->addYear(),
        ]);
        Http::fake();

        $this->comSenhaConfirmada($this->plataforma)->put(route('plataforma.empresas.update', $this->quintavale), [
            'cnpj' => '11222333000181', 'nome' => 'Quintavale', 'razao_social' => 'QUINTAVALE SERVICOS LTDA',
            'codigo_municipio' => '3205309', 'nome_municipio' => 'Vitória', 'serie_dps' => '7',
        ])->assertRedirect();

        $this->quintavale->refresh();
        $this->assertSame('00007', $this->quintavale->serie_dps);
        $this->assertSame('11444777000161', $this->quintavale->cnpj);
    }

    public function test_trocar_o_municipio_confere_o_convenio_de_novo(): void
    {
        Http::fake([self::ADN_DE_TESTE.'/3204559/convenio' => Http::response($this->convenioDoMunicipio(1, 0))]);

        $this->comSenhaConfirmada($this->plataforma)->put(route('plataforma.empresas.update', $this->quintavale), [
            'cnpj' => '11444777000161', 'nome' => 'Quintavale', 'razao_social' => 'QUINTAVALE SERVICOS LTDA',
            'codigo_municipio' => '3204559', 'nome_municipio' => 'Santa Maria de Jetibá', 'serie_dps' => '1',
        ])->assertSessionHasErrors(['codigo_municipio' => self::SEM_EMISSOR]);

        $this->assertSame('3205309', $this->quintavale->refresh()->codigo_municipio);
    }

    public function test_trocar_o_municipio_confere_os_perfis_que_ja_existem(): void
    {
        Perfil::factory()->create(['empresa_id' => $this->quintavale->id, 'chave' => 'consultoria', 'codigo_tributacao_nacional' => '010701']);
        Http::fake([
            self::ADN_DE_TESTE.'/3204559/convenio' => Http::response($this->convenioDoMunicipio()),
            self::ADN_DE_TESTE.'/3204559/*/servicos' => Http::response($this->servicosDoMunicipio('3204559', ['010101', '010501'])),
        ]);

        $this->comSenhaConfirmada($this->plataforma)->put(route('plataforma.empresas.update', $this->quintavale), [
            'cnpj' => '11444777000161', 'nome' => 'Quintavale', 'razao_social' => 'QUINTAVALE SERVICOS LTDA',
            'codigo_municipio' => '3204559', 'nome_municipio' => 'Santa Maria de Jetibá', 'serie_dps' => '1',
        ])->assertSessionHasErrors(['codigo_municipio' => 'Santa Maria de Jetibá não administra o serviço dos perfis desta empresa (010701). Corrija os perfis antes de trocar o município.']);

        $this->assertSame('3205309', $this->quintavale->refresh()->codigo_municipio);
    }

    public function test_cadastra_o_perfil_na_empresa_com_o_codigo_conferido_no_municipio(): void
    {
        Http::fake([self::ADN_DE_TESTE.'/3205309/*/servicos' => Http::response($this->servicosDoMunicipio('3205309', ['010101', '010701']))]);

        $this->comSenhaConfirmada($this->plataforma)->post(route('plataforma.perfis.store', $this->quintavale), $this->perfilNovo())
            ->assertRedirect(route('plataforma.empresas.show', $this->quintavale));

        $perfil = Perfil::daEmpresa($this->quintavale->id, 'consultoria');
        $this->assertNotNull($perfil);
        $this->assertSame('010701', $perfil->codigo_tributacao_nacional);
        // O NBS digitado sem pontos fica como os da HelpFlux; a vírgula vira ponto.
        $this->assertSame('1.1502.20.00', $perfil->nbs);
        $this->assertSame('2.01', $perfil->aliquota);
        $this->assertFalse($perfil->temIbsCbs());
        $this->assertTrue($perfil->manual);
        $this->assertFalse($perfil->exige_endereco_do_tomador);
        // A HelpFlux não ganhou perfil nenhum.
        $this->assertNull(Perfil::daEmpresa(Empresa::PRINCIPAL, 'consultoria'));
    }

    public function test_codigo_que_o_municipio_nao_administra_nao_entra(): void
    {
        Http::fake([self::ADN_DE_TESTE.'/*' => Http::response($this->servicosDoMunicipio('3205309', ['010101']))]);

        $this->comSenhaConfirmada($this->plataforma)->post(route('plataforma.perfis.store', $this->quintavale), $this->perfilNovo())
            ->assertSessionHasErrors(['codigo_tributacao_nacional' => 'Vitória não tem o serviço 010701 entre os que administra hoje. Confira o código na nota real.']);

        $this->assertNull(Perfil::daEmpresa($this->quintavale->id, 'consultoria'));
    }

    public function test_a_tupla_ibs_cbs_vai_inteira_e_a_procedencia_e_obrigatoria(): void
    {
        Http::fake();
        $comoPlataforma = $this->comSenhaConfirmada($this->plataforma);

        $comoPlataforma->post(route('plataforma.perfis.store', $this->quintavale), $this->perfilNovo(['ibscbs_cst' => '000']))
            ->assertSessionHasErrors(['ibscbs_classificacao_tributaria', 'ibscbs_indicador_operacao']);
        $comoPlataforma->post(route('plataforma.perfis.store', $this->quintavale), $this->perfilNovo(['procedencia' => '']))
            ->assertSessionHasErrors('procedencia');
        $comoPlataforma->post(route('plataforma.perfis.store', $this->quintavale), $this->perfilNovo(['chave' => 'Com Espaço']))
            ->assertSessionHasErrors('chave');

        Http::assertNothingSent();
        $this->assertSame(0, $this->quintavale->perfis()->withoutGlobalScope('empresa')->count());
    }

    public function test_o_cindop_100501_exige_o_endereco_e_a_aliquota_tem_duas_casas(): void
    {
        Http::fake();
        $comoPlataforma = $this->comSenhaConfirmada($this->plataforma);
        $tupla = ['ibscbs_cst' => '000', 'ibscbs_classificacao_tributaria' => '000001', 'ibscbs_indicador_operacao' => '100501'];

        $comoPlataforma->post(route('plataforma.perfis.store', $this->quintavale), $this->perfilNovo($tupla))
            ->assertSessionHasErrors('exige_endereco_do_tomador');
        $comoPlataforma->post(route('plataforma.perfis.store', $this->quintavale), $this->perfilNovo(['aliquota' => '2,015']))
            ->assertSessionHasErrors(['aliquota' => 'A alíquota do ISS tem no máximo duas casas (como 2,01).']);

        Http::assertNothingSent();
    }

    public function test_a_mesma_chave_vale_em_cada_empresa_uma_vez(): void
    {
        Http::fake([self::ADN_DE_TESTE.'/*' => Http::response($this->servicosDoMunicipio('3205309', ['010501']))]);
        $comoPlataforma = $this->comSenhaConfirmada($this->plataforma);
        $software = $this->perfilNovo(['chave' => 'software', 'codigo_tributacao_nacional' => '010501']);

        // A HelpFlux já tem "software"; a Quintavale pode ter o dela.
        $comoPlataforma->post(route('plataforma.perfis.store', $this->quintavale), $software)->assertSessionHasNoErrors();
        $comoPlataforma->post(route('plataforma.perfis.store', $this->quintavale), $software)->assertSessionHasErrors(['chave' => 'Esta empresa já tem um perfil com essa chave.']);
    }

    public function test_editar_nao_troca_a_chave_e_so_confere_o_codigo_que_mudou(): void
    {
        $perfil = Perfil::factory()->create(['empresa_id' => $this->quintavale->id, 'chave' => 'consultoria', 'codigo_tributacao_nacional' => '010701']);
        // Sem resposta simulada: se o código fosse conferido de novo, a
        // requisição seria recusada.
        $this->comSenhaConfirmada($this->plataforma)->put(route('plataforma.perfis.update', [$this->quintavale, $perfil->id]), $this->perfilNovo([
            'chave' => 'outra', 'rotulo' => 'Consultoria em TI',
        ]))->assertRedirect(route('plataforma.empresas.show', $this->quintavale));

        $perfil->refresh();
        $this->assertSame(['consultoria', 'Consultoria em TI'], [$perfil->chave, $perfil->rotulo]);
    }

    /**
     * O formulário com o que está gravado volta igual: salvar um perfil da
     * HelpFlux sem mexer não muda nenhuma nota dela (os gabaritos do
     * EmpresaNaDpsTest seguram o código; isto segura o caminho da tela).
     */
    public function test_salvar_um_perfil_da_helpflux_sem_mudar_nada_nao_muda_o_perfil(): void
    {
        foreach (['software', 'desenvolvimento', 'nutricao'] as $chave) {
            $antes = Perfil::daEmpresa(Empresa::PRINCIPAL, $chave);
            $formulario = collect($antes->only([
                'rotulo', 'item_lista_servico', 'codigo_tributacao_nacional', 'nbs', 'descricao_padrao',
                'local_prestacao_padrao', 'aliquota', 'ibscbs_cst', 'ibscbs_classificacao_tributaria',
                'ibscbs_indicador_operacao', 'procedencia',
            ]))->map(fn ($valor) => (string) $valor)->all() + [
                // Como o navegador manda: o oculto 0 e, marcada, a caixa 1.
                'manual' => $antes->manual ? '1' : '0',
                'exige_endereco_do_tomador' => $antes->exige_endereco_do_tomador ? '1' : '0',
            ];

            $this->comSenhaConfirmada($this->plataforma)
                ->put(route('plataforma.perfis.update', [Empresa::PRINCIPAL, $antes->id]), $formulario)
                ->assertSessionHasNoErrors();

            $this->assertSame(
                collect($antes->getAttributes())->except('updated_at')->all(),
                collect(Perfil::daEmpresa(Empresa::PRINCIPAL, $chave)->getAttributes())->except('updated_at')->all(),
                "O perfil {$chave} mudou só de passar pela tela.",
            );
        }
    }

    public function test_perfil_de_outra_empresa_nao_se_abre_pela_rota_de_uma(): void
    {
        $daHelpflux = Perfil::daEmpresa(Empresa::PRINCIPAL, 'software');

        $this->comSenhaConfirmada($this->plataforma)->get(route('plataforma.perfis.edit', [$this->quintavale, $daHelpflux->id]))->assertNotFound();
        $this->comSenhaConfirmada($this->plataforma)->put(route('plataforma.perfis.update', [$this->quintavale, $daHelpflux->id]), $this->perfilNovo())->assertNotFound();
    }

    public function test_cria_o_master_da_empresa_cliente(): void
    {
        $this->comSenhaConfirmada($this->plataforma)->post(route('plataforma.masters.store', $this->quintavale), [
            'name' => 'Dona da Quintavale', 'email' => 'Dona@Quintavale.test',
            'password' => 'senha-longa-123', 'password_confirmation' => 'senha-longa-123',
        ])->assertRedirect(route('plataforma.empresas.show', $this->quintavale));

        $master = User::withoutGlobalScope('empresa')->where('email', 'dona@quintavale.test')->sole();
        $this->assertSame($this->quintavale->id, $master->empresa_id);
        $this->assertTrue($master->ehAdmin());
        $this->assertFalse($master->ehDaPlataforma());

        // Ela entra na empresa dela, ligando o aplicativo no primeiro login
        // (a senha da plataforma não basta), e a empresa ainda não tem
        // perfil: a tela de emissão avisa em vez de quebrar.
        $this->assertFalse($master->temDoisFatores());
        $this->entrarLigandoOAplicativo('dona@quintavale.test', 'senha-longa-123');
        $this->assertAuthenticatedAs($master);
        $this->get(route('painel'))->assertOk();
        $this->get(route('notas.index'))->assertOk();
        $this->get(route('notas.create'))->assertOk()->assertSee('Ainda não há serviço para emitir pela tela.');
    }

    /** Com master ativo, outro criado pela plataforma seria o "entrar como" sem o cliente saber. */
    public function test_a_plataforma_cria_so_o_primeiro_master(): void
    {
        $dados = ['name' => 'Segunda', 'email' => 'segunda@quintavale.test', 'password' => 'senha-longa-123', 'password_confirmation' => 'senha-longa-123'];
        User::factory()->create(['empresa_id' => $this->quintavale->id, 'papel' => 'admin', 'email' => 'dona@quintavale.test']);
        $comoPlataforma = $this->comSenhaConfirmada($this->plataforma);

        $comoPlataforma->get(route('plataforma.masters.create', $this->quintavale))->assertRedirect(route('plataforma.empresas.show', $this->quintavale));
        $comoPlataforma->post(route('plataforma.masters.store', $this->quintavale), $dados)->assertSessionHas('erro');
        $comoPlataforma->post(route('plataforma.masters.store', Empresa::PRINCIPAL), ['email' => 'outra@helpflux.test'] + $dados)->assertSessionHas('erro');

        $this->assertFalse(User::withoutGlobalScope('empresa')->whereIn('email', ['segunda@quintavale.test', 'outra@helpflux.test'])->exists());
    }

    public function test_o_comando_da_a_plataforma_so_a_quem_e_da_helpflux(): void
    {
        $daHelpflux = User::factory()->create(['email' => 'equipe@helpflux.test', 'papel' => 'admin']);
        User::factory()->create(['email' => 'emissora@helpflux.test', 'papel' => 'emissor']);
        User::factory()->create(['empresa_id' => $this->quintavale->id, 'email' => 'master@quintavale.test', 'papel' => 'admin']);

        $this->artisan('usuario:plataforma', ['email' => 'master@quintavale.test'])->assertFailed();
        $this->artisan('usuario:plataforma', ['email' => 'emissora@helpflux.test'])->assertFailed();
        $this->artisan('usuario:plataforma', ['email' => 'ninguem@helpflux.test'])->assertFailed();
        $this->artisan('usuario:plataforma', ['email' => 'equipe@helpflux.test'])->assertSuccessful();
        $this->assertTrue($daHelpflux->refresh()->ehDaPlataforma());

        $this->artisan('usuario:plataforma', ['email' => 'equipe@helpflux.test', '--revogar' => true])->assertSuccessful();
        $this->assertFalse($daHelpflux->refresh()->ehDaPlataforma());

        // Tirar o master tira a plataforma junto.
        $daHelpflux->forceFill(['plataforma' => true, 'papel' => 'emissor'])->save();
        $this->assertFalse($daHelpflux->refresh()->ehDaPlataforma());
    }

    public function test_outro_master_nao_troca_a_senha_nem_o_email_de_quem_e_da_plataforma(): void
    {
        $outroMaster = User::factory()->create(['papel' => 'admin']);
        $editar = fn (array $troca) => $this->comSenhaConfirmada($outroMaster)->put(route('usuarios.update', $this->plataforma), array_merge([
            'name' => $this->plataforma->name, 'email' => $this->plataforma->email, 'papel' => 'admin',
            'password' => '', 'password_confirmation' => '',
        ], $troca));
        $senhaAntes = $this->plataforma->password;

        $editar(['password' => 'senha-nova-123', 'password_confirmation' => 'senha-nova-123'])
            ->assertSessionHasErrors(['email' => 'Este usuário é da plataforma: o e-mail e a senha dele só mudam pelo perfil dele.']);
        $editar(['email' => 'meu@helpflux.test'])->assertSessionHasErrors('email');
        $this->assertSame($senhaAntes, $this->plataforma->refresh()->password);
        $this->assertNotSame('meu@helpflux.test', $this->plataforma->email);

        // O nome muda; e tirar o master tira a plataforma junto.
        $editar(['name' => 'Equipe HelpFlux', 'papel' => 'emissor'])->assertSessionHasNoErrors();
        $this->assertSame('Equipe HelpFlux', $this->plataforma->refresh()->name);
        $this->assertFalse($this->plataforma->ehDaPlataforma());
    }

    public function test_a_marca_nao_entra_pelo_formulario_de_usuario(): void
    {
        $master = User::factory()->create(['papel' => 'admin']);

        $this->comSenhaConfirmada($master)->post(route('usuarios.store'), [
            'name' => 'Nova', 'email' => 'nova@helpflux.test', 'papel' => 'emissor', 'plataforma' => '1',
            'password' => 'senha-longa-123', 'password_confirmation' => 'senha-longa-123',
        ])->assertRedirect();

        $this->assertFalse(User::where('email', 'nova@helpflux.test')->sole()->plataforma);
    }

    private function comSenhaConfirmada(User $usuario): static
    {
        return $this->actingAs($usuario)->withSession(['auth.password_confirmed_at' => now()->unix()]);
    }

    /** @return array<string, mixed> */
    private function empresaNova(array $troca = []): array
    {
        return array_merge([
            'cnpj' => '11.222.333/0001-81', 'nome' => 'Ipeazul', 'razao_social' => 'IPEAZUL CONSULTORIA LTDA',
            'codigo_municipio' => '3204559', 'nome_municipio' => 'Santa Maria de Jetibá', 'serie_dps' => '42',
            'confirma_simples' => '1',
        ], $troca);
    }

    /** @return array<string, mixed> */
    private function perfilNovo(array $troca = []): array
    {
        return array_merge([
            'chave' => 'consultoria', 'rotulo' => 'Consultoria Quintavale', 'item_lista_servico' => '1.07',
            'codigo_tributacao_nacional' => '010701', 'nbs' => '115022000', 'descricao_padrao' => 'Consultoria em software',
            'local_prestacao_padrao' => 'prestador', 'aliquota' => '2,01', 'manual' => '1', 'exige_endereco_do_tomador' => '0',
            'ibscbs_cst' => '', 'ibscbs_classificacao_tributaria' => '', 'ibscbs_indicador_operacao' => '',
            'procedencia' => 'Perfil de teste, sem nota real (dados fictícios).',
        ], $troca);
    }
}

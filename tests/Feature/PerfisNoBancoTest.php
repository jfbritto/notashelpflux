<?php

namespace Tests\Feature;

use App\Models\Aplicacao;
use App\Models\Empresa;
use App\Models\Nota;
use App\Models\Perfil;
use App\Models\User;
use App\Services\Emissor\EmissorFalso;
use App\Services\Emissor\PayloadDaNota;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Os perfis de serviço são de cada empresa (fase 2 do multiempresa,
 * 10/12/2026). A chave (`software`) vale dentro da empresa: a nota, a tela
 * e a API de uma empresa usam os códigos dela, nunca os da HelpFlux.
 *
 * Que os perfis da HelpFlux vieram iguais do config o PR #39 conferiu campo
 * a campo; daqui em diante, os gabaritos do EmpresaNaDpsTest (DPS e corpo da
 * Notaas) seguram as notas dela iguais.
 */
class PerfisNoBancoTest extends TestCase
{
    use RefreshDatabase;

    private const CHAVE_DA_QUINTAVALE = 'chave-da-quintavale-0000000000000000000000000000000000000000000';

    private Empresa $quintavale;

    protected function setUp(): void
    {
        parent::setUp();

        $this->quintavale = Empresa::factory()->create(['nome' => 'Quintavale']);
        // A mesma chave da HelpFlux, com outro código e outra descrição.
        Perfil::factory()->create([
            'empresa_id' => $this->quintavale->id,
            'rotulo' => 'Consultoria Quintavale',
            'codigo_tributacao_nacional' => '010701',
            'descricao_padrao' => 'Consultoria em software',
        ]);
    }

    protected function tearDown(): void
    {
        EmissorFalso::esquecer();
        parent::tearDown();
    }

    public function test_a_chave_do_perfil_e_unica_dentro_da_empresa(): void
    {
        $this->expectException(UniqueConstraintViolationException::class);

        DB::table('perfis')->insert([
            'empresa_id' => Empresa::PRINCIPAL, 'chave' => 'software', 'rotulo' => 'Outro',
            'codigo_tributacao_nacional' => '010501', 'descricao_padrao' => 'Outro',
            'local_prestacao_padrao' => 'prestador', 'aliquota' => 2.01,
        ]);
    }

    public function test_a_nota_de_cada_empresa_sai_com_os_codigos_do_perfil_dela(): void
    {
        $daHelpflux = Nota::factory()->create(['perfil' => 'software']);
        $daQuintavale = Nota::factory()->create(['perfil' => 'software', 'empresa_id' => $this->quintavale->id]);

        $this->assertSame('010501', (new PayloadDaNota)->montar($daHelpflux)['servico']['codigo']);
        $this->assertSame('010701', (new PayloadDaNota)->montar($daQuintavale)['servico']['codigo']);
    }

    /** Sem o perfil na empresa da nota, falha alto, e não pega o da HelpFlux. */
    public function test_a_nota_sem_o_perfil_na_empresa_dela_nao_usa_o_da_helpflux(): void
    {
        $nota = Nota::factory()->create(['perfil' => 'nutricao', 'empresa_id' => $this->quintavale->id]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('não tem o perfil nutricao');

        $nota->perfilDeServico();
    }

    public function test_a_tela_oferece_e_aceita_so_os_perfis_da_empresa(): void
    {
        $emissora = User::factory()->create(['empresa_id' => $this->quintavale->id, 'papel' => 'emissor']);
        $masterDaHelpflux = User::factory()->create(['papel' => 'admin']);

        $this->actingAs($emissora)->get(route('notas.create'))
            ->assertOk()->assertSee('Consultoria Quintavale')->assertDontSee('Atendimento nutricional');

        // A nutrição é da HelpFlux: para a Quintavale, perfil desconhecido.
        $this->actingAs($emissora)->post(route('notas.store'), Nota::factory()->raw(['perfil' => 'nutricao']))
            ->assertSessionHasErrors('perfil');
        $this->assertSame(0, Nota::withoutGlobalScope('empresa')->where('empresa_id', $this->quintavale->id)->count());

        // E a HelpFlux não vê o perfil da Quintavale.
        $this->actingAs($masterDaHelpflux)->get(route('notas.create'))
            ->assertOk()->assertSee('Atendimento nutricional')->assertDontSee('Consultoria Quintavale');
    }

    public function test_a_api_usa_o_perfil_da_empresa_da_aplicacao(): void
    {
        Aplicacao::factory()->comChave(self::CHAVE_DA_QUINTAVALE)->create(['empresa_id' => $this->quintavale->id]);

        $this->withHeaders(['x-api-key' => self::CHAVE_DA_QUINTAVALE])->postJson('/api/notas', [
            'referencia' => 'fatura-1',
            'tomador' => [
                'tipo' => 'pj', 'documento' => '11222333000181', 'nome' => 'Cliente Velunora',
                'endereco' => [
                    'cep' => '29055450', 'logradouro' => 'Rua Exemplo', 'numero' => '78',
                    'bairro' => 'Praia do Canto', 'cidade' => 'Vitória', 'uf' => 'ES',
                ],
            ],
            'valor' => 100,
        ])->assertCreated();

        $nota = Nota::withoutGlobalScope('empresa')->where('referencia_externa', 'fatura-1')->sole();
        $this->assertSame($this->quintavale->id, $nota->empresa_id);
        $this->assertSame('Consultoria em software', $nota->descricao);
        $this->assertSame('010701', $nota->perfilDeServico()->codigo_tributacao_nacional);
    }

    public function test_a_aplicacao_so_recebe_perfil_da_empresa_dela(): void
    {
        $this->artisan('aplicacoes:criar', [
            'nome' => 'SaaS Quintavale', 'origem' => 'nutriii', 'perfil' => 'desenvolvimento',
            'callback_url' => 'https://quintavale.test/retorno', '--empresa' => $this->quintavale->id,
        ])->expectsOutputToContain('Perfil inválido: desenvolvimento. Use um de: software.')->assertFailed();

        $this->assertSame(0, Aplicacao::withoutGlobalScope('empresa')->count());
    }

    /** O perfil é do banco: ler o do config em app/ seria ter duas fontes para os mesmos códigos. */
    public function test_nada_le_os_perfis_do_config(): void
    {
        $leitores = collect(Finder::create()->files()->in([app_path(), resource_path('views')])->contains('fiscal.perfis'))
            ->map(fn ($arquivo) => $arquivo->getRelativePathname())
            ->values()->all();

        $this->assertSame([], $leitores);
        $this->assertNull(config('fiscal.perfis'));
    }
}

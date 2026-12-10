<?php

namespace Tests\Feature;

use App\Http\Controllers\PainelController;
use App\Models\Nota;
use App\Models\User;
use App\Services\ResumoDasNotas;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * O painel (10/12/2026): as contas do ResumoDasNotas, o recorte de cada
 * papel e a tela.
 */
class PainelTest extends TestCase
{
    use RefreshDatabase;

    private User $master;

    private User $brunelli;

    protected function setUp(): void
    {
        parent::setUp();
        // 15/12/2026, 10h em Brasília.
        $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00', 'America/Sao_Paulo'));
        $this->master = User::factory()->create(['papel' => 'admin']);
        $this->brunelli = User::factory()->create(['papel' => 'emissor']);
    }

    private function nota(string $quando, float $valor, array $atributos = []): Nota
    {
        return Nota::factory()->emitida()->create($atributos + [
            'valor' => $valor,
            'perfil' => 'nutricao',
            'origem' => 'manual',
            'criada_por' => $this->brunelli->id,
            'created_at' => CarbonImmutable::parse($quando, 'America/Sao_Paulo')->utc(),
        ]);
    }

    private function resumo(User $quem, string $mes = '2026-12'): array
    {
        return app(ResumoDasNotas::class)->montar($quem, CarbonImmutable::createFromFormat('!Y-m', $mes, 'America/Sao_Paulo'));
    }

    public function test_soma_so_as_emitidas_do_mes_em_centavos(): void
    {
        $this->nota('2026-12-02 09:00', 0.10);
        $this->nota('2026-12-03 09:00', 0.20);
        $this->nota('2026-12-04 09:00', 350.00, ['perfil' => 'desenvolvimento']);
        $this->nota('2026-12-05 09:00', 999.00, ['status' => 'cancelada']);
        $this->nota('2026-12-05 09:00', 777.00, ['status' => 'erro']);
        $this->nota('2026-12-05 09:00', 555.00, ['status' => 'processando']);
        $this->nota('2026-11-20 09:00', 100.00);

        $r = $this->resumo($this->master);

        // 0,10 + 0,20 em ponto flutuante dá 0,30000000000000004: em centavos, 30.
        $this->assertSame(35030, $r['emitido']);
        $this->assertSame(3, $r['notas']);
        $this->assertSame(11676, $r['ticket']);
        $this->assertSame(10000, $r['anterior']);
        $this->assertEqualsWithDelta(250.3, $r['variacao'], 0.001);
        $this->assertSame(['notas' => 1, 'valor' => 99900], $r['canceladas']);
        $this->assertSame(45030, $r['doze_meses']);
        $this->assertSame(['desenvolvimento' => ['valor' => 35000, 'notas' => 1], 'nutricao' => ['valor' => 30, 'notas' => 2]], $r['por_perfil']);
        $this->assertSame(['em_emissao' => 1, 'nao_emitidas' => 1, 'cancelamento_pendente' => 0], $r['atencao']);
    }

    /** 30/11 às 22h em Brasília é 01/12 em UTC: a nota é de novembro. */
    public function test_o_mes_e_o_de_brasilia_e_nao_o_do_servidor(): void
    {
        $this->nota('2026-11-30 22:00', 100.00);

        $r = $this->resumo($this->master);

        $this->assertSame(0, $r['emitido']);
        $this->assertSame(10000, $r['anterior']);
        $this->assertSame('2026-11', $r['meses'][10]['mes']->format('Y-m'));
        $this->assertSame(10000, $r['meses'][10]['total']);
    }

    public function test_doze_meses_terminando_no_escolhido(): void
    {
        $this->nota('2025-12-31 23:00', 1.00);
        $this->nota('2026-01-01 00:30', 2.00);

        $r = $this->resumo($this->master);

        $this->assertCount(12, $r['meses']);
        $this->assertSame('2026-01', $r['meses'][0]['mes']->format('Y-m'));
        $this->assertSame('2026-12', $r['meses'][11]['mes']->format('Y-m'));
        // A de 31/12/2025 está fora da janela.
        $this->assertSame(200, $r['doze_meses']);
    }

    public function test_o_emissor_so_conta_as_dele(): void
    {
        $this->nota('2026-12-02 09:00', 100.00);
        $this->nota('2026-12-02 09:00', 900.00, ['criada_por' => $this->master->id]);
        $this->nota('2026-12-02 09:00', 50.00, ['origem' => 'treinaedu', 'criada_por' => null, 'referencia_externa' => 'inv-1']);

        $this->assertSame(10000, $this->resumo($this->brunelli)['emitido']);
        $this->assertSame(105000, $this->resumo($this->master)['emitido']);
    }

    public function test_maiores_clientes_agrupa_pelo_documento(): void
    {
        $this->nota('2026-12-02 09:00', 100.00, ['tomador_nome' => 'Clínica Velunora', 'tomador_documento' => '11222333000181']);
        $this->nota('2026-12-03 09:00', 50.00, ['tomador_nome' => 'Clínica Velunora Ltda', 'tomador_documento' => '11222333000181']);
        $this->nota('2026-12-03 09:00', 120.00, ['tomador_nome' => 'Paciente Velunora', 'tomador_documento' => '52998224725']);

        $clientes = $this->resumo($this->master)['clientes'];

        $this->assertSame(['Clínica Velunora', 15000, 2], [$clientes[0]['nome'], $clientes[0]['valor'], $clientes[0]['notas']]);
        $this->assertSame('Paciente Velunora', $clientes[1]['nome']);
    }

    public function test_a_escala_do_eixo_e_redonda(): void
    {
        $this->assertSame(['teto' => 0, 'marcas' => []], PainelController::escala(0));
        $this->assertSame([0, 25000, 50000, 75000, 100000], PainelController::escala(91000)['marcas']);
        $this->assertSame([0, 200000, 400000, 600000], PainelController::escala(431000)['marcas']);
        $this->assertSame('R$ 2.500', PainelController::rotuloDoEixo(250000, 500000));
        $this->assertSame('R$ 15 mil', PainelController::rotuloDoEixo(1500000, 2000000));
        $this->assertSame('R$ 2,5 mil', PainelController::rotuloDoEixo(250000, 1000000));
        $this->assertSame('R$ 0', PainelController::rotuloDoEixo(0, 2000000));
        $this->assertSame('Março de 2026', PainelController::mesEAno(CarbonImmutable::create(2026, 3, 1)));
    }

    public function test_a_tela_do_master(): void
    {
        $this->nota('2026-12-02 09:00', 350.00, ['tomador_nome' => 'Clínica Velunora']);
        $this->nota('2026-12-03 09:00', 800.00, ['perfil' => 'software', 'origem' => 'treinaedu', 'criada_por' => null, 'referencia_externa' => 'inv-1']);

        $this->actingAs($this->master)->get(route('painel'))
            ->assertOk()
            ->assertSee('Emitido em dezembro')
            ->assertSee('R$ 1.150,00')
            ->assertSee('data-por-origem', false)
            ->assertSee('TreinaEdu')
            ->assertSee('Clínica Velunora')
            ->assertSee('data-coluna="2026-12"', false)
            ->assertSee('Ver os números em tabela');
    }

    public function test_a_tela_do_emissor_nao_mostra_a_origem_nem_o_dos_outros(): void
    {
        $this->nota('2026-12-02 09:00', 350.00);
        $this->nota('2026-12-03 09:00', 800.00, ['criada_por' => $this->master->id, 'tomador_nome' => 'Cliente do Master', 'perfil' => 'software']);

        $this->actingAs($this->brunelli)->get(route('painel'))
            ->assertOk()
            ->assertSee('R$ 350,00')
            ->assertSee(config('fiscal.perfis.nutricao.rotulo'))
            ->assertDontSee('R$ 1.150,00')
            ->assertDontSee('Cliente do Master')
            // Nem na legenda: o serviço que ela não emitiu não aparece.
            ->assertDontSee(config('fiscal.perfis.software.rotulo'))
            ->assertDontSee('data-por-origem', false);
    }

    public function test_o_mes_escolhido_e_o_que_ainda_nao_chegou(): void
    {
        $this->nota('2026-10-10 09:00', 42.00);

        $this->actingAs($this->master)->get(route('painel', ['mes' => '2026-10']))
            ->assertSee('data-mes="2026-10"', false)
            ->assertSee('Emitido em outubro')
            ->assertSee('R$ 42,00')
            ->assertSee(route('painel', ['mes' => '2026-11']));

        // Futuro, ou lixo: o mês atual, sem seta para a frente.
        $this->actingAs($this->master)->get(route('painel', ['mes' => '2027-03']))->assertSee('data-mes="2026-12"', false)
            ->assertDontSee(route('painel', ['mes' => '2027-01']));
        $this->actingAs($this->master)->get(route('painel', ['mes' => 'abc']))->assertSee('data-mes="2026-12"', false);
    }

    public function test_sem_notas_o_painel_diz_isso(): void
    {
        $this->actingAs($this->brunelli)->get(route('painel'))
            ->assertOk()
            ->assertSee('Nenhuma nota emitida nesses 12 meses.')
            ->assertSee('Sem notas em novembro para comparar.');
    }

    public function test_o_login_cai_no_painel(): void
    {
        $this->actingAs($this->brunelli)->get('/')->assertRedirect(route('painel'));
        $this->actingAs($this->brunelli)->get('/dashboard')->assertRedirect(route('painel'));
    }
}

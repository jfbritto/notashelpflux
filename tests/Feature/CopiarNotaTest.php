<?php

namespace Tests\Feature;

use App\Models\Nota;
use App\Models\User;
use App\Services\Emissor\EmissorFalso;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * O "Copiar" da lista (15/12/2026, antes "Repetir"): a nota mensal do mesmo
 * cliente, com o mês da descrição atualizado.
 */
class CopiarNotaTest extends TestCase
{
    use RefreshDatabase;

    private User $master;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-15 15:00:00');
        $this->master = User::factory()->create(['papel' => 'admin']);
    }

    protected function tearDown(): void
    {
        EmissorFalso::esquecer();
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function deNovembro(array $atributos = []): Nota
    {
        $nota = Nota::factory()->emitida()->create($atributos + [
            'perfil' => 'desenvolvimento', 'competencia' => '2026-11', 'numero' => '60', 'valor' => 15000,
            'descricao' => 'Desenvolvimento de sistemas, novembro/2026',
            'tomador_nome' => 'Cliente Velunora S.A.', 'criada_por' => $this->master->id,
        ]);
        $nota->forceFill(['created_at' => '2026-11-19 15:00:00'])->saveQuietly();

        return $nota;
    }

    public function test_a_lista_oferece_copiar_na_nota_manual(): void
    {
        $nota = $this->deNovembro();

        $this->actingAs($this->master)->get(route('notas.index'))
            ->assertSee(route('notas.create', ['repetir' => $nota->id]), false)
            ->assertSeeText('Copiar')
            ->assertDontSeeText('Repetir');
    }

    public function test_abre_o_formulario_preenchido_e_nao_emite_nada(): void
    {
        $nota = $this->deNovembro();

        $this->actingAs($this->master)->get(route('notas.create', ['repetir' => $nota->id]))
            ->assertOk()
            ->assertSeeText('Cópia da nota de Cliente Velunora S.A. (nº 60, de 19/11/2026)')
            ->assertViewHas('descricaoDaCopia', 'Desenvolvimento de sistemas, dezembro/2026')
            ->assertSeeText('Na descrição, trocamos "novembro/2026" por "dezembro/2026".');

        $this->assertSame(1, Nota::count());
        $this->assertSame('Desenvolvimento de sistemas, novembro/2026', $nota->refresh()->descricao);
    }

    public function test_sem_mes_na_descricao_nao_fala_em_troca(): void
    {
        $nota = $this->deNovembro(['descricao' => 'Desenvolvimento de sistemas']);

        $this->actingAs($this->master)->get(route('notas.create', ['repetir' => $nota->id]))
            ->assertViewHas('descricaoDaCopia', 'Desenvolvimento de sistemas')
            ->assertDontSee('data-trocas-de-mes', false);
    }

    /** Depois do erro de validação vale o texto enviado, e não outra troca. */
    public function test_o_erro_de_validacao_mantem_a_descricao_enviada(): void
    {
        $nota = $this->deNovembro();
        $tela = route('notas.create', ['repetir' => $nota->id]);

        $this->actingAs($this->master)->from($tela)
            ->post(route('notas.store'), ['descricao' => 'Texto escrito à mão, novembro/2026', 'valor' => ''])
            ->assertRedirect($tela);

        $this->get($tela)
            ->assertSee('Texto escrito à mão, novembro\/2026', false)
            ->assertDontSee('data-trocas-de-mes', false);
    }

    public function test_avisa_a_nota_do_mesmo_cliente_neste_mes(): void
    {
        $nota = $this->deNovembro();
        $abrir = fn () => $this->actingAs($this->master)->get(route('notas.create', ['repetir' => $nota->id]));

        $abrir()->assertViewHas('notasDoCliente', []);

        // As que não contam: recusada, cancelada e de outro cliente.
        Nota::factory()->create(['perfil' => 'desenvolvimento', 'status' => 'erro']);
        Nota::factory()->create(['perfil' => 'desenvolvimento', 'status' => 'cancelada']);
        Nota::factory()->create(['perfil' => 'desenvolvimento', 'tomador_documento' => '11444777000161']);
        $abrir()->assertViewHas('notasDoCliente', []);

        Nota::factory()->emitida()->create(['perfil' => 'desenvolvimento', 'numero' => '81']);
        Nota::factory()->create(['perfil' => 'nutricao']);
        $abrir()->assertViewHas('notasDoCliente', [
            'desenvolvimento' => 'nº 81, de 15/12/2026',
            'nutricao' => 'em emissão, de 15/12/2026',
        ]);
    }

    /**
     * 31/12 às 22h em Brasília já é janeiro no relógio do servidor (UTC). A
     * nota é de dezembro, e a descrição também.
     */
    public function test_o_mes_e_o_de_brasilia(): void
    {
        $nota = $this->deNovembro();
        Carbon::setTestNow('2027-01-01 01:00:00');

        $this->actingAs($this->master)->get(route('notas.create', ['repetir' => $nota->id]))
            ->assertViewHas('descricaoDaCopia', 'Desenvolvimento de sistemas, dezembro/2026');

        $this->post(route('notas.store'), Nota::factory()->raw(['envio' => (string) Str::uuid()]))->assertRedirect();
        $this->assertSame('2026-12', Nota::latest('id')->first()->competencia);
    }
}

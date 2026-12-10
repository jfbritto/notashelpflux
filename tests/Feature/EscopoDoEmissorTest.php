<?php

namespace Tests\Feature;

use App\Models\Nota;
use App\Models\User;
use App\Services\Emissor\EmissorFalso;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * O emissor (a Brunelli) só alcança as notas que ele mesmo emitiu
 * (10/12/2026): ver, cancelar, verificar e repetir. Nota de outra pessoa
 * responde 403, como se não existisse para ele.
 */
class EscopoDoEmissorTest extends TestCase
{
    use RefreshDatabase;

    private User $brunelli;

    private User $outra;

    protected function setUp(): void
    {
        parent::setUp();
        $this->brunelli = User::factory()->create(['papel' => 'emissor', 'name' => 'Brunelli Velunora']);
        $this->outra = User::factory()->create(['papel' => 'emissor']);
    }

    protected function tearDown(): void
    {
        EmissorFalso::esquecer();
        parent::tearDown();
    }

    private function emitida(User $autora, array $atributos = []): Nota
    {
        return Nota::factory()->emitida()->create($atributos + [
            'criada_por' => $autora->id,
            'id_no_emissor' => 'abc-'.fake()->unique()->numberBetween(1, 99999),
        ]);
    }

    public function test_cancela_a_propria_e_nao_a_de_outra_pessoa(): void
    {
        $dela = $this->emitida($this->brunelli);
        $deOutra = $this->emitida($this->outra);

        $this->actingAs($this->brunelli)
            ->post(route('notas.cancelar', $deOutra), ['motivo' => 'Valor lançado errado na emissão'])
            ->assertForbidden();

        $this->actingAs($this->brunelli)
            ->post(route('notas.cancelar', $dela), ['motivo' => 'Valor lançado errado na emissão'])
            ->assertSessionHas('sucesso');
    }

    public function test_verifica_a_propria_e_nao_a_de_outra_pessoa(): void
    {
        $dela = Nota::factory()->create(['criada_por' => $this->brunelli->id, 'status' => 'processando', 'id_no_emissor' => 'abc-1']);
        $deOutra = Nota::factory()->create(['criada_por' => $this->outra->id, 'status' => 'processando', 'id_no_emissor' => 'abc-2']);

        $this->actingAs($this->brunelli)->post(route('notas.verificar', $deOutra))->assertForbidden();
        $this->actingAs($this->brunelli)->post(route('notas.verificar', $dela))->assertRedirect(route('notas.index'));
    }

    public function test_repete_so_a_propria(): void
    {
        $dela = $this->emitida($this->brunelli, ['tomador_nome' => 'Paciente da Brunelli']);
        $deOutra = $this->emitida($this->outra, ['tomador_nome' => 'Paciente da Outra']);

        $this->actingAs($this->brunelli)
            ->get(route('notas.create', ['repetir' => $dela->id]))
            ->assertSee('Paciente da Brunelli')
            ->assertSee('Repetindo a nota', false);

        // A de outra pessoa abre o formulário vazio, sem vazar o cliente.
        $this->actingAs($this->brunelli)
            ->get(route('notas.create', ['repetir' => $deOutra->id]))
            ->assertOk()
            ->assertDontSee('Paciente da Outra')
            ->assertDontSee('Repetindo a nota', false);
    }

    public function test_nota_manual_sem_autor_so_o_master_ve(): void
    {
        Nota::factory()->create(['origem' => 'manual', 'criada_por' => null, 'tomador_nome' => 'Nota Antiga Sem Autor']);

        $this->actingAs($this->brunelli)->get(route('notas.index'))->assertDontSee('Nota Antiga Sem Autor');
        $this->actingAs(User::factory()->create(['papel' => 'admin']))->get(route('notas.index'))->assertSee('Nota Antiga Sem Autor');
    }

    public function test_emissor_nao_alcanca_certificado_nem_usuarios(): void
    {
        $sessao = ['auth.password_confirmed_at' => now()->unix()];

        $this->actingAs($this->brunelli)->withSession($sessao)->get(route('certificado.index'))->assertForbidden();
        $this->actingAs($this->brunelli)->withSession($sessao)->get(route('usuarios.index'))->assertForbidden();
        $this->actingAs($this->brunelli)->get(route('notas.index'))
            ->assertDontSee(route('certificado.index'))
            ->assertDontSee(route('usuarios.index'));
    }
}

<?php

namespace Tests\Feature;

use App\Models\Nota;
use App\Models\User;
use App\Services\ClientesDasNotas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Cliente já atendido", no formulário (15/12/2026): sai das notas manuais
 * emitidas, sem cadastro.
 */
class ClientesDasNotasTest extends TestCase
{
    use RefreshDatabase;

    private User $master;

    private User $emissora;

    protected function setUp(): void
    {
        parent::setUp();
        $this->master = User::factory()->create(['papel' => 'admin']);
        $this->emissora = User::factory()->create(['papel' => 'emissor']);
    }

    private function nota(string $nome, string $documento, array $atributos = []): Nota
    {
        return Nota::factory()->emitida()->create($atributos + [
            'tomador_nome' => $nome, 'tomador_documento' => $documento, 'criada_por' => $this->emissora->id,
        ]);
    }

    /** @return array<int, string> */
    private function nomes(User $usuario, string $busca = ''): array
    {
        return $this->actingAs($usuario)->postJson(route('consultas.clientes'), ['busca' => $busca])->assertOk()->json('*.nome');
    }

    public function test_visitante_nao_consulta(): void
    {
        $this->postJson(route('consultas.clientes'))->assertUnauthorized();
    }

    /** A última nota emitida é o cadastro: o endereço corrigido nela vale. */
    public function test_cada_cliente_aparece_uma_vez_com_os_dados_da_ultima_nota(): void
    {
        $this->nota('Velunora Antiga', '11222333000181', ['tomador_logradouro' => 'Rua Velha']);
        $this->nota('Pessoa Fictícia', '52998224725', ['tomador_tipo' => 'pf']);
        $ultima = $this->nota('Velunora Nova', '11222333000181', [
            'tomador_logradouro' => 'Rua Nova', 'tomador_complemento' => 'Sala 2', 'numero' => '60', 'perfil' => 'desenvolvimento',
        ]);

        $clientes = $this->actingAs($this->master)->postJson(route('consultas.clientes'))->assertOk()->json();

        $this->assertSame(['Velunora Nova', 'Pessoa Fictícia'], array_column($clientes, 'nome'));
        $this->assertSame('Rua Nova', $clientes[0]['logradouro']);
        $this->assertSame('Sala 2', $clientes[0]['complemento']);
        $this->assertSame('11.222.333/0001-81', $clientes[0]['documentoFormatado']);
        $this->assertSame('nº 60, de '.now()->format('d/m/Y'), $clientes[0]['nota']);
        $this->assertSame('Desenvolvimento de sistemas', $clientes[0]['servico']);
        $this->assertSame(route('notas.create', ['repetir' => $ultima->id]), $clientes[0]['copiar']);
        $this->assertSame('pf', $clientes[1]['tipo']);
    }

    /** Nota recusada pode ser a do endereço errado, e SaaS não se emite à mão. */
    public function test_so_conta_a_nota_manual_emitida(): void
    {
        $this->nota('Recusada', '11222333000181', ['status' => 'erro']);
        $this->nota('Cancelada', '11222333000181', ['status' => 'cancelada']);
        $this->nota('Em emissão', '11222333000181', ['status' => 'processando']);
        $this->nota('Assinante', '11222333000181', ['origem' => 'treinaedu', 'referencia_externa' => 'inv-1']);

        $this->assertSame([], $this->nomes($this->master));
        $this->assertFalse(app(ClientesDasNotas::class)->algum($this->master));
        $this->actingAs($this->master)->get(route('notas.create'))->assertDontSee('data-busca-de-clientes', false);

        $this->nota('Emitida', '11222333000181');
        $this->assertSame(['Emitida'], $this->nomes($this->master));
        $this->actingAs($this->master)->get(route('notas.create'))->assertSee('data-busca-de-clientes', false);
    }

    /** O recorte da lista: o emissor só acha os clientes das próprias notas. */
    public function test_o_emissor_so_acha_os_clientes_dele(): void
    {
        $this->nota('Paciente Dela', '52998224725');
        $this->nota('Cliente do Master', '11222333000181', ['criada_por' => $this->master->id]);
        // O mesmo cliente dos dois: ela vê a nota dela, e não a mais nova.
        $this->nota('Dos Dois, por ela', '11444777000161');
        $this->nota('Dos Dois, pelo master', '11444777000161', ['criada_por' => $this->master->id]);

        $this->assertSame(['Dos Dois, por ela', 'Paciente Dela'], $this->nomes($this->emissora));
        $this->assertSame(['Dos Dois, pelo master', 'Cliente do Master', 'Paciente Dela'], $this->nomes($this->master));
        $this->assertSame([], $this->nomes($this->emissora, 'Cliente do Master'));
    }

    public function test_busca_por_nome_e_por_documento(): void
    {
        $this->nota('Associação Velunora', '11222333000181');
        $this->nota('Maria Fictícia', '52998224725', ['tomador_tipo' => 'pf']);
        $this->nota('100% Natural', '11444777000161');

        $this->assertSame(['Associação Velunora'], $this->nomes($this->master, 'associacao'));
        $this->assertSame(['Maria Fictícia'], $this->nomes($this->master, ' fict '));
        $this->assertSame(['Maria Fictícia'], $this->nomes($this->master, '529.982'));
        $this->assertSame(['Associação Velunora'], $this->nomes($this->master, '11.222.333/0001-81'));
        // Os curingas do LIKE são texto comum.
        $this->assertSame(['100% Natural'], $this->nomes($this->master, '0%'));
        $this->assertSame([], $this->nomes($this->master, '_'));
        $this->assertSame([], $this->nomes($this->master, 'inexistente'));
    }

    public function test_traz_no_maximo_os_mais_recentes(): void
    {
        foreach (range(1, ClientesDasNotas::LIMITE + 2) as $i) {
            $this->nota("Cliente {$i}", str_pad((string) $i, 11, '0', STR_PAD_LEFT));
        }

        $nomes = $this->nomes($this->master);
        $this->assertCount(ClientesDasNotas::LIMITE, $nomes);
        $this->assertSame('Cliente '.(ClientesDasNotas::LIMITE + 2), $nomes[0]);
    }

    public function test_diz_as_notas_deste_mes_do_cliente(): void
    {
        $this->nota('Velunora', '11222333000181', ['competencia' => '2020-01', 'perfil' => 'desenvolvimento']);
        $this->nota('Pessoa Fictícia', '52998224725', ['numero' => '81', 'competencia' => Nota::mesCorrente()]);

        $clientes = $this->actingAs($this->master)->postJson(route('consultas.clientes'))->json();

        $this->assertSame(['nutricao' => 'nº 81, de '.now()->format('d/m/Y')], $clientes[0]['notasDoMes']);
        $this->assertSame([], $clientes[1]['notasDoMes']);
    }
}

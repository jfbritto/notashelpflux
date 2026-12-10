<?php

namespace Tests\Feature;

use App\Models\Aplicacao;
use App\Models\Nota;
use App\Models\User;
use App\Services\Emissor\EmissorFalso;
use App\Services\EmitirDeNovo;
use App\Services\EmitirNota;
use App\Services\FecharNota;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * "Emitir de novo": a nota de um SaaS recusada pela prefeitura ganha outra,
 * com os mesmos dados e a referência do SaaS (a nota do TreinaEdu para a
 * SAID-CARE, recusada com E0657 em 10/12/2026).
 */
class EmitirDeNovoTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        EmissorFalso::esquecer();
        parent::tearDown();
    }

    private function recusada(array $atributos = []): Nota
    {
        return Nota::factory()->create($atributos + [
            'origem' => 'treinaedu',
            'referencia_externa' => 'inv-7',
            'perfil' => 'software',
            'status' => 'erro',
            'erro' => 'E0657: A informação de retenção do ISSQN está em desacordo',
        ]);
    }

    private function master(): User
    {
        return User::factory()->create(['papel' => 'admin']);
    }

    public function test_o_master_emite_de_novo_com_os_mesmos_dados_e_a_referencia_do_sistema(): void
    {
        $recusada = $this->recusada();

        $this->actingAs($this->master())
            ->post(route('notas.emitir-de-novo', $recusada))
            ->assertRedirect(route('notas.index'))
            ->assertSessionHas('sucesso', fn ($m) => str_contains($m, 'enviada de novo'));

        $recusada->refresh();
        $this->assertSame('inv-7#recusada-'.$recusada->id, $recusada->referencia_externa);
        $this->assertSame('erro', $recusada->status);
        $this->assertTrue($recusada->foiEmitidaDeNovo());
        $this->assertFalse($recusada->podeSerEmitidaDeNovo());
        $this->assertSame('inv-7', $recusada->referenciaOriginal());

        $nova = Nota::where('origem', 'treinaedu')->where('referencia_externa', 'inv-7')->sole();
        $this->assertNotSame($recusada->id, $nova->id);
        $this->assertSame('processando', $nova->status);
        $this->assertSame('fake-'.$nova->id, $nova->id_no_emissor);
        $campos = ['perfil', 'descricao', 'valor', 'competencia', 'tomador_documento', 'tomador_nome',
            'tomador_email', 'tomador_cep', 'tomador_ibge', 'local_prestacao_ibge', 'local_prestacao_nome'];
        $this->assertSame(Arr::only($recusada->getAttributes(), $campos), Arr::only($nova->getAttributes(), $campos));
        $this->assertCount(1, EmissorFalso::chavesEnviadas());
    }

    /** O segundo clique (ou a outra aba) encontra a marca e não emite outra. */
    public function test_o_segundo_clique_nao_emite_outra(): void
    {
        $recusada = $this->recusada();
        $master = $this->master();

        $this->actingAs($master)->post(route('notas.emitir-de-novo', $recusada));
        $this->actingAs($master)->post(route('notas.emitir-de-novo', $recusada))
            ->assertSessionHas('erro', fn ($m) => str_contains($m, 'não pode ser emitida de novo'));

        $this->assertSame(2, Nota::count());
        $this->assertCount(1, EmissorFalso::chavesEnviadas());
    }

    public function test_o_emissor_nao_emite_de_novo(): void
    {
        $recusada = $this->recusada();

        $this->actingAs(User::factory()->create(['papel' => 'emissor']))
            ->post(route('notas.emitir-de-novo', $recusada))
            ->assertForbidden();

        $this->assertSame('inv-7', $recusada->refresh()->referencia_externa);
        $this->assertSame(1, Nota::count());
    }

    /**
     * Só a recusada de um sistema: a emitida seria a nota duas vezes, a que
     * tem id no emissor não foi recusada, e a manual tem o "Repetir".
     */
    public function test_so_a_nota_recusada_de_um_sistema_emite_de_novo(): void
    {
        $notas = [
            $this->recusada(['referencia_externa' => 'inv-1', 'status' => 'emitida', 'erro' => null]),
            $this->recusada(['referencia_externa' => 'inv-2', 'status' => 'processando', 'erro' => null]),
            $this->recusada(['referencia_externa' => 'inv-3', 'id_no_emissor' => 'abc-3']),
            $this->recusada(['origem' => 'manual', 'referencia_externa' => 'tela-4']),
        ];

        foreach ($notas as $nota) {
            $this->assertFalse($nota->podeSerEmitidaDeNovo());
            $this->actingAs($this->master())
                ->post(route('notas.emitir-de-novo', $nota))
                ->assertSessionHas('erro');
        }

        $this->assertSame(4, Nota::count());
        $this->assertSame(['inv-1', 'inv-2', 'inv-3', 'tela-4'], Nota::orderBy('id')->pluck('referencia_externa')->all());
    }

    /**
     * O SaaS que pede de novo pela mesma referência (o "Reemitir" do
     * TreinaEdu manda a mesma) recebe a nota nova, e não emite uma terceira.
     */
    public function test_o_sistema_que_repete_a_referencia_recebe_a_nota_nova(): void
    {
        $recusada = $this->recusada();
        $nova = app(EmitirDeNovo::class)->emitir($recusada)['nota'];

        $repetida = app(EmitirNota::class)->emitir(
            ['referencia_externa' => 'inv-7'] + Arr::except($recusada->refresh()->getAttributes(), ['id', 'referencia_externa'])
        );

        $this->assertSame($nova->id, $repetida->id);
        $this->assertFalse($repetida->wasRecentlyCreated);
        $this->assertSame(2, Nota::count());
    }

    /** O retorno da nota nova leva a referência do SaaS, que acha a fatura por ela. */
    public function test_o_retorno_da_nota_nova_leva_a_referencia_do_sistema(): void
    {
        Http::fake(fn () => Http::response(['ok' => true]));
        Aplicacao::factory()->create(['origem' => 'treinaedu', 'callback_url' => 'https://treinaedu.test/webhooks/notas']);
        $nova = app(EmitirDeNovo::class)->emitir($this->recusada())['nota'];

        app(FecharNota::class)->aplicar($nova, ['status' => 'emitida', 'numero' => '91', 'chave_acesso' => '91']);

        Http::assertSent(fn (Request $r) => $r->url() === 'https://treinaedu.test/webhooks/notas'
            && $r->header('X-Notas-Event')[0] === 'nota.emitida'
            && $r['data']['referencia'] === 'inv-7');
    }

    /** Se a nota nova nem nasceu, a recusada pega a referência de volta e o botão continua. */
    public function test_se_a_nota_nova_nao_nasce_a_recusada_volta_a_ter_a_referencia(): void
    {
        $recusada = $this->recusada();
        $this->mock(EmitirNota::class)->shouldReceive('emitir')->andThrow(new \RuntimeException('Receita fora do ar'));

        try {
            app(EmitirDeNovo::class)->emitir($recusada);
            $this->fail('A exceção devia subir.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Receita fora do ar', $e->getMessage());
        }

        $this->assertSame('inv-7', $recusada->refresh()->referencia_externa);
        $this->assertTrue($recusada->podeSerEmitidaDeNovo());
    }

    public function test_a_lista_mostra_o_botao_so_ao_master_e_marca_a_recusada(): void
    {
        $recusada = $this->recusada();

        $this->actingAs($this->master())->get(route('notas.index', ['situacao' => 'erro']))
            ->assertSee(route('notas.emitir-de-novo', $recusada))
            ->assertSee('Emitir de novo');

        app(EmitirDeNovo::class)->emitir($recusada);

        $this->actingAs($this->master())->get(route('notas.index', ['situacao' => 'todas']))
            ->assertDontSee(route('notas.emitir-de-novo', $recusada))
            ->assertSee('Emitida de novo');
    }
}

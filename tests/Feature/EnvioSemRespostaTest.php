<?php

namespace Tests\Feature;

use App\Models\Aplicacao;
use App\Models\Empresa;
use App\Models\Nota;
use App\Models\Perfil;
use App\Models\User;
use App\Services\Emissor\EmissorFalso;
use App\Services\Emissor\NotaasEmissor;
use App\Services\ReenviarNota;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Concerns\RecebeWebhookDaNotaas;
use Tests\TestCase;

/**
 * O envio que fica sem resposta (rede caiu, 30 s sem resposta, 5xx).
 *
 * Até 08/12/2026 a exceção subia: a tela dava 500, a nota ficava "Em emissão"
 * sem o id da Notaas e a reconciliação, que só consulta pelo id, nunca mais a
 * olhava. Quem emitia tendia a emitir de novo, e se o primeiro envio tivesse
 * chegado eram duas notas de verdade.
 *
 * Agora todo envio leva uma Idempotency-Key fixa da nota. Pela documentação
 * da Notaas, a mesma chave com o mesmo corpo devolve o invoiceId original
 * (idempotentReplay) sem emitir outra nota, então reenviar é seguro.
 */
class EnvioSemRespostaTest extends TestCase
{
    use RecebeWebhookDaNotaas, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Nenhuma requisição sem resposta falsa: chave real não existe aqui,
        // mas um pedido escapando do fake não pode nem tentar a rede.
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        EmissorFalso::esquecer();
        Cache::flush();
        parent::tearDown();
    }

    private function notaas(): NotaasEmissor
    {
        config(['fiscal.notaas.api_key' => 'chave-de-teste', 'fiscal.notaas.base_url' => 'https://api.notaas.test/v1']);

        return new NotaasEmissor;
    }

    /** Nota que ficou sem resposta no envio, com idade para a reconciliação. */
    private function semResposta(?string $idade = null, ?string $chave = 'notashelpflux-1-abcdefabcdef'): Nota
    {
        $nota = Nota::factory()->create(['status' => 'processando', 'id_no_emissor' => null]);
        $nota->forceFill([
            'chave_idempotencia' => $chave === null ? null : $chave.$nota->id,
            'created_at' => $idade ?? now()->subHour(),
        ])->save();

        return $nota;
    }

    public function test_o_envio_leva_uma_chave_fixa_da_nota(): void
    {
        Http::fake(['*/emitir' => Http::response(['invoiceId' => 'inv-1', 'status' => 'queued'], 202)]);
        $nota = Nota::factory()->create();
        $emissor = $this->notaas();

        $emissor->enviar($nota);
        $chave = $nota->fresh()->chave_idempotencia;

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_.:-]{8,255}$/', $chave);
        Http::assertSent(fn (Request $r) => $r->hasHeader('Idempotency-Key', $chave));

        // O segundo envio da mesma nota repete a mesma chave.
        $emissor->enviar($nota->fresh());
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $r) => $r->header('Idempotency-Key') === [$chave]);
        $this->assertSame($chave, $nota->fresh()->chave_idempotencia);
    }

    public function test_sem_resposta_a_nota_continua_em_emissao(): void
    {
        Http::fake(['*/emitir' => fn () => throw new ConnectionException('cURL error 28: Operation timed out')]);
        $nota = Nota::factory()->create();

        $retorno = $this->notaas()->enviar($nota);

        $this->assertSame(['status' => 'processando'], $retorno);
        $nota->refresh();
        $this->assertNull($nota->id_no_emissor);
        $this->assertNotNull($nota->chave_idempotencia, 'A chave é gravada antes do envio, para o reenvio usar a mesma.');
    }

    public function test_erro_do_servidor_da_notaas_nao_e_recusa_da_nota(): void
    {
        Http::fake(['*/emitir' => Http::response(['message' => 'Bad Gateway'], 502)]);

        $this->assertSame('processando', $this->notaas()->enviar(Nota::factory()->create())['status']);
    }

    public function test_o_replay_devolve_o_id_original(): void
    {
        Http::fake(['*/emitir' => Http::response(['invoiceId' => 'inv-original', 'idempotentReplay' => true, 'status' => 'queued'], 202)]);
        $nota = $this->semResposta();

        $this->notaas()->enviar($nota);

        $this->assertSame('inv-original', $nota->fresh()->id_no_emissor);
    }

    /**
     * O 409 diz que a Notaas já recebeu esta chave: a primeira nota pode
     * existir. Fechar como erro mandaria `nota.erro` ao SaaS e convidaria a
     * emitir de novo (revisão de 08/12/2026).
     */
    public function test_conflito_de_idempotencia_nao_fecha_a_nota(): void
    {
        Http::fake(['*/emitir' => Http::response(['message' => 'Conflict'], 409)]);

        $this->assertSame(['status' => 'processando'], $this->notaas()->enviar($this->semResposta()));
    }

    /** O reenvio manda o corpo do primeiro envio, mesmo que o perfil mude no meio. */
    public function test_o_reenvio_repete_o_corpo_do_primeiro_envio(): void
    {
        Http::fake(['*/emitir' => Http::sequence()
            ->pushFailedConnection()
            ->push(['invoiceId' => 'inv-1', 'idempotentReplay' => true], 202)]);
        $nota = Nota::factory()->create();
        $emissor = $this->notaas();

        $emissor->enviar($nota);
        Perfil::daEmpresa(Empresa::PRINCIPAL, 'nutricao')->update(['ibscbs_cst' => '999']);
        $emissor->enviar($nota->fresh());

        $corpos = Http::recorded()->map(fn ($par) => $par[0]->body())->all();
        $this->assertCount(2, $corpos);
        $this->assertSame($corpos[0], $corpos[1]);
        $this->assertStringNotContainsString('999', $corpos[1]);
    }

    /** A chave de API trocada é configuração: no reenvio, a primeira pode ter saído. */
    public function test_chave_de_api_recusada_no_reenvio_nao_fecha_a_nota(): void
    {
        Http::fake(['*/emitir' => Http::response(['message' => 'Unauthorized'], 401)]);

        $this->assertSame(['status' => 'processando'], $this->notaas()->enviar($this->semResposta()));
    }

    public function test_recusa_de_validacao_no_reenvio_fecha_como_erro(): void
    {
        Http::fake(['*/emitir' => Http::response(['message' => 'E0120 inscricao do prestador'], 400)]);

        $retorno = $this->notaas()->enviar($this->semResposta());

        $this->assertSame('erro', $retorno['status']);
        $this->assertStringContainsString('E0120', $retorno['erro']);
    }

    public function test_emissor_sem_chave_no_reenvio_nao_fecha_a_nota(): void
    {
        config(['fiscal.notaas.api_key' => null]);

        $this->assertSame(['status' => 'processando'], (new NotaasEmissor)->enviar($this->semResposta()));
    }

    /** O replay pode trazer o status atual sem número nem chave: o desfecho vem pela consulta. */
    public function test_o_replay_nao_fecha_a_nota_sem_numero(): void
    {
        Http::fake(['*/emitir' => Http::response(['invoiceId' => 'inv-1', 'idempotentReplay' => true, 'status' => 'issued'], 202)]);

        $this->assertSame(['status' => 'processando'], $this->notaas()->enviar($this->semResposta()));
    }

    /** Dois envios da mesma nota nunca saem juntos: o outro espera a trava. */
    public function test_com_outro_envio_em_andamento_ninguem_reenvia(): void
    {
        EmissorFalso::proibirEnvio();
        $nota = $this->semResposta();
        $trava = ReenviarNota::trava($nota);
        $trava->get();

        try {
            $this->artisan('notas:reconciliar')->assertSuccessful();

            $this->actingAs(User::factory()->create(['papel' => 'admin']))
                ->post(route('notas.verificar', $nota))
                ->assertSessionHas('erro', fn ($m) => str_contains($m, 'em andamento'));
        } finally {
            $trava->release();
        }

        $this->assertSame([], EmissorFalso::chavesEnviadas());
    }

    public function test_nota_que_passa_de_um_dia_sem_resposta_vai_para_o_log(): void
    {
        Log::spy();
        $this->semResposta(now()->subHours(24)->subMinutes(2)->toDateTimeString());

        $this->artisan('notas:reconciliar')->assertSuccessful();

        Log::shouldHaveReceived('error')->withArgs(fn ($mensagem) => str_contains($mensagem, 'há um dia'))->once();
    }

    public function test_a_reconciliacao_nao_roda_duas_vezes_ao_mesmo_tempo(): void
    {
        $evento = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'notas:reconciliar'));

        $this->assertTrue($evento->withoutOverlapping);
    }

    public function test_a_tela_nao_quebra_e_avisa_para_nao_emitir_de_novo(): void
    {
        EmissorFalso::ficarSemResposta();

        $this->actingAs(User::factory()->create(['papel' => 'admin']))
            ->post(route('notas.store'), [
                'perfil' => 'nutricao',
                'tomador_tipo' => 'pf',
                'tomador_documento' => '529.982.247-25',
                'tomador_nome' => 'Paciente Exemplo',
                'tomador_cidade' => 'Vitória',
                'tomador_uf' => 'ES',
                'local_prestacao_nome' => 'Vitória',
                'local_prestacao_ibge' => '3205309',
                'descricao' => 'Atendimentos nutricionais',
                'valor' => '300,00',
            ])
            ->assertRedirect(route('notas.index'))
            ->assertSessionHas('sucesso', fn ($m) => str_contains($m, 'não respondeu') && str_contains($m, 'Não emita de novo'));

        $nota = Nota::sole();
        $this->assertSame('processando', $nota->status);
        $this->assertNull($nota->id_no_emissor);
    }

    public function test_a_api_responde_a_nota_em_emissao(): void
    {
        EmissorFalso::ficarSemResposta();
        $chave = bin2hex(random_bytes(32));
        Aplicacao::factory()->create(['chave_hash' => Aplicacao::hashDaChave($chave)]);

        $this->postJson('/api/notas', [
            'referencia' => 'hed-10',
            'tomador' => [
                'tipo' => 'pj', 'documento' => '11.222.333/0001-81', 'nome' => 'Hotel Exemplo Ltda',
                'endereco' => ['cidade' => 'Vitória', 'uf' => 'ES'],
            ],
            'valor' => 99.90,
        ], ['x-api-key' => $chave])
            ->assertCreated()
            ->assertJsonPath('data.status', 'processando');
    }

    public function test_a_reconciliacao_reenvia_com_a_mesma_chave(): void
    {
        $nota = $this->semResposta();
        $chave = $nota->chave_idempotencia;

        $this->artisan('notas:reconciliar')
            ->expectsOutputToContain('reenviada')
            ->assertSuccessful();

        $nota->refresh();
        $this->assertSame([$chave], EmissorFalso::chavesEnviadas());
        $this->assertSame($chave, $nota->chave_idempotencia);
        $this->assertNotNull($nota->id_no_emissor);
        $this->assertSame('processando', $nota->status);
    }

    /** Nota de antes da chave: o primeiro envio saiu sem ela, e reenviar poderia duplicar. */
    public function test_nota_sem_chave_nao_e_reenviada(): void
    {
        EmissorFalso::proibirEnvio();
        $this->semResposta(chave: null);

        $this->artisan('notas:reconciliar')->assertSuccessful();

        $this->assertSame([], EmissorFalso::chavesEnviadas());
    }

    /** A Notaas não diz por quanto tempo guarda a chave: depois de um dia, reenviar já não é garantido. */
    public function test_nota_sem_resposta_ha_mais_de_um_dia_nao_e_reenviada(): void
    {
        EmissorFalso::proibirEnvio();
        $this->semResposta(now()->subHours(25)->toDateTimeString());

        $this->artisan('notas:reconciliar')->assertSuccessful();

        $this->assertSame([], EmissorFalso::chavesEnviadas());
    }

    public function test_nota_recem_enviada_espera_antes_do_reenvio(): void
    {
        EmissorFalso::proibirEnvio();
        $this->semResposta(now()->toDateTimeString());

        $this->artisan('notas:reconciliar')->assertSuccessful();

        $this->assertSame([], EmissorFalso::chavesEnviadas());
    }

    public function test_verificar_agora_reenvia_com_a_mesma_chave(): void
    {
        $nota = $this->semResposta();

        $this->actingAs(User::factory()->create(['papel' => 'admin']))
            ->post(route('notas.verificar', $nota))
            ->assertSessionHas('sucesso', fn ($m) => str_contains($m, 'recebeu a nota'));

        $this->assertSame([$nota->chave_idempotencia], EmissorFalso::chavesEnviadas());
        $this->assertNotNull($nota->refresh()->id_no_emissor);
    }

    public function test_a_lista_diz_que_o_emissor_nao_confirmou(): void
    {
        $this->semResposta();
        $this->semResposta(now()->subHours(25)->toDateTimeString());

        $this->actingAs(User::factory()->create(['papel' => 'admin']))
            ->get(route('notas.index'))
            ->assertSee('tenta de novo sozinha')
            ->assertSee('Confira no painel da Notaas antes de emitir de novo');
    }

    /**
     * Os eventos da Notaas não trazem a nossa referência (só invoiceId, chNFSe
     * e nNFSe), e duas origens podem usar a mesma: achar a nota por ela
     * fecharia a nota de outro SaaS.
     */
    public function test_o_webhook_nao_acha_nota_pela_referencia(): void
    {
        $nota = Nota::factory()->create(['origem' => 'treinaedu', 'referencia_externa' => 'inv-9', 'id_no_emissor' => null]);

        $this->webhookDaNotaas(['event' => 'nfse.issued', 'data' => [
            'invoiceId' => 'desconhecido', 'referencia' => 'inv-9', 'status' => 'issued', 'chNFSe' => '123',
        ]])->assertOk();

        $this->assertSame('processando', $nota->fresh()->status);
    }
}

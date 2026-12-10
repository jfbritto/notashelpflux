<?php

namespace Tests\Feature;

use App\Models\Aplicacao;
use App\Models\Nota;
use App\Models\User;
use App\Services\Emissor\EmissorFalso;
use App\Services\Emissor\NotaasEmissor;
use App\Services\FecharNota;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\RecebeWebhookDaNotaas;
use Tests\TestCase;

/**
 * O cancelamento que a prefeitura recusa, e o estado que não volta atrás.
 *
 * Pela documentação da Notaas (conferida em 08/12/2026), o cancelamento
 * indeferido devolve a nota a "issued", com cancelOutcome "rejected", e
 * dispara `nfse.error`. Até aqui esse `nfse.error` virava "erro" na nota: uma
 * NFS-e válida aparecia como "Não emitida" e o SaaS recebia `nota.erro`. Pela
 * reconciliação, a mesma recusa deixava a nota "aguardando confirmação" para
 * sempre, sem como pedir de novo.
 */
class CancelamentoRecusadoTest extends TestCase
{
    use RecebeWebhookDaNotaas, RefreshDatabase;

    private const MOTIVO_DA_RECUSA = 'E0840 prazo de cancelamento expirado';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        EmissorFalso::esquecer();
        Cache::flush();
        parent::tearDown();
    }

    private function comCancelamentoPedido(array $atributos = []): Nota
    {
        $nota = Nota::factory()->emitida()->create($atributos + [
            'id_no_emissor' => 'abc-'.fake()->unique()->numberBetween(1, 99999),
            'motivo_cancelamento' => 'Valor lançado errado na emissão',
        ]);
        $nota->forceFill(['cancelamento_solicitado_em' => now()->subHour()])->save();

        return $nota;
    }

    private function webhook(array $corpo)
    {
        return $this->webhookDaNotaas($corpo);
    }

    public function test_o_nfse_error_do_cancelamento_recusado_nao_desfaz_a_nota(): void
    {
        $nota = $this->comCancelamentoPedido();

        $this->webhook(['event' => 'nfse.error', 'data' => [
            'invoiceId' => $nota->id_no_emissor,
            'errorCode' => 'E0840',
            'errorMessage' => self::MOTIVO_DA_RECUSA,
        ]])->assertOk();

        $nota->refresh();
        $this->assertSame('emitida', $nota->status);
        $this->assertNull($nota->erro);
        $this->assertNull($nota->cancelamento_solicitado_em);
        $this->assertSame(self::MOTIVO_DA_RECUSA, $nota->cancelamento_recusado);
    }

    public function test_recusa_sem_motivo_nao_diz_erro_de_emissao(): void
    {
        $nota = $this->comCancelamentoPedido();

        $this->webhook(['event' => 'nfse.error', 'data' => ['invoiceId' => $nota->id_no_emissor]])->assertOk();

        $this->assertSame('O emissor recusou o cancelamento sem dizer o motivo.', $nota->refresh()->cancelamento_recusado);
    }

    /**
     * A Notaas reentrega por até 2 h, sem garantir a ordem: a recusa de um
     * pedido anterior não encerra o pedido feito depois dela.
     */
    public function test_recusa_de_um_pedido_anterior_nao_encerra_o_atual(): void
    {
        $nota = $this->comCancelamentoPedido();

        $this->webhook([
            'event' => 'nfse.error',
            'timestamp' => now()->subHours(2)->utc()->toIso8601String(),
            'data' => ['invoiceId' => $nota->id_no_emissor, 'errorMessage' => self::MOTIVO_DA_RECUSA],
        ])->assertOk();

        $nota->refresh();
        $this->assertNotNull($nota->cancelamento_solicitado_em);
        $this->assertNull($nota->cancelamento_recusado);
        $this->assertSame('emitida', $nota->status);
    }

    public function test_recusa_depois_do_pedido_encerra_o_pedido(): void
    {
        $nota = $this->comCancelamentoPedido();

        $this->webhook([
            'event' => 'nfse.error',
            'timestamp' => now()->utc()->toIso8601String(),
            'data' => ['invoiceId' => $nota->id_no_emissor, 'errorMessage' => self::MOTIVO_DA_RECUSA],
        ])->assertOk();

        $this->assertSame(self::MOTIVO_DA_RECUSA, $nota->refresh()->cancelamento_recusado);
    }

    public function test_o_saas_nao_recebe_nota_erro_pela_recusa_do_cancelamento(): void
    {
        Http::fake();
        Aplicacao::factory()->create(['origem' => 'hotelemdia']);
        $nota = $this->comCancelamentoPedido(['origem' => 'hotelemdia', 'referencia_externa' => 'hed-1']);

        $this->webhook(['event' => 'nfse.error', 'data' => [
            'invoiceId' => $nota->id_no_emissor,
            'errorMessage' => self::MOTIVO_DA_RECUSA,
        ]])->assertOk();

        Http::assertNothingSent();
    }

    public function test_a_reconciliacao_ve_a_recusa_e_para_de_esperar(): void
    {
        $nota = $this->comCancelamentoPedido();
        EmissorFalso::responderConsultaCom([
            'status' => 'emitida',
            'cancelamento' => 'recusado',
            'cancelamento_erro' => self::MOTIVO_DA_RECUSA,
        ]);

        $this->artisan('notas:reconciliar')
            ->expectsOutputToContain('cancelamento recusado')
            ->assertSuccessful();

        $nota->refresh();
        $this->assertSame('emitida', $nota->status);
        $this->assertNull($nota->cancelamento_solicitado_em);
        $this->assertSame(self::MOTIVO_DA_RECUSA, $nota->cancelamento_recusado);
    }

    public function test_cancelamento_em_analise_continua_esperando(): void
    {
        $nota = $this->comCancelamentoPedido();
        EmissorFalso::responderConsultaCom(['status' => 'emitida', 'cancelamento' => 'em_analise']);

        $this->artisan('notas:reconciliar')->assertSuccessful();

        $nota->refresh();
        $this->assertNotNull($nota->cancelamento_solicitado_em);
        $this->assertNull($nota->cancelamento_recusado);
    }

    public function test_verificar_agora_conta_a_recusa(): void
    {
        $nota = $this->comCancelamentoPedido();
        EmissorFalso::responderConsultaCom([
            'status' => 'emitida',
            'cancelamento' => 'recusado',
            'cancelamento_erro' => self::MOTIVO_DA_RECUSA,
        ]);

        $this->actingAs(User::factory()->create(['papel' => 'admin']))
            ->post(route('notas.verificar', $nota))
            ->assertSessionHas('erro', fn ($m) => str_contains($m, 'recusou o cancelamento') && str_contains($m, 'E0840'));

        $this->assertNull($nota->refresh()->cancelamento_solicitado_em);
    }

    public function test_a_lista_mostra_a_recusa_e_deixa_pedir_de_novo(): void
    {
        $nota = $this->comCancelamentoPedido();
        $nota->forceFill(['cancelamento_solicitado_em' => null, 'cancelamento_recusado' => self::MOTIVO_DA_RECUSA])->save();

        $this->actingAs(User::factory()->create(['papel' => 'admin']))
            ->get(route('notas.index'))
            ->assertSee('Cancelamento recusado: '.self::MOTIVO_DA_RECUSA)
            ->assertDontSee('aguardando confirmação')
            ->assertSee('Cancelar</button>', false);
    }

    public function test_pedir_de_novo_apaga_a_recusa_anterior(): void
    {
        $nota = $this->comCancelamentoPedido();
        $nota->forceFill(['cancelamento_solicitado_em' => null, 'cancelamento_recusado' => self::MOTIVO_DA_RECUSA])->save();

        $this->actingAs(User::factory()->create(['papel' => 'admin']))
            ->post(route('notas.cancelar', $nota), ['motivo' => 'Nota emitida em duplicidade para o cliente'])
            ->assertSessionHas('sucesso');

        $nota->refresh();
        $this->assertNotNull($nota->cancelamento_solicitado_em);
        $this->assertNull($nota->cancelamento_recusado);
    }

    /** Sem pedido de cancelamento nosso, o `nfse.error` de uma nota emitida não mexe em nada. */
    public function test_erro_tardio_sem_cancelamento_pedido_e_ignorado(): void
    {
        $nota = Nota::factory()->emitida()->create(['id_no_emissor' => 'abc-1']);

        app(FecharNota::class)->aplicar($nota, ['status' => 'erro', 'erro' => 'qualquer coisa']);

        $nota->refresh();
        $this->assertSame('emitida', $nota->status);
        $this->assertNull($nota->erro);
        $this->assertNull($nota->cancelamento_recusado);
    }

    /** Um `nfse.issued` reentregue depois do cancelamento não ressuscita a nota. */
    public function test_nota_cancelada_nao_volta_a_emitida(): void
    {
        Http::fake();
        Aplicacao::factory()->create(['origem' => 'hotelemdia']);
        $nota = Nota::factory()->create([
            'status' => 'cancelada', 'origem' => 'hotelemdia', 'referencia_externa' => 'hed-2', 'id_no_emissor' => 'abc-2',
        ]);

        $mudou = app(FecharNota::class)->aplicar($nota, ['status' => 'emitida', 'numero' => '999']);

        $this->assertFalse($mudou);
        $this->assertSame('cancelada', $nota->refresh()->status);
        Http::assertNothingSent();
    }

    /** Erro ainda pode virar documento: se o emissor diz que a nota saiu, ela existe. */
    public function test_nota_com_erro_pode_virar_emitida(): void
    {
        $nota = Nota::factory()->create(['status' => 'erro', 'erro' => 'falha', 'id_no_emissor' => 'abc-3']);

        $this->assertTrue(app(FecharNota::class)->aplicar($nota, ['status' => 'emitida', 'numero' => '999']));
        $this->assertSame('emitida', $nota->refresh()->status);
    }

    public function test_o_emissor_traduz_o_cancelamento_recusado_da_consulta(): void
    {
        config(['fiscal.notaas.api_key' => 'chave-de-teste', 'fiscal.notaas.base_url' => 'https://api.notaas.test/v1']);
        Http::fake(['*/invoices/*/status' => Http::response([
            'status' => 'issued',
            'chNFSe' => '32045592258063432000121000000000000126089909776545',
            'cancelOutcome' => 'rejected',
            'errorCode' => 'E0840',
            'errorMessage' => self::MOTIVO_DA_RECUSA,
        ], 200)]);

        $retorno = (new NotaasEmissor)->consultar('abc-1');

        $this->assertSame('emitida', $retorno['status']);
        $this->assertSame('recusado', $retorno['cancelamento']);
        $this->assertSame(self::MOTIVO_DA_RECUSA, $retorno['cancelamento_erro']);
        $this->assertArrayNotHasKey('erro', $retorno);
    }

    public function test_cancelamento_em_processamento_e_processando(): void
    {
        config(['fiscal.notaas.api_key' => 'chave-de-teste', 'fiscal.notaas.base_url' => 'https://api.notaas.test/v1']);
        Http::fake(['*/invoices/*/status' => Http::response(['status' => 'cancelling'], 200)]);

        $this->assertSame('processando', (new NotaasEmissor)->consultar('abc-1')['status']);
    }
}

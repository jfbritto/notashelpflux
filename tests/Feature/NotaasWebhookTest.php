<?php

namespace Tests\Feature;

use App\Models\Nota;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\Concerns\RecebeWebhookDaNotaas;
use Tests\TestCase;

class NotaasWebhookTest extends TestCase
{
    use RecebeWebhookDaNotaas, RefreshDatabase;

    public function test_assinatura_invalida_e_recusada(): void
    {
        $nota = Nota::factory()->create(['notaas_invoice_id' => 'abc-123']);

        $corpo = ['event' => 'nfse.issued', 'data' => ['invoiceId' => 'abc-123']];

        // Nos testes o Laravel desliga o CSRF sozinho: a exclusão da rota é
        // conferida no RotaDoWebhookSemCsrfTest, não aqui.
        $this->webhookDaNotaas($corpo, [
            'X-Notaas-Signature' => 'sha256='.hash_hmac('sha256', json_encode($corpo), 'segredo-errado'),
        ])->assertStatus(401);

        $this->assertSame('processando', $nota->fresh()->status);
    }

    /**
     * Sem segredo não há o que conferir, e até 08/12/2026 isso abria a porta:
     * qualquer POST com um invoiceId conhecido marcava a nota como emitida e
     * avisava o SaaS. Agora recusa, e a reconciliação busca o desfecho.
     */
    public function test_sem_segredo_configurado_o_webhook_recusa_tudo(): void
    {
        config(['fiscal.notaas.webhook_secret' => null]);
        Log::spy();
        $nota = Nota::factory()->create(['notaas_invoice_id' => 'abc-123']);
        $corpo = ['event' => 'nfse.issued', 'data' => ['invoiceId' => 'abc-123', 'chNFSe' => '123']];
        $json = json_encode($corpo);

        // Sem assinatura, e com a assinatura de uma chave vazia, que é o que
        // um segredo em branco daria.
        foreach ([[], ['HTTP_X_NOTAAS_SIGNATURE' => 'sha256='.hash_hmac('sha256', $json, '')]] as $servidor) {
            $this->call('POST', '/webhooks/notaas', [], [], [], $servidor + ['CONTENT_TYPE' => 'application/json'], $json)
                ->assertStatus(401);
        }

        $this->assertSame('processando', $nota->fresh()->status);
        Log::shouldHaveReceived('error')->withArgs(fn ($mensagem) => str_contains($mensagem, 'NOTAAS_WEBHOOK_SECRET'));
    }

    public function test_o_evento_de_emissao_fecha_a_nota_pelo_id_do_emissor(): void
    {
        $nota = Nota::factory()->create(['notaas_invoice_id' => 'abc-123']);
        $chave = '32045592258063432000121000000000006926121234567890';

        $corpo = ['event' => 'nfse.issued', 'data' => [
            'invoiceId' => 'abc-123',
            'status' => 'issued',
            'chNFSe' => $chave,
            'nNFSe' => 'NFS'.$chave,
            'pdfUrl' => 'https://storage.notaas.test/n.pdf',
        ]];

        $this->webhookDaNotaas($corpo)->assertOk();

        $nota->refresh();
        $this->assertSame('emitida', $nota->status);
        // No webhook o nNFSe é a chave com prefixo; o número sai de dentro dela.
        $this->assertSame('69', $nota->numero);
        $this->assertSame($chave, $nota->chave_acesso);
        $this->assertNotNull($nota->emitida_em);
    }

    /**
     * Chega depois da emissão, e às vezes duas vezes. Só anexa links: mexer no
     * status aqui faria a nota "reabrir" e avisar o cliente de novo.
     */
    public function test_documents_ready_anexa_links_e_nao_mexe_no_status(): void
    {
        $nota = Nota::factory()->emitida()->create(['notaas_invoice_id' => 'abc-123']);

        $this->webhookDaNotaas(['event' => 'nfse.documents_ready', 'data' => [
            'invoiceId' => 'abc-123', 'xmlUrl' => 'https://storage.notaas.test/n.xml',
        ]])->assertOk();

        $nota->refresh();
        $this->assertSame('emitida', $nota->status);
        $this->assertSame('https://storage.notaas.test/n.xml', $nota->xml_url);
    }

    /** Depender só do corpo ou só do header é apostar em qual eles mantêm. */
    public function test_o_tipo_do_evento_e_aceito_no_header(): void
    {
        $nota = Nota::factory()->create(['notaas_invoice_id' => 'abc-123']);

        $this->webhookDaNotaas(
            ['data' => ['invoiceId' => 'abc-123', 'errorMessage' => 'E0120']],
            ['X-Notaas-Event' => 'nfse.error'],
        )->assertOk();

        $this->assertSame('erro', $nota->fresh()->status);
    }

    /** Nota que não conhecemos não pode fazer o emissor reenfileirar para sempre. */
    public function test_nota_desconhecida_responde_ok(): void
    {
        $this->webhookDaNotaas(['event' => 'nfse.issued', 'data' => ['invoiceId' => 'nao-existe']])->assertOk();
    }
}

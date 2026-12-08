<?php

namespace Tests\Feature;

use App\Models\Nota;
use App\Services\Emissor\NotaasEmissor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class NotaasEmissorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Este é o único teste que instancia o emissor real, e ainda assim com
        // HTTP falso. A chave existe só para passar da checagem de configuração.
        config([
            'fiscal.notaas.api_key' => 'chave-de-teste',
            'fiscal.notaas.base_url' => 'https://api.notaas.test/v1',
        ]);
    }

    public function test_o_id_do_emissor_e_guardado_na_hora_do_envio(): void
    {
        Http::fake(['*/emitir' => Http::response(['invoiceId' => 'abc-123', 'status' => 'queued'], 202)]);
        $nota = Nota::factory()->create();

        $retorno = (new NotaasEmissor)->enviar($nota);

        $this->assertSame('processando', $retorno['status']);
        $this->assertSame('abc-123', $nota->fresh()->notaas_invoice_id);
    }

    public function test_falha_no_envio_devolve_erro_com_a_mensagem_do_emissor(): void
    {
        Http::fake(['*/emitir' => Http::response(['message' => 'E0120 inscricao do prestador'], 400)]);

        $retorno = (new NotaasEmissor)->enviar(Nota::factory()->create());

        $this->assertSame('erro', $retorno['status']);
        $this->assertStringContainsString('E0120', $retorno['erro']);
    }

    /**
     * O número do DANFSe não vem em campo próprio: está dentro da chave de
     * acesso. No webhook o nNFSe é a chave com o prefixo "NFS", e gravá-lo
     * como número fez os SaaS mostrarem 50 dígitos ao cliente.
     */
    public function test_o_numero_sai_de_dentro_da_chave(): void
    {
        $chave = '32045592258063432000121000000000006926121234567890';

        Http::fake(['*/invoices/*/status' => Http::response([
            'status' => 'issued',
            'chNFSe' => $chave,
            'nNFSe' => 'NFS'.$chave,
            'pdfUrl' => 'https://storage.notaas.test/n.pdf',
        ], 200)]);

        $retorno = (new NotaasEmissor)->consultar('abc-123');

        $this->assertSame('emitida', $retorno['status']);
        $this->assertSame('69', $retorno['numero']);
        $this->assertSame($chave, $retorno['chave_acesso']);
    }

    /**
     * Na consulta, o numeroNfe é o id da DPS com prefixo (série 01608 e o
     * número da DPS), e não o número da nota. Até 08/12/2026 era ele que ia
     * para o número.
     */
    public function test_o_id_da_dps_da_consulta_nao_vira_numero_nem_chave(): void
    {
        $chave = '32045592258063432000121000000000006926121234567890';

        Http::fake(['*/invoices/*/status' => Http::response([
            'status' => 'issued',
            'chNFSe' => $chave,
            'numeroNfe' => 'NFS'.'3204559'.'2'.'58063432000121'.'01608'.'000000000000041',
        ], 200)]);

        $retorno = (new NotaasEmissor)->consultar('abc-123');

        $this->assertSame('69', $retorno['numero']);
        $this->assertSame($chave, $retorno['chave_acesso']);
    }

    /** Sem chNFSe, a chave ainda é lida do nNFSe quando ele traz uma. */
    public function test_sem_chnfse_a_chave_vem_do_nnfse(): void
    {
        $chave = '32045592258063432000121000000000006926121234567890';

        Http::fake(['*/invoices/*/status' => Http::response([
            'status' => 'issued',
            'nNFSe' => 'NFS'.$chave,
        ], 200)]);

        $retorno = (new NotaasEmissor)->consultar('abc-123');

        $this->assertSame('69', $retorno['numero']);
        $this->assertSame($chave, $retorno['chave_acesso']);
    }

    /** Quando existe número curto de verdade, é ele que vale. */
    public function test_numero_curto_e_preferido_a_chave(): void
    {
        Http::fake(['*/invoices/*/status' => Http::response([
            'status' => 'issued',
            'chNFSe' => '32045592258063432000121000000000000126089909776545',
            'nNFSe' => '185',
        ], 200)]);

        $this->assertSame('185', (new NotaasEmissor)->consultar('abc-123')['numero']);
    }

    /** Número curto sem chave nacional: vale o número, e a chave fica vazia. */
    public function test_numero_curto_sem_chave(): void
    {
        Http::fake(['*/invoices/*/status' => Http::response([
            'status' => 'authorized',
            'numeroNfe' => 'NFS000999',
        ], 200)]);

        $retorno = (new NotaasEmissor)->consultar('abc-123');

        $this->assertSame('999', $retorno['numero']);
        $this->assertNull($retorno['chave_acesso']);
    }

    public function test_recusa_do_emissor_vira_erro_com_mensagem(): void
    {
        Http::fake(['*/invoices/*/status' => Http::response([
            'status' => 'rejected',
            'errorMessage' => 'E0037 municipio nao conveniado',
        ], 200)]);

        $retorno = (new NotaasEmissor)->consultar('abc-123');

        $this->assertSame('erro', $retorno['status']);
        $this->assertStringContainsString('E0037', $retorno['erro']);
    }

    /**
     * Consulta que falha na rede não pode virar "erro": erro é recusa fiscal, e
     * marcar assim faria a nota parar de ser reconciliada.
     */
    public function test_consulta_que_nao_responde_mantem_a_nota_processando(): void
    {
        Http::fake(['*/invoices/*/status' => Http::response([], 500)]);

        $this->assertSame('processando', (new NotaasEmissor)->consultar('abc-123')['status']);
    }

    public function test_sem_chave_configurada_nao_ha_emissao(): void
    {
        config(['fiscal.notaas.api_key' => null]);
        Http::preventStrayRequests();

        $this->assertSame('erro', (new NotaasEmissor)->enviar(Nota::factory()->create())['status']);
    }
}

<?php

namespace Tests\Feature\Nacional;

use App\Models\Nota;
use App\Models\User;
use App\Services\Emissor\Emissor;
use App\Services\Emissor\Emissores;
use App\Services\Emissor\EmissorFalso;
use App\Services\Emissor\Nacional\DocumentosDaNota;
use App\Services\Emissor\NacionalEmissor;
use App\Services\Emissor\NotaasEmissor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Qual gateway cada nota usa, e os documentos das notas do portal, que
 * passam a ser servidos daqui.
 */
class EmissoresTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_nota_nova_vai_pelo_gateway_configurado(): void
    {
        config(['fiscal.emissor' => 'nacional']);

        $this->assertSame('nacional', app(Emissores::class)->paraNovaNota(['tomador_tipo' => 'pj', 'tomador_documento' => '11.222.333/0001-81']));
        $this->assertSame('nacional', app(Emissores::class)->paraNovaNota(['tomador_tipo' => 'pf', 'tomador_documento' => '529.982.247-25']));
    }

    /** O leiaute 1.01 do portal só aceita CNPJ com dígitos (TSCNPJ). */
    public function test_cnpj_alfanumerico_vai_pela_notaas_enquanto_o_portal_esta_no_1_01(): void
    {
        config(['fiscal.emissor' => 'nacional']);

        $this->assertSame('notaas', app(Emissores::class)->paraNovaNota(['tomador_tipo' => 'pj', 'tomador_documento' => '12.ABC.345/01DE-35']));
    }

    /** Trocar de gateway depois de uma falha emitiria a nota duas vezes. */
    public function test_a_nota_segue_no_gateway_em_que_nasceu(): void
    {
        config(['fiscal.emissor' => 'nacional', 'fiscal.notaas.api_key' => 'chave-de-teste']);

        $this->assertInstanceOf(NotaasEmissor::class, app(Emissores::class)->para(Nota::factory()->make(['emissor' => 'notaas'])));
        $this->assertInstanceOf(NacionalEmissor::class, app(Emissores::class)->para(Nota::factory()->make(['emissor' => 'nacional'])));
    }

    /** Teste que emite nota de verdade é problema fiscal: o falso vence o gateway gravado. */
    public function test_o_emissor_falso_vence_o_gateway_gravado(): void
    {
        $this->assertSame('fake', config('fiscal.emissor'));

        $this->assertInstanceOf(EmissorFalso::class, app(Emissores::class)->para(Nota::factory()->make(['emissor' => 'nacional'])));
        $this->assertInstanceOf(Emissor::class, app(Emissores::class)->para(Nota::factory()->make(['emissor' => 'notaas'])));
    }

    public function test_os_avisos_mandam_conferir_no_painel_do_gateway_da_nota(): void
    {
        $this->assertSame('painel da Notaas', Nota::factory()->make(['emissor' => 'notaas'])->painelDoEmissor());
        $this->assertSame('Emissor Nacional (nfse.gov.br)', Nota::factory()->make(['emissor' => 'nacional'])->painelDoEmissor());
    }

    // ------------------------------------------------- documentos

    /**
     * Sem login: o link vai por e-mail ao cliente do SaaS, como os da
     * Notaas. A assinatura é o que impede chegar à nota de outro.
     */
    public function test_o_link_assinado_entrega_o_danfse_sem_login(): void
    {
        Storage::fake('local');
        $nota = Nota::factory()->emitida()->create(['emissor' => 'nacional']);
        $link = DocumentosDaNota::guardar($nota, 'pdf', "%PDF-1.4\n");

        $resposta = $this->get($link)->assertOk();

        $this->assertSame('application/pdf', $resposta->headers->get('Content-Type'));
        $this->assertStringStartsWith('inline', $resposta->headers->get('Content-Disposition'));
        $this->assertSame('noindex', $resposta->headers->get('X-Robots-Tag'));
        $this->assertSame("%PDF-1.4\n", $resposta->streamedContent());
    }

    public function test_o_xml_sai_como_anexo(): void
    {
        Storage::fake('local');
        $nota = Nota::factory()->emitida()->create(['emissor' => 'nacional']);

        $resposta = $this->get(DocumentosDaNota::guardar($nota, 'xml', '<NFSe/>'))->assertOk();

        $this->assertStringStartsWith('attachment', $resposta->headers->get('Content-Disposition'));
        $this->assertStringContainsString('nfse-1.xml', $resposta->headers->get('Content-Disposition'));
    }

    public function test_sem_assinatura_ou_com_outra_nota_nao_entrega(): void
    {
        Storage::fake('local');
        $nota = Nota::factory()->emitida()->create(['emissor' => 'nacional']);
        $outra = Nota::factory()->emitida()->create(['emissor' => 'nacional']);
        DocumentosDaNota::guardar($outra, 'pdf', "%PDF-1.4\n");
        $link = DocumentosDaNota::guardar($nota, 'pdf', "%PDF-1.4\n");

        $this->get(route('notas.documento', ['nota' => $nota->id, 'tipo' => 'pdf']))->assertForbidden();
        $this->get(str_replace("/documentos/{$nota->id}/", "/documentos/{$outra->id}/", $link))->assertForbidden();
        $this->actingAs(User::factory()->create(['papel' => 'admin']))
            ->get(route('notas.documento', ['nota' => $nota->id, 'tipo' => 'pdf']))->assertForbidden();
    }

    public function test_documento_que_nao_existe_e_404(): void
    {
        Storage::fake('local');
        $nota = Nota::factory()->emitida()->create(['emissor' => 'nacional']);

        $this->get(DocumentosDaNota::link($nota, 'pdf'))->assertNotFound();
    }
}

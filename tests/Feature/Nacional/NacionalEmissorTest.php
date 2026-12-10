<?php

namespace Tests\Feature\Nacional;

use App\Models\Empresa;
use App\Models\Nota;
use App\Models\User;
use App\Services\CancelarNota;
use App\Services\Emissor\Nacional\DocumentosDaNota;
use App\Services\Emissor\Nacional\DpsNacional;
use App\Services\Emissor\Nacional\SefinNacional;
use App\Services\Emissor\NacionalEmissor;
use App\Services\EmitirNota;
use App\Services\ReenviarNota;
use App\Support\Sequencia;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\FalaComPortalNacionalDeTeste;
use Tests\TestCase;

/**
 * O gateway do Portal Nacional contra uma Sefin simulada: emissão,
 * recusa, falta de resposta, reenvio, cancelamento e consulta. Nenhuma
 * requisição sai daqui (FalaComPortalNacionalDeTeste).
 */
class NacionalEmissorTest extends TestCase
{
    use FalaComPortalNacionalDeTeste;
    use RefreshDatabase;

    private const SEFIN = 'sefin.nacional.test/SefinNacional';

    private const SEFIN_101 = 'sefin101.nacional.test/SefinNacional';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->ligarPortalNacionalDeTeste();
        config(['fiscal.emissor' => 'nacional']);
    }

    protected function tearDown(): void
    {
        Cache::flush();
        parent::tearDown();
    }

    public function test_emite_e_guarda_o_xml_e_o_danfse(): void
    {
        $this->portal([
            'POST '.self::SEFIN.'/nfse' => Http::response($this->respostaDeEmissao(), 201),
        ]);

        $nota = $this->emitir();

        $this->assertSame('emitida', $nota->status);
        $this->assertSame('nacional', $nota->emissor);
        $this->assertSame(self::CHAVE_DE_TESTE, $nota->id_no_emissor);
        $this->assertSame(self::CHAVE_DE_TESTE, $nota->chave_acesso);
        $this->assertSame('7', $nota->numero);
        $this->assertSame(DpsNacional::id(Empresa::principal(), '00001', 1), $nota->chave_idempotencia);
        $this->assertSame($this->nfseDeTeste(), Storage::disk('local')->get("nfse/{$nota->id}.xml"));
        // O DANFSe sai do XML, aqui: a API do ADN está suspensa (NT 008), e
        // nenhuma rota dele existe nesta Sefin simulada.
        $this->assertStringStartsWith('%PDF-1.4', Storage::disk('local')->get("nfse/{$nota->id}.pdf"));
        $this->assertSame(DocumentosDaNota::link($nota, 'pdf'), $nota->pdf_url);
        $this->assertSame(DocumentosDaNota::link($nota, 'xml'), $nota->xml_url);

        // O que foi ao portal é o XML assinado gravado antes do envio.
        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && SefinNacional::descompactar($r['dpsXmlGZipB64']) === $nota->corpo_enviado);
        $this->assertStringContainsString('Id="'.$nota->chave_idempotencia.'"', $nota->corpo_enviado);
        $this->assertStringContainsString('<Signature xmlns="http://www.w3.org/2000/09/xmldsig#">', $nota->corpo_enviado);
    }

    /** A chave do 1.02 tem letras no código (a primeira da produção restrita, 09/12/2026). */
    public function test_a_chave_com_letras_do_1_02_fecha_a_nota(): void
    {
        $chave = '320455922580634320001210000000000001261200001S8802';
        $this->portal([
            'POST '.self::SEFIN.'/nfse' => Http::response($this->respostaDeEmissao($chave, '1'), 201),
        ]);

        $nota = $this->emitir();

        $this->assertSame('emitida', $nota->status);
        $this->assertSame($chave, $nota->id_no_emissor);
        $this->assertSame('1', $nota->numero);
    }

    /**
     * A nota de software que chega pela API só com cidade e UF sai com o
     * endereço da Receita na DPS: sem ele o portal recusa (E0239).
     */
    public function test_a_nota_de_software_da_api_sai_com_o_endereco_da_receita(): void
    {
        $this->portal([
            'GET brasilapi.com.br/api/cnpj/v1/11222333000181' => Http::response([
                'razao_social' => 'CLIENTE VELUNORA LTDA', 'logradouro' => 'RUA DAS FLORES', 'numero' => '10',
                'bairro' => 'PRAIA DO CANTO', 'municipio' => 'VITORIA', 'uf' => 'ES', 'cep' => '29055450',
                'codigo_municipio_ibge' => '3205309',
            ]),
            'POST '.self::SEFIN.'/nfse' => Http::response($this->respostaDeEmissao(), 201),
        ]);

        $nota = app(EmitirNota::class)->emitir(Arr::except(Nota::factory()->raw([
            'origem' => 'hotelemdia', 'referencia_externa' => 'cobranca-1', 'perfil' => 'software',
            'tomador_ibge' => null, 'tomador_bairro' => null, 'tomador_numero' => null,
        ]), 'status'));

        $this->assertSame('emitida', $nota->status);
        $this->assertSame('nacional', $nota->emissor);
        $this->assertSame('3205309', $nota->tomador_ibge);
        $this->assertStringContainsString('<endNac><cMun>3205309</cMun><CEP>29055450</CEP></endNac><xLgr>RUA DAS FLORES</xLgr><nro>10</nro><xBairro>PRAIA DO CANTO</xBairro>', $nota->corpo_enviado);
    }

    public function test_cada_dps_leva_o_proximo_numero_da_serie(): void
    {
        $this->portal([
            'POST '.self::SEFIN.'/nfse' => Http::sequence()
                ->push($this->respostaDeEmissao(), 201)
                ->push($this->respostaDeEmissao(Str::replaceLast('7890', '7891', self::CHAVE_DE_TESTE), '8'), 201),
        ]);

        $primeira = $this->emitir();
        $segunda = $this->emitir();

        $this->assertSame(DpsNacional::id(Empresa::principal(), '00001', 1), $primeira->chave_idempotencia);
        $this->assertSame(DpsNacional::id(Empresa::principal(), '00001', 2), $segunda->chave_idempotencia);
        $this->assertSame('8', $segunda->numero);
    }

    public function test_recusa_da_dps_fecha_como_erro_com_o_codigo(): void
    {
        $this->portal([
            'POST '.self::SEFIN.'/nfse' => Http::response($this->respostaDeRecusa('E0625', 'Alíquota não deve ser informada'), 400),
        ]);

        $nota = $this->emitir();

        $this->assertSame('erro', $nota->status);
        $this->assertSame('E0625: Alíquota não deve ser informada', $nota->erro);
        $this->assertNull($nota->id_no_emissor);
    }

    /**
     * A reserva do E0657 (10/12/2026): a nota que o 1.02 recusa porque o
     * município parametrizou retenção vai no 1.01, com outra DPS, gravada
     * antes do envio, e fica marcada com o leiaute.
     */
    public function test_e0657_no_1_02_vai_de_novo_no_1_01_com_outra_dps(): void
    {
        $this->ligarReserva();
        $this->portal([
            'POST '.self::SEFIN.'/nfse' => Http::response($this->respostaDeRecusa('E0657', 'A informação de retenção do ISSQN (tpRetISSQN) informada na DPS está em desacordo'), 400),
            'POST '.self::SEFIN_101.'/nfse' => Http::response($this->respostaDeEmissao(), 201),
        ]);

        $nota = $this->emitir();

        $this->assertSame('emitida', $nota->status);
        $this->assertSame(DpsNacional::RESERVA, $nota->leiaute);
        $this->assertSame(self::CHAVE_DE_TESTE, $nota->id_no_emissor);
        // A DPS recusada gastou o nº 1; a do 1.01 é a nº 2.
        $this->assertSame(DpsNacional::id(Empresa::principal(), '00001', 2), $nota->chave_idempotencia);
        $this->assertStringContainsString('versao="1.01"', $nota->corpo_enviado);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), self::SEFIN_101.'/nfse')
            && SefinNacional::descompactar($r['dpsXmlGZipB64']) === $nota->corpo_enviado);
        Http::assertSentCount(2);
    }

    /** No 1.01 a reserva não se repete: E0657 de novo fecha como erro. */
    public function test_e0657_tambem_no_1_01_fecha_como_erro_sem_laco(): void
    {
        $this->ligarReserva();
        $recusa = Http::response($this->respostaDeRecusa('E0657', 'Retenção em desacordo'), 400);
        $this->portal(['POST '.self::SEFIN.'/nfse' => $recusa, 'POST '.self::SEFIN_101.'/nfse' => $recusa]);

        $nota = $this->emitir();

        $this->assertSame('erro', $nota->status);
        $this->assertSame('E0657: Retenção em desacordo', $nota->erro);
        Http::assertSentCount(2);
    }

    /** Sem o endereço do 1.01 (a produção restrita) ou com a reserva desligada, o E0657 fica recusado. */
    public function test_sem_endereco_do_1_01_ou_com_a_reserva_desligada_o_e0657_fica(): void
    {
        $this->portal(['POST '.self::SEFIN.'/nfse' => Http::response($this->respostaDeRecusa('E0657', 'Retenção em desacordo'), 400)]);
        $this->assertSame('erro', $this->emitir()->status);

        $this->ligarReserva();
        config(['fiscal.nacional.reserva_no_e0657' => false]);
        $this->portal(['POST '.self::SEFIN.'/nfse' => Http::response($this->respostaDeRecusa('E0657', 'Retenção em desacordo'), 400)]);
        $nota = $this->emitir();

        $this->assertSame('erro', $nota->status);
        $this->assertSame(DpsNacional::VERSAO, $nota->leiaute);
        Http::assertSentCount(1);
    }

    /** Outra recusa não aciona a reserva: só o E0657. */
    public function test_outra_recusa_nao_vai_pela_reserva(): void
    {
        $this->ligarReserva();
        $this->portal(['POST '.self::SEFIN.'/nfse' => Http::response($this->respostaDeRecusa('E0625', 'Alíquota não deve ser informada'), 400)]);

        $nota = $this->emitir();

        $this->assertSame('erro', $nota->status);
        $this->assertSame(DpsNacional::VERSAO, $nota->leiaute);
        Http::assertSentCount(1);
    }

    /**
     * O caso da SAID-CARE (10/12/2026): a nota do TreinaEdu recusada com
     * E0657 antes da reserva existir. O master emite de novo, a nota nova
     * leva outro E0657 no 1.02 e sai pelo 1.01, com a referência do SaaS.
     */
    public function test_a_nota_recusada_antes_da_reserva_emite_de_novo_pelo_1_01(): void
    {
        $recusada = Nota::factory()->create([
            'origem' => 'treinaedu',
            'referencia_externa' => 'inv-7',
            'emissor' => 'nacional',
            'status' => 'erro',
            'erro' => 'E0657: Retenção em desacordo',
            'chave_idempotencia' => DpsNacional::id(Empresa::principal(), '00001', 1),
        ]);
        // A DPS da recusada gastou o nº 1 da série.
        Sequencia::proximo('dps:'.config('fiscal.nacional.ambiente').':'.config('fiscal.nacional.serie'));
        $this->ligarReserva();
        $this->portal([
            'POST '.self::SEFIN.'/nfse' => Http::response($this->respostaDeRecusa('E0657', 'Retenção em desacordo'), 400),
            'POST '.self::SEFIN_101.'/nfse' => Http::response($this->respostaDeEmissao(), 201),
        ]);

        $this->actingAs(User::factory()->create(['papel' => 'admin']))
            ->post(route('notas.emitir-de-novo', $recusada))
            ->assertSessionHas('sucesso', fn ($m) => str_contains($m, 'Nota emitida de novo (Portal Nacional)'));

        $nova = Nota::where('referencia_externa', 'inv-7')->sole();
        $this->assertSame('emitida', $nova->status);
        $this->assertSame('nacional', $nova->emissor);
        $this->assertSame(DpsNacional::RESERVA, $nova->leiaute);
        $this->assertSame(self::CHAVE_DE_TESTE, $nova->id_no_emissor);
        // Outras DPS, nunca a da recusada: a nº 2 no 1.02, a nº 3 no 1.01.
        $this->assertSame(DpsNacional::id(Empresa::principal(), '00001', 3), $nova->chave_idempotencia);
        $this->assertSame('inv-7#recusada-'.$recusada->id, $recusada->refresh()->referencia_externa);
        $this->assertSame('erro', $recusada->status);
        Http::assertSentCount(2);
    }

    /** A nota do 1.01 que ficou sem resposta é reenviada pelo endereço do 1.01, com o mesmo XML. */
    public function test_o_reenvio_da_nota_do_1_01_vai_pelo_endereco_dele(): void
    {
        $this->ligarReserva();
        $this->portal([
            'POST '.self::SEFIN.'/nfse' => Http::response($this->respostaDeRecusa('E0657', 'Retenção em desacordo'), 400),
            'POST '.self::SEFIN_101.'/nfse' => fn () => throw new ConnectionException('timeout'),
        ]);
        $nota = $this->emitir();
        $this->assertSame('processando', $nota->status);
        $corpo = $nota->corpo_enviado;

        $this->portal([
            'GET '.self::SEFIN_101.'/dps/*' => Http::response(['erro' => ['codigo' => 'E2404']], 404),
            'POST '.self::SEFIN_101.'/nfse' => Http::response($this->respostaDeEmissao(), 201),
        ]);
        $this->reconciliar();

        $this->assertSame('emitida', $nota->refresh()->status);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && SefinNacional::descompactar($r['dpsXmlGZipB64']) === $corpo);
    }

    public function test_a_nota_do_1_01_cancela_pelo_endereco_e_no_leiaute_dele(): void
    {
        $this->ligarReserva();
        $nota = $this->emitida(['leiaute' => DpsNacional::RESERVA]);
        $this->portal([
            'POST '.self::SEFIN_101.'/nfse/'.self::CHAVE_DE_TESTE.'/eventos' => Http::response(['eventoXmlGZipB64' => SefinNacional::compactar('<evento>ok</evento>')], 201),
        ]);

        $this->assertTrue(app(CancelarNota::class)->cancelar($nota, 'Serviço cobrado em duplicidade')['ok']);

        $this->assertSame('cancelada', $nota->refresh()->status);
        Http::assertSent(fn (Request $r) => str_contains(SefinNacional::descompactar($r['pedidoRegistroEventoXmlGZipB64']), 'versao="1.01"'));
    }

    /**
     * Na emissão manual, o admin escolhe o gateway (09/12/2026): com a
     * produção ainda na Notaas, a nota escolhida para o portal vai por ele,
     * fica gravada assim e sai autorizada na hora.
     */
    public function test_o_admin_escolhe_o_portal_nacional_na_tela(): void
    {
        config(['fiscal.emissor' => 'notaas']);
        $this->portal([
            'POST '.self::SEFIN.'/nfse' => Http::response($this->respostaDeEmissao(), 201),
        ]);

        $this->actingAs(User::factory()->create(['papel' => 'admin']))
            ->post(route('notas.store'), $this->formulario(['emissor' => 'nacional']))
            ->assertRedirect(route('notas.index'))
            ->assertSessionHas('sucesso', 'Nota emitida (Portal Nacional).');

        $nota = Nota::sole();
        $this->assertSame('nacional', $nota->emissor);
        $this->assertSame('emitida', $nota->status);
    }

    /** A recusa abre a lista nas não emitidas, onde a nota está. */
    public function test_a_recusa_na_tela_abre_a_lista_nas_nao_emitidas(): void
    {
        $this->portal([
            'POST '.self::SEFIN.'/nfse' => Http::response($this->respostaDeRecusa('E0625', 'Alíquota não deve ser informada'), 400),
        ]);

        $this->actingAs(User::factory()->create(['papel' => 'admin']))
            ->post(route('notas.store'), $this->formulario(['emissor' => 'nacional']))
            ->assertRedirect(route('notas.index', ['situacao' => 'erro']))
            ->assertSessionHas('sucesso', 'O emissor recusou a nota: E0625: Alíquota não deve ser informada');
    }

    /**
     * Escolhido o portal, o desenvolvimento sem endereço do tomador é
     * recusado na validação (E0239 seria certa), e não desviado em silêncio
     * para a Notaas. Nada sai.
     */
    public function test_o_portal_escolhido_sem_endereco_e_recusado_na_tela(): void
    {
        config(['fiscal.emissor' => 'notaas']);
        $this->portal([]);

        $this->actingAs(User::factory()->create(['papel' => 'admin']))
            ->post(route('notas.store'), $this->formulario([
                'emissor' => 'nacional',
                'perfil' => 'desenvolvimento',
                'tomador_cep' => '',
                'tomador_logradouro' => '',
                'tomador_bairro' => '',
                'tomador_ibge' => '',
            ]))
            ->assertSessionHasErrors(['tomador_cep', 'tomador_logradouro', 'tomador_bairro', 'tomador_ibge']);

        $this->assertSame(0, Nota::count());
        Http::assertNothingSent();
    }

    /**
     * Rede, 5xx e erro de certificado não são recusa da nota: ela fica em
     * processando, com a DPS guardada para o reenvio.
     */
    public function test_falha_que_nao_e_da_nota_deixa_em_processando(): void
    {
        foreach ([
            fn () => throw new ConnectionException('cURL error 28: Operation timed out'),
            Http::response('', 503),
            Http::response($this->respostaDeRecusa('E1206', 'Certificado revogado'), 400),
        ] as $resposta) {
            $this->portal(['POST '.self::SEFIN.'/nfse' => $resposta]);

            $nota = $this->emitir();

            $this->assertSame('processando', $nota->status);
            $this->assertNull($nota->erro);
            $this->assertNotNull($nota->chave_idempotencia);
            $this->assertNotNull($nota->corpo_enviado);
            $this->assertTrue($nota->aguardaReenvio());
        }
    }

    public function test_o_reenvio_pergunta_pela_dps_e_manda_o_mesmo_xml(): void
    {
        $this->portal(['POST '.self::SEFIN.'/nfse' => fn () => throw new ConnectionException('timeout')]);
        $nota = $this->emitir();
        $corpo = $nota->corpo_enviado;

        // Só os 42 números, como a Sefin exige (E2400 com o "DPS" na frente).
        $numeros = substr((string) $nota->chave_idempotencia, 3);
        $this->assertMatchesRegularExpression('/^\d{42}$/', $numeros);

        $this->portal([
            'GET '.self::SEFIN.'/dps/'.$numeros => Http::response(['erro' => ['codigo' => 'E2404']], 404),
            'POST '.self::SEFIN.'/nfse' => Http::response($this->respostaDeEmissao(), 201),
        ]);

        $this->assertTrue(app(ReenviarNota::class)->reenviar($nota));

        $nota->refresh();
        $this->assertSame('emitida', $nota->status);
        $this->assertSame($corpo, $nota->corpo_enviado);
        $enviados = Http::recorded()->map(fn ($par) => $par[0]->method().' '.parse_url($par[0]->url(), PHP_URL_PATH))->all();
        $this->assertSame('GET /SefinNacional/dps/'.$numeros, $enviados[0]);
        $this->assertSame('POST /SefinNacional/nfse', $enviados[1]);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && SefinNacional::descompactar($r['dpsXmlGZipB64']) === $corpo);
    }

    /** O primeiro envio gerou a nota e a resposta se perdeu: o reenvio só a busca. */
    public function test_o_reenvio_acha_a_nota_que_a_dps_gerou_sem_emitir_de_novo(): void
    {
        $this->portal(['POST '.self::SEFIN.'/nfse' => fn () => throw new ConnectionException('timeout')]);
        $nota = $this->emitir();

        $this->portal([
            'GET '.self::SEFIN.'/dps/*' => Http::response(['chaveAcesso' => self::CHAVE_DE_TESTE]),
            'GET '.self::SEFIN.'/nfse/'.self::CHAVE_DE_TESTE => Http::response(['nfseXmlGZipB64' => SefinNacional::compactar($this->nfseDeTeste())]),
        ]);

        $this->assertTrue(app(ReenviarNota::class)->reenviar($nota));

        $nota->refresh();
        $this->assertSame('emitida', $nota->status);
        $this->assertSame(self::CHAVE_DE_TESTE, $nota->id_no_emissor);
        $this->assertNotNull($nota->pdf_url);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
    }

    public function test_dps_repetida_busca_a_nota_que_ela_gerou(): void
    {
        $this->portal([
            'POST '.self::SEFIN.'/nfse' => Http::response($this->respostaDeRecusa('E0014', 'DPS já utilizada'), 400),
            'GET '.self::SEFIN.'/dps/*' => Http::response(['chaveAcesso' => self::CHAVE_DE_TESTE]),
            'GET '.self::SEFIN.'/nfse/*' => Http::response(['nfseXmlGZipB64' => SefinNacional::compactar($this->nfseDeTeste())]),
        ]);

        $nota = $this->emitir();

        $this->assertSame('emitida', $nota->status);
        $this->assertSame('7', $nota->numero);
    }

    public function test_sem_certificado_o_primeiro_envio_e_erro_e_nenhum_numero_e_gasto(): void
    {
        Http::fake();
        config(['fiscal.nacional.certificado' => '']);

        $nota = $this->emitir();

        $this->assertSame('erro', $nota->status);
        $this->assertStringContainsString('não configurado', $nota->erro);
        $this->assertNull($nota->chave_idempotencia);
        $this->assertDatabaseCount('sequencias', 0);
        Http::assertNothingSent();
    }

    /** O reenvio que perde o certificado no caminho espera: a DPS pode ter gerado nota. */
    public function test_sem_certificado_o_reenvio_continua_em_processando(): void
    {
        Http::fake();
        config(['fiscal.nacional.certificado' => '']);
        $nota = Nota::factory()->create(['emissor' => 'nacional', 'chave_idempotencia' => DpsNacional::id(Empresa::principal(), '00001', 9)]);

        $this->assertSame(['status' => 'processando'], app(NacionalEmissor::class)->enviar($nota));
        Http::assertNothingSent();
    }

    public function test_certificado_de_outro_cnpj_ou_vencido_nao_emite(): void
    {
        Http::fake();

        $this->usarCertificadoDeTeste('11222333000181');
        $this->assertStringContainsString('outro CNPJ', $this->emitir()->erro);

        // Um dia de validade, e o relógio dois dias à frente.
        $this->usarCertificadoDeTeste(Empresa::principal()->cnpj, dias: 1);
        $this->travel(2)->days();
        $this->assertStringContainsString('venceu', $this->emitir()->erro);

        Http::assertNothingSent();
    }

    /**
     * Sem o XML não há DANFSe: a nota emitida cuja resposta veio sem o XML (e
     * cuja consulta falhou) ganha os dois na reconciliação, como o PDF
     * atrasado da Notaas.
     */
    public function test_sem_o_xml_o_danfse_vem_depois_pela_reconciliacao(): void
    {
        $this->portal([
            'POST '.self::SEFIN.'/nfse' => Http::response(['chaveAcesso' => self::CHAVE_DE_TESTE], 201),
            'GET '.self::SEFIN.'/nfse/*' => Http::response('', 502),
        ]);
        $nota = $this->emitir();

        $this->assertSame('emitida', $nota->status);
        $this->assertNull($nota->xml_url);
        $this->assertNull($nota->pdf_url);

        $this->portal([
            'GET '.self::SEFIN.'/nfse/*/eventos/101101/1' => Http::response(['erro' => ['codigo' => 'E404']], 404),
            'GET '.self::SEFIN.'/nfse/*' => Http::response(['nfseXmlGZipB64' => SefinNacional::compactar($this->nfseDeTeste())]),
        ]);
        $this->reconciliar();

        $this->assertSame(DocumentosDaNota::link($nota, 'pdf'), $nota->refresh()->pdf_url);
        $this->assertStringStartsWith('%PDF-1.4', Storage::disk('local')->get("nfse/{$nota->id}.pdf"));
        $this->assertSame('emitida', $nota->status);
    }

    public function test_cancela_e_guarda_o_evento(): void
    {
        $nota = $this->emitida();
        $this->portal([
            'POST '.self::SEFIN.'/nfse/'.self::CHAVE_DE_TESTE.'/eventos' => Http::response(['eventoXmlGZipB64' => SefinNacional::compactar('<evento>ok</evento>')], 201),
        ]);

        $resultado = app(CancelarNota::class)->cancelar($nota, 'Serviço cobrado em duplicidade');

        $this->assertTrue($resultado['ok']);
        $this->assertSame('cancelada', $nota->refresh()->status);
        $this->assertSame('<evento>ok</evento>', Storage::disk('local')->get("nfse/{$nota->id}.cancelamento.xml"));
        $this->assertDanfseCancelado($nota);
        Http::assertSent(function (Request $r) {
            $pedido = SefinNacional::descompactar($r['pedidoRegistroEventoXmlGZipB64']);

            return str_contains($pedido, 'Id="PRE'.self::CHAVE_DE_TESTE.'101101"')
                && str_contains($pedido, '<xMotivo>Serviço cobrado em duplicidade</xMotivo>');
        });
    }

    public function test_cancelamento_recusado_mostra_o_motivo_e_a_nota_segue_emitida(): void
    {
        $nota = $this->emitida();
        $this->portal([
            'POST '.self::SEFIN.'/nfse/*/eventos' => Http::response(['erro' => ['codigo' => 'E0840', 'descricao' => 'Prazo de cancelamento expirado']], 400),
            'GET '.self::SEFIN.'/nfse/*/eventos/101101/1' => Http::response(['erro' => ['codigo' => 'E404']], 404),
        ]);

        $resultado = app(CancelarNota::class)->cancelar($nota, 'Serviço cobrado em duplicidade');

        $this->assertFalse($resultado['ok']);
        $this->assertStringContainsString('E0840: Prazo de cancelamento expirado', $resultado['mensagem']);
        $this->assertStringNotContainsString('Notaas', $resultado['mensagem']);
        $this->assertSame('emitida', $nota->refresh()->status);
    }

    public function test_motivo_curto_nem_chega_ao_portal(): void
    {
        Http::fake();

        $retorno = app(NacionalEmissor::class)->cancelar(self::CHAVE_DE_TESTE, 'duplicada');

        $this->assertSame('erro', $retorno['status']);
        $this->assertStringContainsString('15 caracteres', $retorno['erro']);
        Http::assertNothingSent();
    }

    /** Sem resposta, não se sabe se o evento entrou: a reconciliação pergunta. */
    public function test_cancelamento_sem_resposta_e_confirmado_pela_reconciliacao(): void
    {
        $nota = $this->emitida();
        $this->portal(['POST '.self::SEFIN.'/nfse/*/eventos' => fn () => throw new ConnectionException('timeout')]);

        $this->assertTrue(app(CancelarNota::class)->cancelar($nota, 'Serviço cobrado em duplicidade')['ok']);
        $this->assertNotNull($nota->refresh()->cancelamento_solicitado_em);

        $this->portal(['GET '.self::SEFIN.'/nfse/*/eventos/101101/1' => Http::response(['eventoXmlGZipB64' => SefinNacional::compactar('<evento/>')])]);
        $this->reconciliar();

        $this->assertSame('cancelada', $nota->refresh()->status);
        $this->assertDanfseCancelado($nota);
    }

    /** O pedido sem resposta que não virou evento não chegou: o botão Cancelar volta. */
    public function test_cancelamento_que_nao_chegou_ao_portal_libera_novo_pedido(): void
    {
        $nota = $this->emitida(['cancelamento_solicitado_em' => now()]);
        $this->portal(['GET '.self::SEFIN.'/nfse/*/eventos/101101/1' => Http::response(['erro' => ['codigo' => 'E404']], 404)]);

        $this->reconciliar();

        $nota->refresh();
        $this->assertSame('emitida', $nota->status);
        $this->assertNull($nota->cancelamento_solicitado_em);
        $this->assertStringContainsString('não chegou ao Portal Nacional', $nota->cancelamento_recusado);
    }

    /**
     * O PDF da nota cancelada é gerado de novo, no mesmo link, com a marca
     * d'água: a única transparência do DANFSe (ExtGState).
     */
    private function assertDanfseCancelado(Nota $nota): void
    {
        $pdf = Storage::disk('local')->get("nfse/{$nota->id}.pdf");
        $this->assertStringStartsWith('%PDF-1.4', $pdf);
        $this->assertStringContainsString('/ExtGState', $pdf);
    }

    /** O endereço do 1.01, que na vida real só a produção tem. */
    private function ligarReserva(): void
    {
        config(['fiscal.nacional.enderecos.producao_restrita.sefin_101' => 'https://'.self::SEFIN_101]);
    }

    /** A rodada da reconciliação, passada a espera dela pelo webhook (30 min). */
    private function reconciliar(): void
    {
        $this->travel(31)->minutes();
        $this->artisan('notas:reconciliar')->assertSuccessful();
    }

    /** @return array<string, mixed> o formulário da emissão manual */
    private function formulario(array $extra = []): array
    {
        return array_merge(Arr::only(Nota::factory()->raw(), [
            'perfil', 'tomador_tipo', 'tomador_documento', 'tomador_nome', 'tomador_email', 'tomador_cep',
            'tomador_logradouro', 'tomador_numero', 'tomador_bairro', 'tomador_cidade', 'tomador_uf',
            'tomador_ibge', 'local_prestacao_nome', 'local_prestacao_ibge', 'descricao', 'valor',
        ]), $extra);
    }

    private function emitir(): Nota
    {
        return app(EmitirNota::class)->emitir(Arr::except(Nota::factory()->raw(), 'status'));
    }

    /** @param  array<string, mixed>  $atributos */
    private function emitida(array $atributos = []): Nota
    {
        $nota = Nota::factory()->emitida()->create($atributos + [
            'emissor' => 'nacional',
            'id_no_emissor' => self::CHAVE_DE_TESTE,
            'chave_acesso' => self::CHAVE_DE_TESTE,
        ]);
        DocumentosDaNota::guardar($nota, 'xml', $this->nfseDeTeste());
        DocumentosDaNota::guardar($nota, 'pdf', $this->pdfDeTeste());

        return $nota;
    }

    /**
     * A Sefin simulada: "MÉTODO host/caminho" com curinga. Pedido sem rota
     * falha o teste, em vez de cair numa resposta vazia.
     *
     * @param  array<string, mixed>  $rotas
     */
    private function portal(array $rotas): void
    {
        // Cada chamada troca a Sefin inteira: o fake anterior não vale mais.
        Http::swap(new Factory);
        Http::preventStrayRequests();

        Http::fake(function (Request $pedido, array $opcoes) use ($rotas) {
            $endereco = parse_url($pedido->url(), PHP_URL_HOST).parse_url($pedido->url(), PHP_URL_PATH);

            foreach ($rotas as $rota => $resposta) {
                [$metodo, $padrao] = explode(' ', $rota, 2);

                if ($pedido->method() === $metodo && Str::is($padrao, $endereco)) {
                    return is_callable($resposta) ? $resposta($pedido, $opcoes) : $resposta;
                }
            }

            $this->fail("Pedido ao portal sem resposta simulada: {$pedido->method()} {$endereco}");
        });
    }
}

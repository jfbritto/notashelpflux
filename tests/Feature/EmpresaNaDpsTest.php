<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Nota;
use App\Services\Emissor\Nacional\DpsNacional;
use App\Services\Emissor\Nacional\PedidoDeCancelamento;
use App\Services\Emissor\PayloadDaNota;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A regressão da fase 1 do multiempresa (seção 4 do desenho): o emitente
 * saiu do config/fiscal.php para a empresa nº 1, e nenhuma nota da HelpFlux
 * pode mudar. Os gabaritos em tests/Fixtures/dps foram gravados com o código
 * de antes da troca (10/12/2026), e a DPS de hoje, antes da assinatura, tem
 * de sair igual a eles, byte a byte.
 *
 * O mesmo vale para o corpo da Notaas (tests/Fixtures/notaas), gravado antes
 * de os perfis saírem do config para o banco (fase 2, 10/12/2026): é o JSON
 * exato que o NotaasEmissor manda, com as mesmas opções do json_encode.
 *
 * Para gravar de novo (só se a DPS mudar de propósito, com o porquê no
 * commit): GRAVAR_GABARITOS=1 php artisan test --filter=EmpresaNaDpsTest
 */
class EmpresaNaDpsTest extends TestCase
{
    use RefreshDatabase;

    private const AGORA = '2026-12-10 12:00:00';

    private const CHAVE = '32045592258063432000121000000000007926120187578805';

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function notas(): array
    {
        $endereco = [
            'tomador_tipo' => 'pj', 'tomador_documento' => '11222333000181', 'tomador_nome' => 'Velunora Hotéis Ltda',
            'tomador_email' => 'financeiro@velunora.test', 'tomador_cep' => '29055450',
            'tomador_logradouro' => 'Rua Exemplo', 'tomador_numero' => '78', 'tomador_complemento' => 'Sala 2',
            'tomador_bairro' => 'Praia do Canto', 'tomador_cidade' => 'Vitória', 'tomador_uf' => 'ES',
            'tomador_ibge' => '3205309',
        ];

        return [
            'software no 1.02' => [$endereco + ['origem' => 'treinaedu', 'referencia_externa' => 'inv-1', 'perfil' => 'software', 'descricao' => 'Assinatura mensal & suporte <anual>', 'valor' => 300], DpsNacional::VERSAO],
            'software no 1.01' => [$endereco + ['origem' => 'treinaedu', 'referencia_externa' => 'inv-2', 'perfil' => 'software', 'descricao' => 'Assinatura mensal', 'valor' => 300], DpsNacional::RESERVA],
            'desenvolvimento para CPF' => [[
                'perfil' => 'desenvolvimento', 'tomador_tipo' => 'pf', 'tomador_documento' => '52998224725',
                'tomador_nome' => 'Cliente Velunora', 'tomador_email' => null, 'tomador_cep' => null,
                'tomador_logradouro' => null, 'tomador_numero' => null, 'tomador_complemento' => null,
                'tomador_bairro' => null, 'tomador_cidade' => null, 'tomador_uf' => null, 'tomador_ibge' => null,
                'descricao' => 'Desenvolvimento de sistema', 'valor' => 1.00,
            ], DpsNacional::VERSAO],
            'nutrição no 1.02' => [$endereco + ['perfil' => 'nutricao', 'descricao' => 'Atendimentos nutricionais', 'valor' => 1234.5], DpsNacional::VERSAO],
            'nutrição no 1.01' => [$endereco + ['perfil' => 'nutricao', 'descricao' => 'Atendimentos nutricionais', 'valor' => 1234.5], DpsNacional::RESERVA],
        ];
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function corposDaNotaas(): array
    {
        return array_map(fn (array $caso) => [$caso[0]], array_filter(
            self::notas(),
            fn (string $caso) => ! str_ends_with($caso, '1.01'),
            ARRAY_FILTER_USE_KEY,
        ));
    }

    #[DataProvider('corposDaNotaas')]
    public function test_o_corpo_da_notaas_da_helpflux_nao_muda(array $atributos): void
    {
        $nota = Nota::factory()->create($atributos + ['competencia' => '2026-12']);

        $corpo = json_encode(
            app(PayloadDaNota::class)->montar($nota),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );

        $this->confere('notaas/'.$this->nomeDoGabarito(str_replace(' no 1.02', '', $this->dataName())).'.json', $corpo);
    }

    #[DataProvider('notas')]
    public function test_a_dps_da_helpflux_nao_muda(array $atributos, string $leiaute): void
    {
        $this->travelTo(CarbonImmutable::parse(self::AGORA, DpsNacional::FUSO));
        $nota = Nota::factory()->create($atributos + ['competencia' => '2026-12']);

        $xml = app(DpsNacional::class)->montar($nota, '00001', 7, 1, now(), $leiaute);

        $this->confere('dps/'.$this->nomeDoGabarito($this->dataName()).'.xml', $xml);
    }

    /** @return array<string, array{0: string}> */
    public static function leiautes(): array
    {
        return ['1.02' => [DpsNacional::VERSAO], '1.01' => [DpsNacional::RESERVA]];
    }

    #[DataProvider('leiautes')]
    public function test_o_pedido_de_cancelamento_da_helpflux_nao_muda(string $leiaute): void
    {
        $xml = app(PedidoDeCancelamento::class)->montar(
            Empresa::principal(),
            self::CHAVE, 'Serviço cobrado em duplicidade', 1, CarbonImmutable::parse(self::AGORA, DpsNacional::FUSO), $leiaute
        );

        $this->confere("dps/cancelamento-{$leiaute}.xml", $xml);
    }

    public function test_o_id_da_dps_da_helpflux_nao_muda(): void
    {
        $this->assertSame('DPS320455925806343200012100001000000000000007', DpsNacional::id(Empresa::principal(), '00001', 7));
    }

    private function nomeDoGabarito(string $caso): string
    {
        return strtr(mb_strtolower($caso), [' ' => '-', 'ç' => 'c', 'ã' => 'a', '.' => '']);
    }

    private function confere(string $gabarito, string $conteudo): void
    {
        $arquivo = base_path("tests/Fixtures/{$gabarito}");

        if (env('GRAVAR_GABARITOS')) {
            @mkdir(dirname($arquivo), 0755, true);
            file_put_contents($arquivo, $conteudo);
            $this->markTestIncomplete("Gabarito gravado: {$gabarito}");
        }

        $this->assertFileExists($arquivo);
        $this->assertSame(file_get_contents($arquivo), $conteudo);
    }
}

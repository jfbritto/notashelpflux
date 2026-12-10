<?php

namespace Tests\Feature;

use App\Models\Nota;
use App\Models\User;
use App\Support\ChaveDeAcesso;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * O número da nota é o "Número da NFS-e" do DANFSe, que está dentro da chave
 * de acesso. Até 08/12/2026 o número gravado era a chave inteira ou o id da
 * DPS, e os SaaS mostravam isso ao cliente.
 */
class NumeroDaNotaTest extends TestCase
{
    use RefreshDatabase;

    /** Município, ambiente, inscrição, número (69), ano e mês, código e DV. */
    private const CHAVE = '3204559'.'2'.'2'.'58063432000121'.'0000000000069'.'2612'.'123456789'.'0';

    private const ID_DA_DPS = '3204559'.'2'.'58063432000121'.'01608'.'000000000000041';

    public function test_o_numero_esta_nas_posicoes_24_a_36_da_chave(): void
    {
        $this->assertSame('69', ChaveDeAcesso::numero(self::CHAVE));
        $this->assertSame('1', ChaveDeAcesso::numero('32045592258063432000121000000000000126089909776545'));
    }

    /** O emitente com CNPJ alfanumérico (IN RFB 2.229/2024) também tem chave. */
    public function test_a_chave_aceita_o_cnpj_alfanumerico_do_emitente(): void
    {
        $this->assertSame('69', ChaveDeAcesso::numero('3204559'.'2'.'2'.'12ABC34501DE35'.'0000000000069'.'2612'.'123456789'.'0'));
    }

    /** A primeira chave do 1.02 (produção restrita, 09/12/2026): o código tem letras. */
    public function test_a_chave_do_leiaute_1_02_tem_letras_no_codigo(): void
    {
        $this->assertSame('1', ChaveDeAcesso::numero('320455922580634320001210000000000001261200001S8802'));
    }

    public function test_o_que_nao_e_chave_nacional_nao_tem_numero(): void
    {
        $this->assertNull(ChaveDeAcesso::numero(null));
        $this->assertNull(ChaveDeAcesso::numero(self::ID_DA_DPS));
        $this->assertNull(ChaveDeAcesso::numero('123'));
        $this->assertNull(ChaveDeAcesso::numero('NFS'.self::CHAVE));
    }

    private function migrar(): void
    {
        (require database_path('migrations/2026_12_08_150000_numero_curto_nas_notas_emitidas.php'))->up();
    }

    /** As notas antigas: a chave no número, ou o id da DPS no número. */
    public function test_a_migracao_corrige_o_numero_das_notas_antigas(): void
    {
        $chaveNoNumero = Nota::factory()->emitida()->create(['numero' => self::CHAVE, 'chave_acesso' => self::CHAVE]);
        $dpsNoNumero = Nota::factory()->emitida()->create(['numero' => self::ID_DA_DPS, 'chave_acesso' => self::CHAVE]);
        $soNoNumero = Nota::factory()->emitida()->create(['numero' => self::CHAVE, 'chave_acesso' => null]);
        $semChave = Nota::factory()->emitida()->create(['numero' => self::ID_DA_DPS, 'chave_acesso' => self::ID_DA_DPS]);
        $processando = Nota::factory()->create(['numero' => null, 'chave_acesso' => null]);
        $antes = $chaveNoNumero->updated_at;

        $this->travel(1)->hours();
        $this->migrar();

        $this->assertSame(['69', self::CHAVE], [$chaveNoNumero->fresh()->numero, $chaveNoNumero->fresh()->chave_acesso]);
        $this->assertSame(['69', self::CHAVE], [$dpsNoNumero->fresh()->numero, $dpsNoNumero->fresh()->chave_acesso]);
        $this->assertSame(['69', self::CHAVE], [$soNoNumero->fresh()->numero, $soNoNumero->fresh()->chave_acesso]);
        // Sem chave nacional em lugar nenhum, não há de onde tirar o número.
        $this->assertSame(self::ID_DA_DPS, $semChave->fresh()->numero);
        $this->assertNull($processando->fresh()->numero);
        // Correção de dado, não desfecho novo: a data não muda.
        $this->assertEquals($antes, $chaveNoNumero->fresh()->updated_at);
    }

    public function test_a_migracao_pode_rodar_de_novo(): void
    {
        $nota = Nota::factory()->emitida()->create(['numero' => self::CHAVE, 'chave_acesso' => self::CHAVE]);

        $this->migrar();
        $this->migrar();

        $this->assertSame('69', $nota->fresh()->numero);
    }

    public function test_a_lista_mostra_o_numero_da_nota_emitida(): void
    {
        Nota::factory()->emitida()->create(['numero' => '69', 'chave_acesso' => self::CHAVE]);
        // Nota antiga que a migração não alcançou: o número comprido fica fora.
        Nota::factory()->emitida()->create(['numero' => self::ID_DA_DPS, 'chave_acesso' => self::ID_DA_DPS]);

        $this->actingAs(User::factory()->create(['papel' => 'admin']))
            ->get(route('notas.index'))
            ->assertOk()
            ->assertSee('nº 69')
            ->assertDontSee(self::ID_DA_DPS);
    }
}

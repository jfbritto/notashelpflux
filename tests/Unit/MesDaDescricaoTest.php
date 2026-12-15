<?php

namespace Tests\Unit;

use App\Support\MesDaDescricao;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A nota de novembro copiada em dezembro (salvo quando o caso diz outro
 * mês). O que não é o mês da nota nem o anterior não pode mudar: o texto
 * sai num documento fiscal.
 */
class MesDaDescricaoTest extends TestCase
{
    public static function queAndam(): array
    {
        return [
            'nome e barra' => ['Desenvolvimento, novembro/2026', 'Desenvolvimento, dezembro/2026'],
            'por extenso' => ['Serviços de novembro de 2026', 'Serviços de dezembro de 2026'],
            'só o espaço' => ['Competência Novembro 2026', 'Competência Dezembro 2026'],
            'maiúsculas' => ['REF. NOVEMBRO/2026', 'REF. DEZEMBRO/2026'],
            'abreviado' => ['Ref. nov/26', 'Ref. dez/26'],
            'abreviado com o ano inteiro' => ['Nov/2026', 'Dez/2026'],
            'numérico' => ['Referente a 11/2026', 'Referente a 12/2026'],
            'o mês anterior, cobrado depois' => ['Horas de outubro/2026', 'Horas de novembro/2026'],
            'os dois meses' => ['Horas de outubro e novembro de 2026', 'Horas de novembro e dezembro de 2026'],
            'sem o ano' => ['Serviços referentes ao mês de novembro.', 'Serviços referentes ao mês de dezembro.'],
            'sem o ano, depois de em' => ['Suporte prestado em novembro', 'Suporte prestado em dezembro'],
            'repetido' => ['11/2026: suporte de 11/2026', '12/2026: suporte de 12/2026'],
        ];
    }

    #[DataProvider('queAndam')]
    public function test_o_mes_da_nota_anda(string $antes, string $depois): void
    {
        $r = MesDaDescricao::avancar($antes, '2026-11', '2026-12');

        $this->assertSame($depois, $r['descricao']);
        $this->assertNotEmpty($r['trocas']);
    }

    public static function queFicam(): array
    {
        return [
            'sem mês nenhum' => ['Desenvolvimento de sistemas'],
            'data com dia' => ['Entrega feita em 19/11/2026'],
            'data com dia por extenso' => ['Contrato de 19 de novembro de 2026'],
            'dia e mês, sem ano' => ['Reunião de 19 de novembro'],
            'período com dias' => ['De 01/11/2026 a 30/11/2026'],
            'número do contrato' => ['Conforme contrato 11/2026'],
            'número do contrato com nº' => ['Proposta nº 11/2026'],
            'mês de outro ano' => ['Contrato assinado em novembro de 2025'],
            'outro mês' => ['Contrato de março/2026'],
            'campanha' => ['Palestra Novembro Azul'],
            'hora' => ['Novembro 10 horas'],
            'dentro de outra palavra' => ['Produto marcos/2026 e set/99'],
        ];
    }

    #[DataProvider('queFicam')]
    public function test_o_que_nao_e_o_mes_da_nota_fica(string $texto): void
    {
        $this->assertSame(['descricao' => $texto, 'trocas' => []], MesDaDescricao::avancar($texto, '2026-11', '2026-12'));
    }

    public function test_diz_o_que_trocou(): void
    {
        $this->assertSame(
            ['novembro/2026' => 'dezembro/2026', '11/2026' => '12/2026'],
            MesDaDescricao::avancar('Suporte de novembro/2026 (11/2026)', '2026-11', '2026-12')['trocas'],
        );
    }

    public function test_a_virada_do_ano(): void
    {
        $avancar = fn ($texto, $de = '2026-12', $para = '2027-01') => MesDaDescricao::avancar($texto, $de, $para)['descricao'];

        $this->assertSame('Ref. janeiro/2027', $avancar('Ref. dezembro/2026'));
        $this->assertSame('Ref. 01/2027', $avancar('Ref. 12/2026'));
        $this->assertSame('Ref. dezembro de 2026', $avancar('Ref. novembro de 2026'));
        $this->assertSame('Mês de janeiro', $avancar('Mês de dezembro'));
        // Copiada em janeiro cobrando dezembro, e de novo em fevereiro.
        $this->assertSame('Ref. janeiro/2027', $avancar('Ref. dezembro/2026', '2027-01', '2027-02'));
        $this->assertSame('Mês de janeiro', $avancar('Mês de dezembro', '2027-01', '2027-02'));
    }

    /** Pulou um mês: anda a distância inteira. E março volta com a cedilha. */
    public function test_a_distancia_entre_as_notas(): void
    {
        $this->assertSame('Ref. março/2027', MesDaDescricao::avancar('Ref. janeiro/2027', '2027-01', '2027-03')['descricao']);
        $this->assertSame('Ref. ABRIL/2027', MesDaDescricao::avancar('Ref. MARCO/2027', '2027-03', '2027-04')['descricao']);
        $this->assertSame('Ref. 10/2026', MesDaDescricao::avancar('Ref. 9/2026', '2026-09', '2026-10')['descricao']);
    }

    public function test_no_mesmo_mes_nada_muda(): void
    {
        $this->assertSame([], MesDaDescricao::avancar('Ref. novembro/2026', '2026-11', '2026-11')['trocas']);
    }
}

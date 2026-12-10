<?php

namespace App\Http\Controllers;

use App\Models\Perfil;
use App\Services\ResumoDasNotas;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * O painel (10/12/2026): como estão as notas no mês escolhido e nos 12 meses
 * até ele, no recorte de quem olha. A conta é do ResumoDasNotas; aqui só o
 * mês pedido, a escala do gráfico e a cor de cada serviço.
 */
class PainelController extends Controller
{
    public const MESES = ['janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];

    /**
     * A paleta categórica dos serviços, na ordem fixa: conferida contra
     * daltonismo pelo validador da skill de dataviz (10/12/2026). Laranja e
     * verde-água ficam abaixo de 3:1 sobre o branco, por isso o gráfico tem
     * legenda e a tabela com os números.
     */
    private const PALETA = ['#257de0', '#f47230', '#00b894', '#f2a600', '#ee7fac', '#008a17', '#6a4ce2', '#ec4647'];

    public function __invoke(Request $request, ResumoDasNotas $resumo): View
    {
        $atual = CarbonImmutable::now(ResumoDasNotas::FUSO)->startOfMonth();
        $mes = $this->mesPedido($request->query('mes'), $atual);
        $dados = $resumo->montar($request->user(), $mes);
        $perfis = Perfil::naOrdem()->get()->keyBy('chave');

        return view('painel.index', [
            'r' => $dados,
            'mesAnterior' => $mes->subMonth(),
            'mesSeguinte' => $mes->lt($atual) ? $mes->addMonth() : null,
            'escala' => self::escala(max(array_column($dados['meses'], 'total') ?: [0])),
            'perfis' => $perfis,
            'cores' => self::cores($perfis->keys()->all()),
            'ehAdmin' => $request->user()->ehAdmin(),
        ]);
    }

    public static function nomeDoMes(CarbonImmutable $mes): string
    {
        return self::MESES[$mes->month - 1];
    }

    /**
     * A cor de cada serviço, pela posição dele entre os perfis da empresa (a
     * ordem do cadastro): segue o serviço, e não o ranking do mês, para não
     * repintar quando os números mudam.
     *
     * @param  list<string>  $perfis  as chaves, na ordem do cadastro
     * @return array<string, string>
     */
    public static function cores(array $perfis): array
    {
        return collect($perfis)
            ->values()
            ->mapWithKeys(fn (string $perfil, int $posicao) => [$perfil => self::PALETA[$posicao] ?? '#9ca3af'])
            ->all();
    }

    /**
     * O teto e as marcas do eixo, em centavos, em números redondos (1, 2,
     * 2,5 e 5 vezes uma potência de 10), com quatro faixas.
     *
     * @return array{teto: int, marcas: list<int>}
     */
    public static function escala(int $maximo): array
    {
        if ($maximo <= 0) {
            return ['teto' => 0, 'marcas' => []];
        }

        $bruto = $maximo / 4;
        $potencia = 10 ** floor(log10($bruto));
        $passo = (int) (collect([1, 2, 2.5, 5, 10])->first(fn ($f) => $f * $potencia >= $bruto) * $potencia);
        $teto = (int) (ceil($maximo / $passo) * $passo);

        return ['teto' => $teto, 'marcas' => range(0, $teto, $passo)];
    }

    /** "Dezembro de 2026": maiúscula só no mês (o `capitalize` do CSS punha no "De" também). */
    public static function mesEAno(CarbonImmutable $mes): string
    {
        return ucfirst(self::nomeDoMes($mes)).' de '.$mes->year;
    }

    /** O rótulo de uma marca do eixo: "R$ 2.500", ou "R$ 15 mil" a partir de 10 mil. */
    public static function rotuloDoEixo(int $centavos, int $teto): string
    {
        $reais = $centavos / 100;

        if ($centavos === 0) {
            return 'R$ 0';
        }

        return $teto >= 1_000_000
            ? 'R$ '.number_format($reais / 1000, fmod($reais, 1000) ? 1 : 0, ',', '.').' mil'
            : 'R$ '.number_format($reais, 0, ',', '.');
    }

    private function mesPedido(mixed $pedido, CarbonImmutable $atual): CarbonImmutable
    {
        if (! is_string($pedido) || ! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $pedido)) {
            return $atual;
        }

        $mes = CarbonImmutable::createFromFormat('!Y-m', $pedido, ResumoDasNotas::FUSO);

        // O mês que ainda não chegou não tem nota: volta para o atual.
        return $mes->gt($atual) ? $atual : $mes;
    }
}

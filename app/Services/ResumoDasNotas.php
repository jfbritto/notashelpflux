<?php

namespace App\Services;

use App\Models\Nota;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Os números do painel (10/12/2026), sempre no recorte de quem olha
 * (Nota::visivelPara): o master vê tudo, o emissor só as notas dele.
 *
 * Regras de conta, ditas também na tela:
 *   - entra só nota emitida; cancelada, recusada e em emissão ficam fora do
 *     valor emitido;
 *   - o mês é o da emissão (criação da nota), no fuso de Brasília, e não o
 *     do relógio do servidor (UTC), que vira o mês às 21h;
 *   - valores em centavos, para a soma não acumular erro de ponto flutuante.
 */
final class ResumoDasNotas
{
    public const FUSO = 'America/Sao_Paulo';

    /** Os meses do gráfico, terminando no mês escolhido. */
    public const MESES_NO_GRAFICO = 12;

    /** Quantos clientes entram em "Maiores clientes". */
    public const CLIENTES = 5;

    /** A janela das notas não emitidas que ainda pedem atenção. */
    public const DIAS_DE_ATENCAO = 30;

    /**
     * @return array{
     *     mes: CarbonImmutable,
     *     emitido: int, notas: int, ticket: int|null,
     *     anterior: int, variacao: float|null,
     *     canceladas: array{notas: int, valor: int},
     *     meses: list<array{mes: CarbonImmutable, total: int, notas: int, por_perfil: array<string, int>}>,
     *     doze_meses: int,
     *     por_perfil: array<string, array{valor: int, notas: int}>,
     *     por_origem: array<string, array{valor: int, notas: int}>,
     *     clientes: list<array{nome: string, documento: string, valor: int, notas: int}>,
     *     atencao: array{em_emissao: int, nao_emitidas: int, cancelamento_pendente: int}
     * }
     */
    public function montar(User $usuario, CarbonImmutable $mes): array
    {
        $mes = $mes->setTimezone(self::FUSO)->startOfMonth();
        $inicioDoGrafico = $mes->subMonths(self::MESES_NO_GRAFICO - 1);
        $fimDoMes = $mes->addMonth();

        // Uma consulta só para o gráfico e para o mês: as emitidas da janela.
        $emitidas = Nota::query()
            ->visivelPara($usuario)
            ->where('status', 'emitida')
            ->where('created_at', '>=', $inicioDoGrafico->utc())
            ->where('created_at', '<', $fimDoMes->utc())
            ->get(['created_at', 'perfil', 'origem', 'valor', 'tomador_nome', 'tomador_documento'])
            ->map(fn (Nota $nota) => [
                'mes' => $nota->created_at->setTimezone(self::FUSO)->format('Y-m'),
                'perfil' => (string) $nota->perfil,
                'origem' => (string) $nota->origem,
                'centavos' => (int) round((float) $nota->valor * 100),
                'nome' => (string) $nota->tomador_nome,
                'documento' => (string) $nota->tomador_documento,
            ]);

        $meses = [];
        for ($m = $inicioDoGrafico; $m->lt($fimDoMes); $m = $m->addMonth()) {
            $doMes = $emitidas->where('mes', $m->format('Y-m'));
            $meses[] = [
                'mes' => $m,
                'total' => (int) $doMes->sum('centavos'),
                'notas' => $doMes->count(),
                'por_perfil' => $doMes->groupBy('perfil')->map(fn ($grupo) => (int) $grupo->sum('centavos'))->all(),
            ];
        }

        $noMes = $emitidas->where('mes', $mes->format('Y-m'));
        $emitido = (int) $noMes->sum('centavos');
        $anterior = (int) $emitidas->where('mes', $mes->subMonth()->format('Y-m'))->sum('centavos');

        $canceladas = Nota::query()
            ->visivelPara($usuario)
            ->where('status', 'cancelada')
            ->where('created_at', '>=', $mes->utc())
            ->where('created_at', '<', $fimDoMes->utc())
            ->get(['valor']);

        return [
            'mes' => $mes,
            'emitido' => $emitido,
            'notas' => $noMes->count(),
            'ticket' => $noMes->isEmpty() ? null : intdiv($emitido, $noMes->count()),
            'anterior' => $anterior,
            // Sem nada no mês anterior não há base: "+∞%" não diz nada.
            'variacao' => $anterior > 0 ? ($emitido - $anterior) / $anterior * 100 : null,
            'canceladas' => [
                'notas' => $canceladas->count(),
                'valor' => (int) $canceladas->sum(fn (Nota $nota) => round((float) $nota->valor * 100)),
            ],
            'meses' => $meses,
            'doze_meses' => (int) $emitidas->sum('centavos'),
            'por_perfil' => $this->somarPor($noMes, 'perfil'),
            'por_origem' => $this->somarPor($noMes, 'origem'),
            'clientes' => $noMes
                ->groupBy(fn ($nota) => $nota['documento'] ?: $nota['nome'])
                ->map(fn ($grupo) => [
                    'nome' => $grupo->first()['nome'],
                    'documento' => $grupo->first()['documento'],
                    'valor' => (int) $grupo->sum('centavos'),
                    'notas' => $grupo->count(),
                ])
                ->sortByDesc('valor')
                ->take(self::CLIENTES)
                ->values()
                ->all(),
            'atencao' => $this->atencao($usuario),
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $notas
     * @return array<string, array{valor: int, notas: int}> do maior valor para o menor
     */
    private function somarPor($notas, string $campo): array
    {
        return $notas->groupBy($campo)
            ->map(fn ($grupo) => ['valor' => (int) $grupo->sum('centavos'), 'notas' => $grupo->count()])
            ->sortByDesc('valor')
            ->all();
    }

    /**
     * O que pede uma ação, seja qual for o mês escolhido: em emissão agora,
     * recusadas nos últimos dias e cancelamento pedido sem confirmação.
     *
     * @return array{em_emissao: int, nao_emitidas: int, cancelamento_pendente: int}
     */
    private function atencao(User $usuario): array
    {
        $base = fn () => Nota::query()->visivelPara($usuario);

        return [
            'em_emissao' => $base()->where('status', 'processando')->count(),
            'nao_emitidas' => $base()->where('status', 'erro')->where('created_at', '>=', now()->subDays(self::DIAS_DE_ATENCAO))->count(),
            'cancelamento_pendente' => $base()->where('status', 'emitida')->whereNotNull('cancelamento_solicitado_em')->count(),
        ];
    }
}

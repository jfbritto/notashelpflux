<?php

namespace App\Console\Commands;

use App\Models\Nota;
use App\Services\Emissor\Emissores;
use App\Services\FecharNota;
use App\Services\ReenviarNota;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Fecha o que ficou pendente no emissor: emissão parada em "processando" e
 * cancelamento solicitado que ainda não confirmou.
 *
 * Os dois são assíncronos por natureza (o POST responde 202 e o desfecho vem
 * depois), e os dois têm o mesmo risco: sem alguém ir atrás, ficam parados em
 * silêncio para sempre. Aconteceu com emissão no TreinaEdu em 11/08/2026, com
 * o id do emissor gravado e sem erro nenhum.
 *
 * CONSULTA, nunca reemite nem cancela de novo. Repetir o pedido enquanto o
 * primeiro ainda não fechou arrisca duplicar o efeito colateral (nota
 * duplicada, ou um segundo pedido de cancelamento sobre o mesmo).
 *
 * A exceção é a nota que ficou SEM RESPOSTA no envio (rede caiu, tempo
 * esgotado, 5xx), e por isso sem o id do emissor: não há o que consultar.
 * Ela é reenviada com a MESMA Idempotency-Key do primeiro envio, e a Notaas
 * devolve a nota que já recebeu em vez de emitir outra (documentação
 * conferida em 08/12/2026). Só a que saiu com chave e há menos de um dia
 * (Nota::HORAS_PARA_REENVIO); a anterior à chave fica para alguém conferir
 * no painel, que reenviá-la poderia duplicar.
 *
 *   php artisan notas:reconciliar               parado há mais de 30 min
 *   php artisan notas:reconciliar --minutos=0   tudo que está pendente
 *   php artisan notas:reconciliar --dry         mostra o que faria
 */
class ReconciliarNotasCommand extends Command
{
    protected $signature = 'notas:reconciliar
        {--minutos=30 : idade mínima do pendente, para não competir com o webhook}
        {--dry : não grava, só relata}';

    protected $description = 'Consulta no emissor as notas com emissão ou cancelamento pendente e fecha as que já saíram';

    public function handle(Emissores $emissores, FecharNota $fecharNota, ReenviarNota $reenviarNota): int
    {
        $minutos = (int) $this->option('minutos');
        $corte = now()->subMinutes($minutos);

        $emissaoPendente = Nota::where('status', 'processando')
            ->whereNotNull('id_no_emissor')
            ->where('created_at', '<=', $corte)
            ->get();

        $cancelamentoPendente = Nota::where('status', 'emitida')
            ->whereNotNull('cancelamento_solicitado_em')
            ->where('cancelamento_solicitado_em', '<=', $corte)
            ->get();

        // Emitida sem documento. A consulta que fechou a nota pode chegar
        // antes de a Notaas guardar o PDF e o XML (documentsCached=false), e
        // o nfse.documents_ready, que traria os links, ela desiste de mandar
        // depois das tentativas dela. Sem ir atrás, a nota fica emitida e sem
        // PDF para sempre: foi o que aconteceu com uma nota de nutrição em
        // 21/10/2026. Só no primeiro dia: a Notaas guarda os documentos em
        // minutos, e depois disso consultar a cada 5 minutos não traz nada.
        $semDocumento = Nota::where('status', 'emitida')
            ->whereNotNull('id_no_emissor')
            ->whereNull('cancelamento_solicitado_em')
            ->where(fn ($q) => $q->whereNull('pdf_url')->orWhereNull('xml_url'))
            ->whereBetween('emitida_em', [now()->subDay(), $corte])
            ->get();

        $semResposta = Nota::aguardandoReenvio($corte)->get();

        // Passou da janela de reenvio sem resposta nenhuma: daqui em diante
        // ninguém mais a reenvia, e o SaaS fica sem retorno. Fica em erro no
        // log uma vez, na rodada em que ela cruza a janela (a lista também
        // avisa), para alguém conferir no painel da Notaas.
        $limite = now()->subHours(Nota::HORAS_PARA_REENVIO);
        Nota::where('status', 'processando')
            ->whereNull('id_no_emissor')
            ->whereBetween('created_at', [$limite->copy()->subMinutes(5), $limite])
            ->each(fn (Nota $nota) => Log::error('Nota sem resposta do emissor há um dia, sem mais reenvio: conferir no '.$nota->painelDoEmissor(), [
                'nota' => $nota->id,
                'emissor' => $nota->emissor,
                'dps' => $nota->emissor === 'nacional' ? $nota->chave_idempotencia : null,
                'origem' => $nota->origem,
                'referencia' => $nota->referencia_externa,
            ]));

        if ($emissaoPendente->isEmpty() && $cancelamentoPendente->isEmpty() && $semDocumento->isEmpty() && $semResposta->isEmpty()) {
            $this->info('Nada pendente.');

            return self::SUCCESS;
        }

        $fechadas = $comErro = $confirmadas = $recusados = $reenviadas = 0;

        foreach ($semResposta as $nota) {
            if ($this->option('dry')) {
                $this->line("  nota {$nota->id}: reenviaria com a mesma chave ({$nota->chave_idempotencia})");

                continue;
            }

            if (! $reenviarNota->reenviar($nota)) {
                continue;
            }

            if ($nota->status === 'erro') {
                $comErro++;
                $this->error("  nota {$nota->id}: recusada no reenvio - {$nota->erro}");
            } elseif (filled($nota->id_no_emissor)) {
                $reenviadas++;
                $this->line("  nota {$nota->id}: reenviada, o emissor a recebeu ({$nota->id_no_emissor})");
            }
        }

        foreach ($emissaoPendente as $nota) {
            if ($this->option('dry')) {
                $this->line("  nota {$nota->id}: consultaria emissão ({$nota->id_no_emissor})");

                continue;
            }

            $retorno = $emissores->para($nota)->consultar($nota->id_no_emissor);
            $situacao = $retorno['status'] ?? 'processando';

            if ($situacao === 'processando') {
                $this->avisarSeMuitoTempo($nota, $nota->created_at, 'emissão');

                continue;
            }

            $fecharNota->aplicar($nota, $retorno);
            $nota->refresh();

            if ($situacao === 'emitida') {
                $fechadas++;
                $this->line("  nota {$nota->id}: autorizada, nº {$nota->numero}");
            } elseif ($situacao === 'erro') {
                $comErro++;
                $this->error("  nota {$nota->id}: recusada - {$nota->erro}");
            }
        }

        foreach ($cancelamentoPendente as $nota) {
            if ($this->option('dry')) {
                $this->line("  nota {$nota->id}: consultaria cancelamento ({$nota->id_no_emissor})");

                continue;
            }

            $retorno = $emissores->para($nota)->consultar($nota->id_no_emissor);
            $situacao = $retorno['status'] ?? 'processando';

            // A prefeitura recusou: a nota volta a "issued" e o pedido acaba.
            // Sem isto, ela ficava "aguardando confirmação" para sempre.
            if (($retorno['cancelamento'] ?? null) === 'recusado') {
                $fecharNota->aplicar($nota, $retorno);
                $recusados++;
                $this->error("  nota {$nota->id}: cancelamento recusado - {$nota->refresh()->cancelamento_recusado}");

                continue;
            }

            if ($situacao !== 'cancelada') {
                $this->avisarSeMuitoTempo($nota, $nota->cancelamento_solicitado_em, 'cancelamento');

                continue;
            }

            $fecharNota->aplicar($nota, $retorno);
            $confirmadas++;
            $this->line("  nota {$nota->id}: cancelamento confirmado");
        }

        $anexadas = 0;

        foreach ($semDocumento as $nota) {
            if ($this->option('dry')) {
                $this->line("  nota {$nota->id}: consultaria documentos ({$nota->id_no_emissor})");

                continue;
            }

            if ($fecharNota->anexarDocumentos($nota, $emissores->para($nota)->consultar($nota->id_no_emissor))) {
                $anexadas++;
                $this->line("  nota {$nota->id}: documentos anexados");
            }
        }

        $this->info(
            "{$semResposta->count()} sem resposta no envio: {$reenviadas} reenviada(s). "
            ."{$emissaoPendente->count()} emissão(ões) conferida(s): {$fechadas} fechada(s), {$comErro} com erro. "
            ."{$cancelamentoPendente->count()} cancelamento(s) conferido(s): {$confirmadas} confirmado(s), {$recusados} recusado(s). "
            ."{$semDocumento->count()} sem documento: {$anexadas} anexada(s)."
        );

        return self::SUCCESS;
    }

    /** Emissor legítimo demora minutos, não dias. */
    private function avisarSeMuitoTempo(Nota $nota, Carbon $desde, string $tipo): void
    {
        if ($desde->lt(now()->subDay())) {
            Log::warning("Nota com {$tipo} parado há mais de um dia no emissor", [
                'nota' => $nota->id,
                'id_no_emissor' => $nota->id_no_emissor,
                'desde' => $desde->toDateTimeString(),
            ]);
        }
    }
}

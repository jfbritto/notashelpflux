<?php

namespace App\Console\Commands;

use App\Models\Empresa;
use App\Models\User;
use App\Notifications\CertificadoPedeAtencao;
use App\Services\Emissor\Nacional\SituacaoDoCertificado;
use App\Support\EmpresaAtual;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * O e-mail diário do certificado A1 (routes/console.php, às 8h de Brasília).
 *
 * Não manda todo dia: a 30, 15, 7, 3, 2 e 1 dia e no dia do vencimento;
 * vencido, uma vez por semana; com problema (não abre, outro CNPJ), todo
 * dia, porque aí o portal já parou. Com --testar manda na hora, para
 * conferir se o e-mail chega.
 */
class AvisarCertificadoCommand extends Command
{
    protected $signature = 'nacional:avisar-certificado {--testar : manda agora, seja qual for o dia}';

    protected $description = 'Avisa os admins por e-mail quando o certificado A1 está para vencer, venceu ou não abre';

    /** Dias antes do vencimento em que o e-mail sai. */
    public const DIAS_DE_AVISO = [30, 15, 7, 3, 2, 1, 0];

    public function handle(): int
    {
        // Até a fase 2 do multiempresa o certificado é o da HelpFlux: a
        // situação é a dele, e o aviso vai só para os masters dela.
        EmpresaAtual::fixar(Empresa::PRINCIPAL);

        $situacao = SituacaoDoCertificado::atual();

        if (! $this->option('testar') && ! $this->diaDeAvisar($situacao)) {
            $this->line('Nada a avisar hoje.');

            return self::SUCCESS;
        }

        $admins = User::where('papel', 'admin')->get();

        if ($admins->isEmpty()) {
            $this->warn('Nenhum admin para avisar.');

            return self::SUCCESS;
        }

        if (in_array(config('mail.default'), ['log', 'array'], true)) {
            // O e-mail vai só para o log: avisar aqui, para não parecer que
            // alguém foi avisado.
            $this->warn('MAIL_MAILER='.config('mail.default').': o aviso fica só no log, nenhum e-mail sai.');
        }

        try {
            Notification::send($admins, new CertificadoPedeAtencao($situacao));
        } catch (Throwable $e) {
            $this->error('O e-mail não saiu: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('Aviso enviado para '.$admins->pluck('email')->implode(', ').': '.($situacao->aviso() ?? 'certificado em dia (teste).'));

        return self::SUCCESS;
    }

    private function diaDeAvisar(SituacaoDoCertificado $situacao): bool
    {
        if (! $situacao->pedeAtencao()) {
            return false;
        }

        if ($situacao->estado === SituacaoDoCertificado::COM_PROBLEMA) {
            return true;
        }

        $dias = (int) $situacao->certificado?->diasParaVencer();

        return $situacao->estado === SituacaoDoCertificado::VENCIDO
            ? $dias % 7 === 0
            : in_array($dias, self::DIAS_DE_AVISO, true);
    }
}

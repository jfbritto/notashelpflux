<?php

namespace App\Console\Commands;

use App\Models\Empresa;
use App\Models\User;
use App\Notifications\CertificadoPedeAtencao;
use App\Services\Emissor\Nacional\SituacaoDoCertificado;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * O e-mail diário do certificado A1 (routes/console.php, às 8h de Brasília).
 *
 * Não manda todo dia: a 30, 15, 7, 3, 2 e 1 dia e no dia do vencimento;
 * vencido, uma vez por semana; com problema (não abre, outro CNPJ), todo
 * dia, porque aí o portal já parou. Com --testar manda na hora, para
 * conferir se o e-mail chega. Cada empresa tem o seu certificado, e o
 * aviso vai só aos masters dela.
 */
class AvisarCertificadoCommand extends Command
{
    protected $signature = 'nacional:avisar-certificado
        {--testar : manda agora, seja qual for o dia}
        {--empresa= : só a desta empresa (id); sem ela, todas}';

    protected $description = 'Avisa os admins de cada empresa por e-mail quando o certificado A1 dela está para vencer, venceu ou não abre';

    /** Dias antes do vencimento em que o e-mail sai. */
    public const DIAS_DE_AVISO = [30, 15, 7, 3, 2, 1, 0];

    public function handle(): int
    {
        $empresas = Empresa::query()
            ->when(filled($this->option('empresa')), fn ($q) => $q->whereKey((int) $this->option('empresa')))
            ->orderBy('id')->get();

        if (in_array(config('mail.default'), ['log', 'array'], true)) {
            // O e-mail vai só para o log: avisar aqui, para não parecer que
            // alguém foi avisado.
            $this->warn('MAIL_MAILER='.config('mail.default').': o aviso fica só no log, nenhum e-mail sai.');
        }

        $falhou = false;

        foreach ($empresas as $empresa) {
            $falhou = ! $this->avisar($empresa) || $falhou;
        }

        return $falhou ? self::FAILURE : self::SUCCESS;
    }

    /** O certificado de uma empresa, avisado só aos masters dela. */
    private function avisar(Empresa $empresa): bool
    {
        $situacao = SituacaoDoCertificado::da($empresa);

        if (! $this->option('testar') && ! $this->diaDeAvisar($situacao)) {
            $this->line("{$empresa->nome}: nada a avisar hoje.");

            return true;
        }

        // Pela empresa, e não pelo escopo: o comando não tem empresa atual.
        $admins = User::withoutGlobalScope('empresa')
            ->where('empresa_id', $empresa->id)
            ->where('papel', 'admin')
            ->get();

        if ($admins->isEmpty()) {
            $this->warn("{$empresa->nome}: nenhum admin para avisar.");

            return true;
        }

        try {
            Notification::send($admins, new CertificadoPedeAtencao($situacao));
        } catch (Throwable $e) {
            $this->error("{$empresa->nome}: o e-mail não saiu: ".$e->getMessage());

            return false;
        }

        $this->info("{$empresa->nome}: aviso enviado para ".$admins->pluck('email')->implode(', ').': '.($situacao->aviso() ?? 'certificado em dia (teste).'));

        return true;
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

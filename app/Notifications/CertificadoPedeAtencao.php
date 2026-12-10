<?php

namespace App\Notifications;

use App\Services\Emissor\Nacional\SituacaoDoCertificado;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * O e-mail do certificado A1 vencendo, vencido ou com problema, para os
 * admins (`nacional:avisar-certificado`). Quem emite pelos SaaS não abre a
 * plataforma: sem o e-mail, o aviso da tela só seria visto depois das
 * primeiras notas recusadas.
 */
class CertificadoPedeAtencao extends Notification
{
    public function __construct(private SituacaoDoCertificado $situacao) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $certificado = $this->situacao->certificado;
        $dias = $certificado?->diasParaVencer();
        $da = 'O certificado A1 da '.$this->situacao->empresa->nome;

        $assunto = match ($this->situacao->estado) {
            SituacaoDoCertificado::VENCIDO => "{$da} venceu",
            SituacaoDoCertificado::COM_PROBLEMA => "{$da} está com problema",
            SituacaoDoCertificado::VENCENDO, SituacaoDoCertificado::URGENTE => $dias === 0
                ? "{$da} vence hoje"
                : "{$da} vence em ".$dias.($dias === 1 ? ' dia' : ' dias'),
            // Só pelo --testar: o certificado está em dia.
            default => 'Teste do aviso do certificado A1',
        };

        $mensagem = (new MailMessage)
            ->subject($assunto)
            ->greeting('Certificado A1 do Portal Nacional')
            ->line('Empresa: '.$this->situacao->empresa->razao_social)
            ->line($this->situacao->aviso() ?? 'Este é um teste do aviso: o certificado está em dia, e o e-mail chegou.');

        if ($certificado !== null) {
            $mensagem->line('Titular: '.$certificado->titular())
                ->line('Válido até: '.$certificado->validoAte()->setTimezone('America/Sao_Paulo')->format('d/m/Y H:i'));
        }

        return $mensagem
            ->action('Abrir a aba Certificado', route('certificado.index'))
            ->line('A troca é pela própria plataforma: o certificado novo só entra no lugar depois de conferido, inclusive com a Sefin.');
    }
}

<?php

namespace Tests\Concerns;

use Illuminate\Testing\TestResponse;

/**
 * Manda um evento ao webhook da Notaas assinado como ela assina.
 *
 * Sem segredo configurado o webhook recusa tudo (desde 08/12/2026), então o
 * teste que só quer o efeito do evento precisa assinar o corpo como a
 * produção assina, e não desligar a assinatura.
 */
trait RecebeWebhookDaNotaas
{
    protected const SEGREDO_DO_WEBHOOK = 'segredo-de-teste';

    /**
     * @param  array<string, mixed>  $corpo
     * @param  array<string, string>  $headers  um X-Notaas-Signature aqui substitui o calculado
     */
    protected function webhookDaNotaas(array $corpo, array $headers = []): TestResponse
    {
        config(['fiscal.notaas.webhook_secret' => self::SEGREDO_DO_WEBHOOK]);

        $json = json_encode($corpo);

        return $this->call('POST', '/webhooks/notaas', [], [], [], $this->transformHeadersToServerVars($headers + [
            'Content-Type' => 'application/json',
            'X-Notaas-Signature' => 'sha256='.hash_hmac('sha256', $json, self::SEGREDO_DO_WEBHOOK),
        ]), $json);
    }
}

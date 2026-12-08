<?php

namespace App\Services\Emissor;

use App\Models\Nota;
use App\Support\ChaveDeAcesso;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Emissão pelo padrão nacional da NFS-e, via Notaas.
 *
 * A emissão é assíncrona: o POST responde 202 e o resultado final chega no
 * webhook. O `invoiceId` que vem nessa resposta é gravado na hora, porque é o
 * único elo entre a nossa linha e a nota deles.
 */
class NotaasEmissor implements Emissor
{
    public function __construct(private PayloadDaNota $payload = new PayloadDaNota) {}

    public function enviar(Nota $nota): array
    {
        // Reenvio é o envio de uma nota que já saiu uma vez com chave e ficou
        // sem desfecho: a primeira tentativa pode ter chegado. Daí para a
        // frente, só a recusa da própria nota (400, 422) fecha como erro;
        // qualquer outra falha a deixa em processando, porque marcá-la como
        // erro mandaria `nota.erro` ao SaaS e convidaria a emitir de novo.
        $reenvio = filled($nota->chave_idempotencia);

        if (! $this->configurado()) {
            Log::error('Notaas: chave de API não configurada (NOTAAS_API_KEY).', ['nota' => $nota->id]);

            return $reenvio
                ? ['status' => 'processando']
                : ['status' => 'erro', 'erro' => 'Emissor de NFS-e não configurado.'];
        }

        // O corpo do PRIMEIRO envio, guardado como o JSON exato que saiu, e
        // não remontado: a Notaas só reconhece o reenvio com a mesma chave e
        // o mesmo corpo (com outro, 409), e o perfil do config pode mudar
        // entre os dois.
        if ($nota->corpo_enviado === null) {
            $nota->update(['corpo_enviado' => json_encode(
                $this->payload->montar($nota),
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            )]);
        }
        $corpo = $nota->corpo_enviado;

        // A mesma chave em todo envio desta nota. Com ela, reenviar depois de
        // uma resposta perdida devolve o invoiceId original (idempotentReplay)
        // em vez de emitir outra nota; sem ela, a Notaas emitiria de novo
        // (documentação conferida em 08/12/2026: a `referencia` não
        // desduplica).
        $chave = $nota->chaveDeEnvio();

        try {
            $resposta = $this->http()
                ->withHeaders(['Idempotency-Key' => $chave])
                ->withBody($corpo, 'application/json')
                ->post('/emitir');
        } catch (ConnectionException $e) {
            // Não se sabe se a nota chegou. Ela fica em processando, sem id,
            // e a reconciliação a reenvia com a mesma chave.
            Log::warning('Notaas: emissão sem resposta; a reconciliação reenvia com a mesma chave', [
                'nota' => $nota->id,
                'erro' => $e->getMessage(),
            ]);

            return ['status' => 'processando'];
        }

        if ($resposta->successful()) {
            if ($id = $resposta->json('invoiceId')) {
                $nota->update(['notaas_invoice_id' => $id]);
            }

            // Sempre processando, e não o status da resposta: a emissão é
            // assíncrona, e o replay de um reenvio pode trazer o status atual
            // ("issued") sem número nem chave. O desfecho completo vem pelo
            // webhook ou pela consulta, que a reconciliação faz em minutos.
            return ['status' => 'processando'];
        }

        // Não é recusa da nota:
        //   - 5xx e 429: o servidor deles (ou o gateway na frente) falhou, e a
        //     nota pode ter entrado na fila mesmo assim;
        //   - 401 e 403: a nossa chave de API (trocada, revogada), problema de
        //     configuração que, corrigido, deixa o reenvio seguir;
        //   - 409: mesma chave com corpo diferente, que o corpo guardado
        //     acima não deveria deixar acontecer; a primeira pode ter saído.
        // Com a chave, o reenvio da reconciliação resolve sem duplicar.
        if ($resposta->serverError() || in_array($resposta->status(), [401, 403, 409, 429], true)) {
            $nivel = $resposta->serverError() || $resposta->status() === 429 ? 'warning' : 'error';
            Log::{$nivel}('Notaas: emissão sem desfecho; a nota segue em processando e a reconciliação reenvia com a mesma chave', [
                'nota' => $nota->id,
                'status' => $resposta->status(),
                'resposta' => $resposta->json(),
            ]);

            return ['status' => 'processando'];
        }

        // O corpo vai junto no log: a API valida um campo por vez, e sem ver o
        // que foi enviado cada recusa vira um chute. Não há segredo nele, o
        // prestador não viaja no corpo.
        Log::error('Notaas: emissão recusada', [
            'status' => $resposta->status(),
            'resposta' => $resposta->json(),
            'corpo' => json_decode($corpo, true),
        ]);

        return [
            'status' => 'erro',
            'erro' => $resposta->json('message') ?? $resposta->json('error') ?? 'Falha ao enviar a nota para emissão.',
        ];
    }

    public function consultar(string $idNoEmissor): array
    {
        if (! $this->configurado()) {
            return ['status' => 'erro', 'erro' => 'Emissor de NFS-e não configurado.'];
        }

        $resposta = $this->http()->get("/invoices/{$idNoEmissor}/status");

        if (! $resposta->successful()) {
            return ['status' => 'processando'];
        }

        return $this->doRetorno($resposta->json() ?? []);
    }

    /**
     * POST /cancelar (SEM o id na URL — é o `invoiceId` no corpo que diz qual
     * nota). Assíncrono: 202 aqui não é "cancelada" ainda, é "cancelamento
     * solicitado". O desfecho vem por `nfse.cancelled` no webhook, ou por
     * aqui, pela consulta (mesmo caminho do resto do sistema na fase 1, sem
     * webhook). Conferido contra https://docs.notaas.com.br/endpoints.
     */
    public function cancelar(string $idNoEmissor, string $motivo): array
    {
        if (! $this->configurado()) {
            return ['status' => 'erro', 'erro' => 'Emissor de NFS-e não configurado.'];
        }

        $resposta = $this->http()->post('/cancelar', array_filter([
            'invoiceId' => $idNoEmissor,
            'motivo' => $motivo,
        ]));

        if ($resposta->successful()) {
            // 202 = pedido aceito, ainda não é o desfecho. Só reporta
            // 'cancelada' se o corpo já vier com o status fechado; senão
            // segue 'processando' e quem chamou consulta depois.
            return ['status' => $this->traduzir($resposta->json('status')) ?? 'processando'];
        }

        Log::error('Notaas: cancelamento recusado', [
            'invoiceId' => $idNoEmissor,
            'status' => $resposta->status(),
            'resposta' => $resposta->json(),
        ]);

        return [
            'status' => 'erro',
            'erro' => $resposta->json('message') ?? $resposta->json('error') ?? ('HTTP '.$resposta->status()),
        ];
    }

    /**
     * Traduz o corpo da Notaas para o nosso formato. Usado pela consulta e pelo
     * webhook, que trazem os mesmos campos.
     *
     * @param  array<string, mixed>  $dados
     * @return array<string, mixed>
     */
    public function doRetorno(array $dados): array
    {
        // O desfecho da última tentativa de cancelamento. Recusado, a nota
        // volta a "issued" e o motivo vem em errorMessage: é a recusa do
        // cancelamento, não um erro da nota, e por isso vai em campo próprio.
        $cancelamento = match ($dados['cancelOutcome'] ?? null) {
            'rejected' => 'recusado',
            'pending_analysis' => 'em_analise',
            default => null,
        };
        $motivo = $dados['errorMessage'] ?? $dados['error'] ?? null;

        return match ($this->traduzir($dados['status'] ?? null)) {
            'emitida' => [
                'status' => 'emitida',
                'numero' => $this->numero($dados),
                'chave_acesso' => $this->chave($dados),
                'pdf_url' => $dados['pdfUrl'] ?? null,
                'xml_url' => $dados['xmlUrl'] ?? null,
            ] + array_filter([
                'cancelamento' => $cancelamento,
                'cancelamento_erro' => $cancelamento === 'recusado' ? $motivo : null,
            ]),
            'cancelada' => ['status' => 'cancelada'],
            // `cancelamento_erro` vai junto: o `nfse.error` de uma nota emitida
            // é a recusa de um cancelamento (FecharNota decide), e aí o texto
            // padrão de erro de emissão seria o motivo errado.
            'erro' => [
                'status' => 'erro',
                'erro' => $motivo ?? 'Erro na emissão da nota.',
                'cancelamento_erro' => $motivo ?? 'O emissor recusou o cancelamento sem dizer o motivo.',
            ] + array_filter(['cancelamento' => $cancelamento]),
            default => ['status' => 'processando'],
        };
    }

    /**
     * O número que o cliente vê: o "Número da NFS-e" do DANFSe (69), e não
     * a chave inteira.
     *
     * A Notaas não manda esse número em campo próprio. O `nNFSe` do webhook
     * é a chave de acesso com o prefixo "NFS", e o `numeroNfe` da consulta é
     * o id da DPS com o mesmo prefixo. Até 08/12/2026 o número gravado era
     * um dos dois, e os SaaS mostravam ao cliente 42 ou 50 caracteres no
     * lugar do número. Ele está dentro da chave nacional (ChaveDeAcesso), e é
     * de lá que sai; campo que já traga um número curto de verdade vale como
     * está.
     *
     * @param  array<string, mixed>  $dados
     */
    private function numero(array $dados): ?string
    {
        $curto = $this->semPrefixo($dados['nNFSe'] ?? $dados['numeroNfe'] ?? null);

        if ($curto !== null && preg_match('/^\d{1,15}$/', $curto)) {
            return ltrim($curto, '0') ?: null;
        }

        return ChaveDeAcesso::numero($this->chave($dados));
    }

    /**
     * A chave de acesso é o `chNFSe`. Os outros dois campos só servem quando
     * trazem uma chave nacional: o `numeroNfe` da consulta é o id da DPS, que
     * gravado aqui pareceria chave sem ser.
     *
     * @param  array<string, mixed>  $dados
     */
    private function chave(array $dados): ?string
    {
        $chave = $this->semPrefixo($dados['chNFSe'] ?? null);

        if (filled($chave)) {
            return $chave;
        }

        foreach (['nNFSe', 'numeroNfe'] as $campo) {
            $valor = $this->semPrefixo($dados[$campo] ?? null);

            if (ChaveDeAcesso::numero($valor) !== null) {
                return $valor;
            }
        }

        return null;
    }

    private function semPrefixo(?string $valor): ?string
    {
        return $valor === null ? null : preg_replace('/^NFS/', '', $valor);
    }

    /** O status da Notaas no nosso vocabulário. */
    private function traduzir(?string $status): ?string
    {
        return match ($status) {
            'issued', 'authorized' => 'emitida',
            'cancelled', 'canceled' => 'cancelada',
            'error', 'rejected' => 'erro',
            // `cancelling` é o cancelamento pedido e ainda não resolvido: a
            // nota continua emitida até o desfecho, como `processando` diz.
            'queued', 'processing', 'cancelling' => 'processando',
            default => null,
        };
    }

    private function configurado(): bool
    {
        return filled(config('fiscal.notaas.api_key'));
    }

    private function http(): PendingRequest
    {
        return Http::withHeaders(['x-api-key' => config('fiscal.notaas.api_key')])
            ->baseUrl(rtrim((string) config('fiscal.notaas.base_url'), '/'))
            ->acceptJson()
            ->timeout(30);
    }
}

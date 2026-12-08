<?php

namespace App\Services\Emissor;

use App\Models\Nota;

/**
 * Quem fala com o mundo fiscal.
 *
 * Duas funções, porque a emissão é assíncrona: manda-se a nota e pergunta-se
 * depois o que aconteceu com ela. O retorno é sempre o mesmo formato, no NOSSO
 * vocabulário, para que o resto do sistema não precise conhecer o dialeto de
 * nenhum emissor:
 *
 *   ['status' => 'processando'|'emitida'|'erro'|'cancelada',
 *    'numero' => ?string, 'chave_acesso' => ?string,
 *    'pdf_url' => ?string, 'xml_url' => ?string, 'erro' => ?string,
 *    'cancelamento' => ?'recusado'|'em_analise', 'cancelamento_erro' => ?string,
 *    'ocorrido_em' => ?string]
 *
 * `cancelamento` é o desfecho da última tentativa de cancelar uma nota que
 * continua emitida; `cancelamento_erro`, o motivo da recusa. Não são `erro`:
 * a nota vale, quem foi recusado foi o pedido. `ocorrido_em` é quando o
 * emissor registrou o desfecho (o `timestamp` do webhook), para separar a
 * recusa de um pedido anterior da do pedido atual.
 *
 * CONTRATO ADICIONAL, e ele não é opcional: `enviar()` grava
 * `notas.notaas_invoice_id` com o id que o emissor devolveu. Esse id é o ÚNICO
 * elo entre a nossa linha e a nota do emissor. Sem ele o webhook chega e não há
 * como saber de que nota ele fala, e a reconciliação não tem o que consultar.
 * Vale para as duas implementações, inclusive a falsa.
 *
 * `enviar()` também pode ser repetido para a mesma nota, e precisa ser seguro:
 * leva a chave de `Nota::chaveDeEnvio()`, e o emissor devolve a nota que já
 * recebeu com ela em vez de emitir outra. Sem resposta (rede, tempo
 * esgotado, 5xx), devolve 'processando' sem gravar id, e a reconciliação
 * reenvia.
 */
interface Emissor
{
    /** @return array<string, mixed> */
    public function enviar(Nota $nota): array;

    /** @return array<string, mixed> */
    public function consultar(string $idNoEmissor): array;

    /**
     * Pede o cancelamento de uma nota já autorizada.
     *
     * No padrão nacional o cancelamento é um EVENTO com justificativa, sujeito
     * a prazo do município. O retorno segue o mesmo contrato dos demais:
     * 'cancelada' quando o emissor aceitou, 'erro' com a mensagem quando não.
     *
     * @return array<string, mixed>
     */
    public function cancelar(string $idNoEmissor, string $motivo): array;
}

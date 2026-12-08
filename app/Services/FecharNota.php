<?php

namespace App\Services;

use App\Models\Nota;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Aplica na nota um desfecho vindo do emissor.
 *
 * Existe como serviço, e não copiado em cada caminho, porque a emissão termina
 * em três lugares (o próprio envio, o webhook e a reconciliação). No TreinaEdu
 * essa regra estava repetida em cada um deles e precisou ser corrigida três
 * vezes, em três momentos diferentes, sempre com um cliente sem a nota dele.
 *
 * Três regras moram aqui:
 *
 *   1. Os LINKS dos documentos são aplicados sempre. Eles chegam depois da
 *      emissão, em evento próprio, e às vezes duas vezes (XML antes do PDF).
 *      Anexar link não é mudar de estado.
 *   2. O ESTADO só avança, pelos caminhos de DESTINOS. Nota fechada não volta
 *      para processando, emitida só vai para cancelada, e cancelada não sai
 *      mais de lá. Quem aplica um estado que já era o atual, ou um que não
 *      pode, não gera transição, então não dispara aviso nenhum. O caso que
 *      pediu a regra (08/12/2026): a Notaas avisa a recusa de um
 *      cancelamento com `nfse.error`, e até aqui ele transformava uma NFS-e
 *      válida em "Não emitida" e mandava `nota.erro` ao SaaS. Agora a recusa
 *      só limpa o pedido e guarda o motivo (`cancelamento_recusado`).
 *   3. O RETORNO ao SaaS sai daqui (AvisarAplicacao), e só quando algo mudou:
 *      `nota.emitida`, `nota.erro` ou `nota.cancelada` na transição de
 *      estado, `nota.documentos` quando chega link novo sem transição. Por
 *      morar aqui, todo caminho que fecha nota (emissão, webhook,
 *      reconciliação, "Verificar agora", cancelamento) avisa sem precisar se
 *      lembrar disso.
 */
class FecharNota
{
    /** O evento do retorno para cada transição de estado. */
    private const EVENTOS = [
        'emitida' => 'nota.emitida',
        'erro' => 'nota.erro',
        'cancelada' => 'nota.cancelada',
    ];

    /**
     * Para onde cada estado pode ir.
     *
     * Erro ainda pode virar documento: se o emissor disser depois que a nota
     * saiu, ela existe, e escondê-la seria pior que o aviso a mais. Emitida
     * só sai para cancelada: o `nfse.error` que chega para uma nota emitida
     * é a recusa de um cancelamento, nunca um erro da nota. E cancelada é
     * final: um `nfse.issued` reentregue depois do cancelamento (a Notaas
     * tenta cinco vezes, sem garantir a ordem) não a ressuscita.
     */
    private const DESTINOS = [
        'processando' => ['emitida', 'erro', 'cancelada'],
        'erro' => ['emitida', 'cancelada'],
        'emitida' => ['cancelada'],
        'cancelada' => [],
    ];

    public function __construct(private AvisarAplicacao $avisarAplicacao) {}

    /**
     * @param  array<string, mixed>  $retorno  no formato do contrato Emissor
     * @return bool houve transição de estado
     */
    public function aplicar(Nota $nota, array $retorno): bool
    {
        $situacao = $retorno['status'] ?? 'processando';

        // Lê e grava com a linha travada. Webhook e reconciliação podem fechar
        // a mesma nota no mesmo segundo (spec §13), e os dois partiriam de
        // "processando": sem a trava, os dois veriam transição e o SaaS
        // receberia `nota.emitida` duas vezes. Com ela, o segundo já lê a nota
        // fechada pelo primeiro e não vê transição nenhuma.
        [$transicao, $evento] = DB::transaction(function () use ($nota, $retorno, $situacao) {
            $atual = Nota::whereKey($nota->getKey())->lockForUpdate()->firstOrFail();
            $documentosAntes = [$atual->pdf_url, $atual->xml_url];

            // Os links entram sempre (regra 1).
            $mudancas = array_filter([
                'pdf_url' => $retorno['pdf_url'] ?? null,
                'xml_url' => $retorno['xml_url'] ?? null,
            ], fn ($v) => $v !== null);

            $recusouCancelamento = $this->recusouCancelamento($atual, $situacao, $retorno);

            // "processando" não fecha nada: pode ser o eco de uma consulta feita
            // enquanto o emissor ainda pensa. Os documentos que vierem junto,
            // porém, entram.
            $transicao = ! $recusouCancelamento
                && $situacao !== 'processando'
                && $atual->status !== $situacao
                && in_array($situacao, self::DESTINOS[$atual->status] ?? [], true);

            // Número, chave e erro só acompanham o estado a que pertencem: o
            // erro de um desfecho recusado não pode ir parar numa nota emitida.
            if ($transicao || $situacao === $atual->status) {
                $mudancas += array_filter([
                    'numero' => $retorno['numero'] ?? null,
                    'chave_acesso' => $retorno['chave_acesso'] ?? null,
                    'erro' => $retorno['erro'] ?? null,
                ], fn ($v) => $v !== null);
            }

            if ($transicao) {
                $mudancas['status'] = $situacao;

                if ($situacao === 'emitida') {
                    $mudancas['emitida_em'] = now();
                }
            }

            if ($recusouCancelamento) {
                // A nota continua emitida e o pedido deixa de estar em
                // andamento: o botão Cancelar volta, e a lista mostra o motivo.
                $mudancas['cancelamento_solicitado_em'] = null;
                $mudancas['cancelamento_recusado'] = $retorno['cancelamento_erro'] ?? $retorno['erro']
                    ?? 'O emissor recusou o cancelamento sem dizer o motivo.';
            } elseif (! $transicao && $situacao !== 'processando' && $situacao !== $atual->status) {
                Log::warning('Desfecho do emissor ignorado: a nota não volta de onde está', [
                    'nota' => $atual->id,
                    'de' => $atual->status,
                    'para' => $situacao,
                ]);
            }

            if ($mudancas !== []) {
                $atual->update($mudancas);
            }

            if ($transicao) {
                return [true, self::EVENTOS[$situacao] ?? null];
            }

            // Link novo sem transição: o `nfse.documents_ready` que chega
            // depois da emissão. Repetido com o mesmo link não é novidade e
            // não gera retorno.
            return [false, [$atual->pdf_url, $atual->xml_url] !== $documentosAntes ? 'nota.documentos' : null];
        });

        // Quem chamou continua com a instância dele; ela passa a refletir o
        // que foi gravado, como antes, quando o update era feito nela.
        $nota->refresh();

        // Fora da transação: com a fila `sync` o POST ao SaaS acontece aqui
        // dentro, e não pode segurar a trava da linha enquanto espera a rede.
        if ($evento !== null) {
            $this->avisarAplicacao->avisar($nota, $evento);
        }

        return $transicao;
    }

    /**
     * O pedido de cancelamento em andamento foi recusado.
     *
     * Pela Notaas (documentação conferida em 08/12/2026), a recusa chega de
     * dois jeitos: pelo webhook, como `nfse.error` de uma nota emitida; pela
     * consulta, como nota emitida com cancelOutcome "rejected". Sem pedido
     * nosso em andamento não há o que recusar, e o desfecho só é ignorado.
     *
     * @param  array<string, mixed>  $retorno
     */
    private function recusouCancelamento(Nota $atual, string $situacao, array $retorno): bool
    {
        if ($atual->status !== 'emitida' || $atual->cancelamento_solicitado_em === null) {
            return false;
        }

        if ($situacao !== 'erro' && ($retorno['cancelamento'] ?? null) !== 'recusado') {
            return false;
        }

        // Uma recusa de antes do pedido atual é de um pedido anterior,
        // reentregue fora de ordem: não encerra este.
        $ocorrido = $retorno['ocorrido_em'] ?? null;

        return blank($ocorrido) || ! Carbon::parse($ocorrido)->lt($atual->cancelamento_solicitado_em);
    }

    /**
     * Só os links de PDF e XML de um retorno do emissor, sem mexer na
     * situação: é o que o nfse.documents_ready faz no webhook, e o que a
     * reconciliação e o "Buscar PDF" fazem com a nota emitida que ficou sem
     * documento. Uma consulta que respondesse "erro" ou "processando" para
     * uma nota já autorizada não pode desfazê-la por esse caminho.
     *
     * @param  array<string, mixed>  $retorno  no formato do contrato Emissor
     * @return bool algum link novo foi anexado
     */
    public function anexarDocumentos(Nota $nota, array $retorno): bool
    {
        $antes = [$nota->pdf_url, $nota->xml_url];

        $this->aplicar($nota, [
            'status' => 'processando',
            'pdf_url' => $retorno['pdf_url'] ?? null,
            'xml_url' => $retorno['xml_url'] ?? null,
        ]);

        return [$nota->pdf_url, $nota->xml_url] !== $antes;
    }
}

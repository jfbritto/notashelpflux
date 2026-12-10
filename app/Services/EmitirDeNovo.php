<?php

namespace App\Services;

use App\Models\Nota;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Emite de novo a nota de um SaaS que a prefeitura recusou (10/12/2026).
 *
 * Motivo: a nota do TreinaEdu para a SAID-CARE, recusada com E0657 no
 * leiaute 1.02. A recusa é final (FecharNota não deixa `erro` voltar a
 * `processando`), e o SaaS não tem como pedir de novo: ele reenvia a mesma
 * referência, e a idempotência devolve a recusada. Então nasce outra nota,
 * com os mesmos dados e a mesma referência, e a recusada fica no histórico
 * com a referência marcada (Nota::MARCA_DA_RECUSADA). Quando a nova fecha,
 * o retorno vai ao SaaS com a referência dele, e a fatura de lá sai de
 * "erro" sozinha.
 *
 * Nada duplica: a recusada não tem id no emissor (não virou nota na
 * prefeitura), e a troca de referência acontece com a linha travada, então
 * o segundo clique encontra a marca e para.
 */
class EmitirDeNovo
{
    /** As colunas que a nota nova copia da recusada: o pedido, não o desfecho. */
    private const DADOS_DO_PEDIDO = [
        'empresa_id', 'origem', 'perfil', 'descricao', 'valor', 'competencia', 'criada_por',
        'tomador_tipo', 'tomador_documento', 'tomador_nome', 'tomador_email',
        'tomador_cep', 'tomador_logradouro', 'tomador_numero', 'tomador_complemento',
        'tomador_bairro', 'tomador_cidade', 'tomador_uf', 'tomador_ibge',
        'local_prestacao_ibge', 'local_prestacao_nome',
    ];

    public function __construct(private EmitirNota $emitirNota) {}

    /** @return array{ok: bool, mensagem: string, nota?: Nota} */
    public function emitir(Nota $recusada): array
    {
        $referencia = DB::transaction(function () use ($recusada) {
            $nota = Nota::whereKey($recusada->getKey())->lockForUpdate()->first();

            if (! $nota?->podeSerEmitidaDeNovo()) {
                return null;
            }

            $original = $nota->referencia_externa;
            $nota->update(['referencia_externa' => $original.Nota::MARCA_DA_RECUSADA.$nota->id]);

            return $original;
        });

        if ($referencia === null) {
            return ['ok' => false, 'mensagem' => 'Esta nota não pode ser emitida de novo: '
                .'só a nota de um sistema recusada pela prefeitura, uma vez. Confira a lista.'];
        }

        $recusada->refresh();
        $dados = Arr::only($recusada->getAttributes(), self::DADOS_DO_PEDIDO);

        try {
            // O mesmo gateway da recusada. O leiaute não: a nota nova começa
            // no 1.02 e cai na reserva sozinha se vier o E0657 de novo.
            $nova = $this->emitirNota->emitir(['referencia_externa' => $referencia] + $dados, $recusada->emissor);
        } catch (\Throwable $e) {
            // Se a nota nova não chegou a nascer, a recusada pega a referência
            // de volta, e o botão continua lá. Se nasceu, ela é a dona da
            // referência, e o desfecho dela vem pela reconciliação.
            if (! Nota::where('origem', $recusada->origem)->where('referencia_externa', $referencia)->exists()) {
                $recusada->update(['referencia_externa' => $referencia]);
            }

            throw $e;
        }

        Log::info('Nota recusada emitida de novo', [
            'recusada' => $recusada->id,
            'nova' => $nova->id,
            'origem' => $recusada->origem,
            'status' => $nova->status,
        ]);

        return [
            'ok' => $nova->status !== 'erro',
            'nota' => $nova,
            'mensagem' => match ($nova->status) {
                'emitida' => 'Nota emitida de novo ('.$nova->rotuloDoEmissor().'). O sistema de origem recebe o aviso sozinho.',
                'erro' => 'A prefeitura recusou de novo: '.$nova->erro,
                default => 'Nota enviada de novo. Ela aparece como emitida assim que a prefeitura autorizar. Não emita de novo.',
            },
        ];
    }
}

<?php

namespace App\Services;

use App\Models\Nota;
use App\Services\Emissor\Emissores;
use App\Services\Emissor\Nacional\EnderecoDoTomador;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * O ponto único de emissão: a tela e a API passam por aqui.
 *
 * Guardar isto num serviço, e não no controller, é o que garante que a nota
 * criada pela emissão manual e a criada pela API sigam exatamente o mesmo
 * caminho, inclusive na idempotência.
 */
class EmitirNota
{
    public function __construct(
        private Emissores $emissores,
        private FecharNota $fecharNota,
        private EnderecoDoTomador $enderecoDoTomador,
    ) {}

    /**
     * Devolve a nota com `wasRecentlyCreated` dizendo se ela nasceu agora ou
     * já existia: é o que separa o 201 do 200 na API.
     *
     * @param  array<string, mixed>  $dados  colunas da nota
     * @param  ?string  $emissor  o gateway escolhido na tela; nulo segue FISCAL_EMISSOR
     */
    public function emitir(array $dados, ?string $emissor = null): Nota
    {
        // Idempotência: a mesma referência da mesma origem devolve a nota que
        // já existe, sem reenviar. Vale para a API e para a tela, onde a
        // referência é o formulário que enviou (o clique duplo cai aqui).
        if ($existente = $this->existente($dados)) {
            return $existente;
        }

        // O Portal Nacional exige o endereço inteiro do tomador no software
        // (E0239): completado pela Receita antes de a nota nascer, e não
        // depois de uma recusa. Só depois da idempotência: o replay não
        // consulta ninguém.
        if (Emissores::gatewayDesejado($emissor, Emissores::empresaDa($dados)) === 'nacional' && EnderecoDoTomador::exigido($dados)) {
            $dados = $this->enderecoDoTomador->completar($dados);
        }

        try {
            // O gateway fica gravado na nota e não muda mais (Emissores).
            $nota = Nota::create($dados + [
                'status' => 'processando',
                'emissor' => $this->emissores->paraNovaNota($dados, $emissor),
            ]);
        } catch (UniqueConstraintViolationException $e) {
            // Duas chamadas com a mesma referência no mesmo instante (o SaaS
            // repetiu depois de um timeout, ou o clique duplo na tela): as
            // duas passaram pela consulta acima, e o índice único (origem,
            // referencia_externa) barrou a segunda. Ela devolve a que a
            // primeira criou, sem reenviar.
            return $this->existente($dados) ?? throw $e;
        }

        // O desfecho pode vir na hora (recusa de validação) ou depois, pelo
        // webhook. Os dois passam pelo mesmo FecharNota.
        //
        // Com a trava da nota, a mesma do reenvio (ReenviarNota): um
        // "Verificar agora" clicado enquanto este envio espera a Notaas não
        // manda a nota uma segunda vez. A nota acabou de nascer, então a
        // trava está livre; se não estiver, o envio segue mesmo assim.
        $trava = ReenviarNota::trava($nota);
        $trava->get();

        try {
            $this->fecharNota->aplicar($nota, $this->emissores->para($nota)->enviar($nota));
        } finally {
            $trava->release();
        }

        // refresh() e não fresh(): fresh() devolve outra instância e perderia
        // o `wasRecentlyCreated`.
        return $nota->refresh();
    }

    /** @param  array<string, mixed>  $dados */
    private function existente(array $dados): ?Nota
    {
        if (blank($dados['referencia_externa'] ?? null)) {
            return null;
        }

        return Nota::where('origem', $dados['origem'])
            ->where('referencia_externa', $dados['referencia_externa'])
            ->first();
    }
}

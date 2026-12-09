<?php

namespace App\Services;

use App\Models\Nota;
use App\Services\Emissor\Emissores;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;

/**
 * Reenvia a nota que ficou sem resposta no envio, com a mesma chave e o mesmo
 * corpo do primeiro (Nota::chaveDeEnvio, `corpo_enviado`).
 *
 * Um caminho só para a reconciliação e o "Verificar agora", e com a TRAVA da
 * nota, a mesma que o envio inicial segura (EmitirNota): dois envios da
 * mesma nota nunca saem ao mesmo tempo. A documentação da Notaas não diz o
 * que ela faz com a mesma chave ainda em andamento (revisão de 08/12/2026),
 * e uma rodada da reconciliação que demora (30 s por nota com a Notaas fora)
 * não pode reenviar junto com um clique no botão.
 */
class ReenviarNota
{
    /** Folga sobre os 30 s de tempo limite do envio. */
    public const SEGUNDOS_DA_TRAVA = 120;

    public function __construct(
        private Emissores $emissores,
        private FecharNota $fecharNota,
    ) {}

    public static function trava(Nota $nota): Lock
    {
        return Cache::lock("nota-envio:{$nota->id}", self::SEGUNDOS_DA_TRAVA);
    }

    /**
     * @return bool reenviou (false: outro envio desta nota em andamento, ou
     *              ela já não está esperando reenvio)
     */
    public function reenviar(Nota $nota): bool
    {
        $trava = self::trava($nota);

        if (! $trava->get()) {
            return false;
        }

        try {
            // Relida com a trava na mão: o envio que acabou de soltá-la pode
            // ter gravado o id.
            $nota->refresh();

            if (! $nota->aguardaReenvio()) {
                return false;
            }

            $this->fecharNota->aplicar($nota, $this->emissores->para($nota)->enviar($nota));

            return true;
        } finally {
            $trava->release();
        }
    }
}

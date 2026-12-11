<?php

namespace App\Services\Emissor\Nacional;

/**
 * Não deu para ler a parametrização do município no ADN: sem certificado,
 * sem resposta ou com resposta que não se entende. A mensagem vai para a
 * tela, então não leva nada do certificado.
 */
final class ParametrizacaoIndisponivel extends \RuntimeException {}

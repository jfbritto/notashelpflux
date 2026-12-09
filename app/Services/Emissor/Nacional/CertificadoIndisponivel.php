<?php

namespace App\Services\Emissor\Nacional;

/**
 * O certificado A1 não está configurado, não abre ou não assina. É problema
 * de configuração, não da nota: a mensagem nunca traz a senha.
 */
class CertificadoIndisponivel extends \RuntimeException {}

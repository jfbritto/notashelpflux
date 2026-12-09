<?php

namespace App\Http\Controllers;

use App\Services\ConsultaCadastral;
use Illuminate\Http\JsonResponse;

/**
 * Conveniência para o formulário, nunca dependência.
 *
 * Serviço externo cai, e quando cair a emissão não pode parar: estas rotas
 * respondem 204 e a tela continua editável à mão. Por isso nada aqui lança
 * exceção nem devolve erro que trave o formulário (ConsultaCadastral).
 */
class ConsultaController extends Controller
{
    public function __construct(private ConsultaCadastral $consulta) {}

    /** Endereço e código IBGE do município a partir do CEP. */
    public function cep(string $cep): JsonResponse
    {
        $dados = $this->consulta->cep($cep);

        return $dados ? response()->json($dados) : response()->json(null, 204);
    }

    /** Razão social e endereço a partir do CNPJ, para ela só conferir. */
    public function cnpj(string $cnpj): JsonResponse
    {
        $dados = $this->consulta->cnpj($cnpj);

        return $dados ? response()->json($dados) : response()->json(null, 204);
    }
}

<?php

namespace App\Http\Controllers;

use App\Services\ClientesDasNotas;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** A busca de "Cliente já atendido" do formulário de emissão. */
class ClienteController extends Controller
{
    public function __invoke(Request $request, ClientesDasNotas $clientes): JsonResponse
    {
        $dados = $request->validate(['busca' => ['nullable', 'string', 'max:100']]);

        return response()->json($clientes->buscar($request->user(), (string) ($dados['busca'] ?? '')));
    }
}

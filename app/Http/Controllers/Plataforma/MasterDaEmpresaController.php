<?php

namespace App\Http\Controllers\Plataforma;

use App\Http\Controllers\Controller;
use App\Models\Empresa;
use App\Models\User;
use App\Support\EmpresaAtual;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

/**
 * O primeiro master de uma empresa cliente, criado pela plataforma para a
 * empresa começar. Daí em diante é o master quem cuida da empresa: envia o
 * certificado e cria os outros usuários na aba Usuários.
 *
 * Só o primeiro: com um master ativo, criar outro com senha escolhida pela
 * plataforma seria entrar na empresa e ver as notas dela sem o cliente
 * saber, o "entrar como" que o desenho quer autorizado e registrado
 * (decisão 7). Também por isso não alcança a HelpFlux, que tem os dela.
 */
class MasterDaEmpresaController extends Controller
{
    public function create(Empresa $empresa): View|RedirectResponse
    {
        if ($this->temMasterAtivo($empresa)) {
            return $this->jaTemMaster($empresa);
        }

        return view('plataforma.masters.form', ['empresa' => $empresa]);
    }

    public function store(Request $request, Empresa $empresa): RedirectResponse
    {
        if ($this->temMasterAtivo($empresa)) {
            return $this->jaTemMaster($empresa);
        }

        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);

        $dados = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            // O e-mail é o login, único entre todas as empresas.
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique(User::class)],
            'password' => ['required', 'confirmed', Password::defaults()],
        ], [
            'name.required' => 'Informe o nome.',
            'email.required' => 'Informe o e-mail, que é o login.',
            'email.email' => 'Esse e-mail não parece válido.',
            'email.unique' => 'Já existe um usuário com esse e-mail.',
            'password.required' => 'Defina a senha inicial.',
            'password.confirmed' => 'A confirmação não bate com a senha.',
        ]);

        $master = EmpresaAtual::dentroDe($empresa->id, fn () => User::create($dados + ['papel' => 'admin']));

        return redirect()->route('plataforma.empresas.show', $empresa)->with('sucesso',
            "{$master->name} entra com {$master->email} como Master de {$empresa->nome}. "
            .'Passe a senha por um canal seguro; ela pode ser trocada no perfil.');
    }

    private function temMasterAtivo(Empresa $empresa): bool
    {
        return EmpresaAtual::dentroDe($empresa->id, fn () => User::where('papel', 'admin')->whereNull('desativado_em')->exists());
    }

    private function jaTemMaster(Empresa $empresa): RedirectResponse
    {
        return redirect()->route('plataforma.empresas.show', $empresa)
            ->with('erro', "{$empresa->nome} já tem master. Os outros usuários são criados por ele, na aba Usuários.");
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\DoisFatores;
use App\Support\LoginPendente;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

/**
 * A aba Usuários, só do master (10/12/2026): quem entra e o que alcança.
 *
 * Usuário não se apaga, se desativa: as notas guardam quem as emitiu. A
 * trava contra ficar sem dono é uma só: ninguém tira o próprio acesso de
 * master nem se desativa. Quem age aqui já é um master ativo, então sempre
 * sobra ao menos ele.
 */
class UsuarioController extends Controller
{
    public function index(Request $request): View
    {
        return view('usuarios.index', [
            'usuarios' => User::withCount('notasEmitidas')
                ->orderByRaw('desativado_em is not null')
                ->orderBy('name')
                ->get(),
            'eu' => $request->user(),
        ]);
    }

    public function create(): View
    {
        return view('usuarios.form', ['usuario' => new User]);
    }

    public function store(Request $request): RedirectResponse
    {
        $dados = $this->validar($request, null);

        $usuario = User::create($dados);

        return redirect()->route('usuarios.index')->with('sucesso',
            "{$usuario->name} entra com {$usuario->email} como {$usuario->rotuloDoPapel()}. "
            .'Passe a senha por um canal seguro; ela pode ser trocada no perfil.');
    }

    public function edit(User $usuario): View
    {
        return view('usuarios.form', ['usuario' => $usuario]);
    }

    public function update(Request $request, User $usuario): RedirectResponse
    {
        $dados = $this->validar($request, $usuario);

        if ($usuario->is($request->user()) && $dados['papel'] !== 'admin') {
            return back()->withInput()->withErrors(['papel' => 'Você não pode tirar o próprio acesso de master.']);
        }

        // Quem é da plataforma cria o primeiro master de qualquer empresa, e
        // a marca só se dá pelo comando. Trocar a senha ou o e-mail dele
        // (e pedir a senha nova pelo "esqueci") seria herdar esse poder com
        // dois cliques. O próprio troca pelo perfil; tirar o master ou
        // desativar continua aqui, e tira a plataforma junto.
        if ($usuario->plataforma && ! $usuario->is($request->user())
            && (filled($dados['password'] ?? null) || $dados['email'] !== mb_strtolower((string) $usuario->email))) {
            return back()->withInput()->withErrors(['email' => 'Este usuário é da plataforma: o e-mail e a senha dele só mudam pelo perfil dele.']);
        }

        $usuario->fill(collect($dados)->except('password')->all());

        $senhaNova = filled($dados['password'] ?? null);
        if ($senhaNova) {
            // Senha nova: as sessões de outros aparelhos saem (a senha entra
            // na marca do segundo fator), e os códigos errados de quem tinha
            // a antiga deixam de segurar a conta.
            $usuario->password = $dados['password'];
            $usuario->remember_token = null;
        }

        $usuario->save();

        if ($senhaNova) {
            LoginPendente::liberar($usuario);
            if ($usuario->is($request->user())) {
                DoisFatores::marcarSessao($request, $usuario);
            }
        }

        return redirect()->route('usuarios.index')->with('sucesso', "Os dados de {$usuario->name} foram salvos.");
    }

    public function desativar(Request $request, User $usuario): RedirectResponse
    {
        if ($usuario->is($request->user())) {
            return back()->with('erro', 'Você não pode desativar o próprio acesso.');
        }

        $usuario->forceFill(['desativado_em' => now(), 'remember_token' => null])->save();

        // Com as sessões no banco, quem estava dentro sai agora; nos outros
        // drivers, sai na próxima tela (BarraUsuarioDesativado).
        if (config('session.driver') === 'database') {
            DB::table(config('session.table', 'sessions'))->where('user_id', $usuario->id)->delete();
        }

        return back()->with('sucesso', "{$usuario->name} não entra mais. As notas dele continuam na lista, com o nome de quem emitiu.");
    }

    /**
     * Para quem perdeu o celular e os códigos de recuperação (11/12/2026):
     * no próximo login a pessoa liga o aplicativo de novo, só com a senha, e
     * a sessão aberta dela sai na tela seguinte (ExigeDoisFatores).
     *
     * O próprio master troca pelo perfil. Quem é da plataforma só pelo
     * comando no servidor: zerar e trocar a senha dele seria herdar a
     * plataforma, como na troca de senha acima.
     */
    public function zerarDoisFatores(Request $request, User $usuario): RedirectResponse
    {
        if ($usuario->is($request->user())) {
            return back()->with('erro', 'Para trocar o seu aparelho, use a verificação em duas etapas do seu perfil.');
        }

        if ($usuario->plataforma) {
            return back()->with('erro', 'Este usuário é da plataforma: a verificação dele só se zera pelo comando no servidor.');
        }

        DoisFatores::zerar($usuario);

        return back()->with('sucesso', "A verificação em duas etapas de {$usuario->name} foi zerada. No próximo login ele liga o aplicativo de novo.");
    }

    public function reativar(User $usuario): RedirectResponse
    {
        $usuario->forceFill(['desativado_em' => null])->save();

        return back()->with('sucesso', "{$usuario->name} pode entrar de novo, com a mesma senha de antes.");
    }

    /** @return array{name: string, email: string, papel: string, password?: string|null} */
    private function validar(Request $request, ?User $usuario): array
    {
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);

        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique(User::class)->ignore($usuario?->id)],
            'papel' => ['required', Rule::in(array_keys(User::PAPEIS))],
            'password' => [$usuario ? 'nullable' : 'required', 'confirmed', Password::defaults()],
        ], [
            'name.required' => 'Informe o nome.',
            'email.required' => 'Informe o e-mail, que é o login.',
            'email.email' => 'Esse e-mail não parece válido.',
            'email.unique' => 'Já existe um usuário com esse e-mail.',
            'papel.in' => 'Escolha um dos papéis.',
            'password.required' => 'Defina a senha inicial.',
            'password.confirmed' => 'A confirmação não bate com a senha.',
        ]);
    }
}

<?php

namespace App\Http\Controllers\Plataforma;

use App\Http\Controllers\Controller;
use App\Models\Empresa;
use App\Models\Perfil;
use App\Models\User;
use App\Services\Emissor\Nacional\Certificado;
use App\Services\Emissor\Nacional\ParametrizacaoIndisponivel;
use App\Services\Emissor\Nacional\ParametrizacaoMunicipal;
use App\Support\Documento;
use App\Support\EmpresaAtual;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * A aba Empresas, só da plataforma (multiempresa, decisões 7 e 12): o
 * cadastro assistido das empresas clientes.
 *
 * A plataforma não vê as notas dos clientes (11/12/2026): aqui aparecem os
 * dados da empresa, os perfis, os usuários e a situação do certificado, e
 * nada das notas além de "já emitiu", que trava os dados fiscais.
 *
 * A primeira versão só atende ME/EPP do Simples Nacional, com os tributos
 * apurados pelo Simples e sem regime especial (decisão 5): é o que a DPS de
 * hoje sabe montar, conferido nas notas da HelpFlux. Por isso a situação
 * no Simples não se escolhe; a tela pede a confirmação.
 */
class EmpresaController extends Controller
{
    /** opSimpNac 3 (ME/EPP), regApTribSN 1 (tudo pelo Simples), regEspTrib 0 (nenhum): os da HelpFlux. */
    public const SIMPLES_ME_EPP = ['op_simp_nac' => 3, 'reg_ap_trib_sn' => 1, 'reg_esp_trib' => 0];

    public function __construct(private ParametrizacaoMunicipal $parametrizacao) {}

    public function index(): View
    {
        $semEscopo = fn ($consulta) => $consulta->withoutGlobalScope('empresa');

        return view('plataforma.empresas.index', [
            'empresas' => Empresa::withCount(['perfis' => $semEscopo, 'usuarios' => $semEscopo])->orderBy('id')->get(),
        ]);
    }

    public function create(): View
    {
        return view('plataforma.empresas.form', ['empresa' => new Empresa(['serie_dps' => '00001']), 'travada' => false, 'cnpjTravado' => false]);
    }

    public function store(Request $request): RedirectResponse
    {
        $dados = $this->validar($request, null);
        $this->exigirConvenio($dados['codigo_municipio']);

        $empresa = Empresa::create($dados + self::SIMPLES_ME_EPP);

        return redirect()->route('plataforma.empresas.show', $empresa)->with('sucesso',
            "{$empresa->nome} cadastrada. Faltam os perfis (de notas reais dela), o primeiro master e, pelo master, o certificado.");
    }

    public function show(Empresa $empresa): View
    {
        return view('plataforma.empresas.show', [
            'empresa' => $empresa,
            'perfis' => EmpresaAtual::dentroDe($empresa->id, fn () => Perfil::naOrdem()->get()),
            'usuarios' => EmpresaAtual::dentroDe($empresa->id, fn () => User::orderByRaw('desativado_em is not null')->orderBy('name')->get()),
            'certificado' => Certificado::registroEmUso($empresa),
            'certificadoConfigurado' => Certificado::configurado($empresa),
        ]);
    }

    public function edit(Empresa $empresa): View
    {
        return view('plataforma.empresas.form', [
            'empresa' => $empresa,
            'travada' => $empresa->temNotas(),
            'cnpjTravado' => in_array('cnpj', $this->travados($empresa), true),
        ]);
    }

    public function update(Request $request, Empresa $empresa): RedirectResponse
    {
        // O que está travado não muda, nem se vier no formulário: vale o
        // gravado (o campo travado vai desabilitado e nem chega).
        $travados = $this->travados($empresa);
        $request->merge($empresa->only($travados));
        $dados = Arr::except($this->validar($request, $empresa), $travados);

        if (isset($dados['codigo_municipio']) && $dados['codigo_municipio'] !== $empresa->codigo_municipio) {
            $this->exigirConvenio($dados['codigo_municipio']);
            $this->exigirOsPerfisNoMunicipio($empresa, $dados['codigo_municipio'], $dados['nome_municipio']);
        }

        $empresa->update($dados);

        return redirect()->route('plataforma.empresas.show', $empresa)->with('sucesso', 'Os dados da empresa foram salvos.');
    }

    /** O convênio do município de novo, sem mudar nada: para conferir uma empresa já cadastrada. */
    public function conferirConvenio(Empresa $empresa): RedirectResponse
    {
        try {
            $problema = ParametrizacaoMunicipal::problemaNoConvenio($this->parametrizacao->convenio($empresa->codigo_municipio));
        } catch (ParametrizacaoIndisponivel $e) {
            return back()->with('erro', 'Não deu para conferir o convênio agora. '.$e->getMessage());
        }

        return $problema === null
            ? back()->with('sucesso', "{$empresa->nome_municipio} tem convênio com o Ambiente Nacional e aderiu ao emissor nacional.")
            : back()->with('erro', $problema);
    }

    /**
     * Os dados que a tela não troca mais (Empresa::temNotas): com nota, o
     * CNPJ, o município e a série; com certificado enviado, o CNPJ, que foi
     * conferido contra o dele.
     *
     * @return list<string>
     */
    private function travados(Empresa $empresa): array
    {
        $temNotas = $empresa->temNotas();

        return array_values(array_filter([
            ($temNotas || $empresa->temCertificadoEnviado()) ? 'cnpj' : null,
            ...($temNotas ? ['codigo_municipio', 'nome_municipio', 'serie_dps'] : []),
        ]));
    }

    /**
     * Os perfis já cadastrados foram conferidos nos serviços do município de
     * antes: no novo, o cTribNac de cada um precisa existir também.
     */
    private function exigirOsPerfisNoMunicipio(Empresa $empresa, string $municipio, string $nome): void
    {
        $codigos = EmpresaAtual::dentroDe($empresa->id, fn () => Perfil::pluck('codigo_tributacao_nacional')->unique()->all());

        if ($codigos === []) {
            return;
        }

        try {
            $faltam = array_diff($codigos, array_keys($this->parametrizacao->servicos($municipio, now('America/Sao_Paulo'))));
        } catch (ParametrizacaoIndisponivel $e) {
            throw ValidationException::withMessages(['codigo_municipio' => 'Não deu para conferir os perfis nos serviços do município agora. '.$e->getMessage()]);
        }

        if ($faltam !== []) {
            throw ValidationException::withMessages(['codigo_municipio' => "{$nome} não administra o serviço dos perfis desta empresa (".implode(', ', $faltam).'). Corrija os perfis antes de trocar o município.']);
        }
    }

    private function exigirConvenio(string $municipio): void
    {
        try {
            $problema = ParametrizacaoMunicipal::problemaNoConvenio($this->parametrizacao->convenio($municipio));
        } catch (ParametrizacaoIndisponivel $e) {
            $problema = 'Não deu para conferir o convênio do município agora. '.$e->getMessage();
        }

        if ($problema !== null) {
            throw ValidationException::withMessages(['codigo_municipio' => $problema]);
        }
    }

    /** @return array{cnpj: string, razao_social: string, nome: string, codigo_municipio: string, nome_municipio: string, serie_dps: string} */
    private function validar(Request $request, ?Empresa $empresa): array
    {
        // A série e o código do município valem como foram digitados (só
        // os espaços saem): tirar uma letra no meio de "1a2" faria outra
        // série sem aviso. O CNPJ perde só a máscara (Documento::limpar).
        $request->merge([
            'cnpj' => Documento::limpar($request->input('cnpj')),
            'codigo_municipio' => trim((string) $request->input('codigo_municipio')),
            'serie_dps' => trim((string) $request->input('serie_dps')),
        ]);

        $dados = $request->validate([
            'cnpj' => ['required', 'regex:/^[0-9A-Z]{12}\d{2}$/', Rule::unique(Empresa::class)->ignore($empresa?->id)],
            'razao_social' => ['required', 'string', 'max:255'],
            'nome' => ['required', 'string', 'max:60'],
            'codigo_municipio' => ['required', 'digits:7'],
            'nome_municipio' => ['required', 'string', 'max:255'],
            // A faixa de aplicativo próprio (decisão 10). A série que o
            // cliente já usa noutro sistema daria E0014 na primeira nota.
            'serie_dps' => ['bail', 'required', 'regex:/^\d{1,5}$/', function (string $campo, mixed $valor, \Closure $falha) {
                if ((int) $valor < 1 || (int) $valor > 49999) {
                    $falha('A série vai de 00001 a 49999 (a faixa de aplicativo próprio).');
                }
            }],
            'confirma_simples' => [$empresa ? 'nullable' : 'accepted'],
        ], [
            'cnpj.required' => 'Informe o CNPJ.',
            'cnpj.regex' => 'O CNPJ tem 14 caracteres.',
            'cnpj.unique' => 'Já existe uma empresa com esse CNPJ.',
            'razao_social.required' => 'Informe a razão social.',
            'nome.required' => 'Informe o nome curto, o que aparece nas telas.',
            'codigo_municipio.digits' => 'O código do município são os 7 dígitos do IBGE.',
            'nome_municipio.required' => 'Informe o município.',
            'serie_dps.regex' => 'A série tem só números, até 5 (como 00001).',
            'confirma_simples.accepted' => 'A primeira versão só atende ME ou EPP do Simples Nacional: confirme a situação da empresa.',
        ]);

        unset($dados['confirma_simples']);
        $dados['serie_dps'] = str_pad((string) (int) $dados['serie_dps'], 5, '0', STR_PAD_LEFT);

        return $dados;
    }
}

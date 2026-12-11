<?php

namespace App\Http\Controllers\Plataforma;

use App\Http\Controllers\Controller;
use App\Models\Empresa;
use App\Models\Nota;
use App\Models\Perfil;
use App\Services\Emissor\Nacional\ParametrizacaoIndisponivel;
use App\Services\Emissor\Nacional\ParametrizacaoMunicipal;
use App\Support\EmpresaAtual;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Os perfis de serviço de uma empresa, cadastrados pela plataforma
 * (multiempresa, decisão 4): é deles que sai todo código fiscal da nota.
 *
 * As regras do Perfil valem aqui como validação:
 *   - o cTribNac precisa estar entre os serviços que o município da empresa
 *     administra (conferido no ADN, ParametrizacaoMunicipal);
 *   - a tupla IBS/CBS vai inteira ou não vai, e só copiada de nota real do
 *     mesmo serviço e do mesmo prestador;
 *   - a procedência (de que notas os códigos saíram) é obrigatória;
 *   - com o cIndOp 100501 o perfil exige o endereço do tomador (E0239);
 *   - a chave não muda depois de criada: as notas e as aplicações guardam
 *     a chave, e trocá-la deixaria as de antes sem perfil.
 */
class PerfilController extends Controller
{
    public function __construct(private ParametrizacaoMunicipal $parametrizacao) {}

    public function create(Empresa $empresa): View
    {
        return view('plataforma.perfis.form', [
            'empresa' => $empresa,
            'perfil' => new Perfil(['manual' => true, 'local_prestacao_padrao' => 'prestador']),
            'usado' => false,
        ]);
    }

    public function store(Request $request, Empresa $empresa): RedirectResponse
    {
        $dados = $this->validar($request, $empresa, null);
        $this->exigirServicoDoMunicipio($empresa, $dados['codigo_tributacao_nacional']);

        $perfil = EmpresaAtual::dentroDe($empresa->id, fn () => Perfil::create($dados));

        return redirect()->route('plataforma.empresas.show', $empresa)->with('sucesso', "O perfil {$perfil->rotulo} foi cadastrado.");
    }

    public function edit(Empresa $empresa, int $perfil): View
    {
        $perfil = $this->perfilDa($empresa, $perfil);

        return view('plataforma.perfis.form', [
            'empresa' => $empresa,
            'perfil' => $perfil,
            'usado' => $this->usado($empresa, $perfil),
        ]);
    }

    public function update(Request $request, Empresa $empresa, int $perfil): RedirectResponse
    {
        $perfil = $this->perfilDa($empresa, $perfil);
        $dados = $this->validar($request, $empresa, $perfil);

        // Conferir de novo só o código que mudou: o ADN fora do ar não
        // impede corrigir o rótulo ou a descrição.
        if ($dados['codigo_tributacao_nacional'] !== $perfil->codigo_tributacao_nacional) {
            $this->exigirServicoDoMunicipio($empresa, $dados['codigo_tributacao_nacional']);
        }

        EmpresaAtual::dentroDe($empresa->id, fn () => $perfil->update($dados));

        return redirect()->route('plataforma.empresas.show', $empresa)->with('sucesso', "O perfil {$perfil->rotulo} foi salvo. Vale para as próximas notas.");
    }

    /** O perfil da empresa da rota; o de outra empresa não existe aqui. */
    private function perfilDa(Empresa $empresa, int $id): Perfil
    {
        return EmpresaAtual::dentroDe($empresa->id, fn () => Perfil::findOrFail($id));
    }

    /** Já saiu nota com ele, pela tela ou pela API. */
    private function usado(Empresa $empresa, Perfil $perfil): bool
    {
        return EmpresaAtual::dentroDe($empresa->id, fn () => Nota::where('perfil', $perfil->chave)->exists());
    }

    private function exigirServicoDoMunicipio(Empresa $empresa, string $codigo): void
    {
        try {
            $servicos = $this->parametrizacao->servicos($empresa->codigo_municipio, now('America/Sao_Paulo'));
        } catch (ParametrizacaoIndisponivel $e) {
            throw ValidationException::withMessages(['codigo_tributacao_nacional' => 'Não deu para conferir o código nos serviços do município agora. '.$e->getMessage()]);
        }

        if (! isset($servicos[$codigo])) {
            throw ValidationException::withMessages(['codigo_tributacao_nacional' => "{$empresa->nome_municipio} não tem o serviço {$codigo} entre os que administra hoje. Confira o código na nota real."]);
        }
    }

    /** @return array<string, mixed> */
    private function validar(Request $request, Empresa $empresa, ?Perfil $perfil): array
    {
        $digitos = fn (string $campo) => preg_replace('/\D/', '', (string) $request->input($campo));
        $nbs = $digitos('nbs');

        $request->merge([
            'chave' => $perfil?->chave ?? mb_strtolower(trim((string) $request->input('chave'))),
            'codigo_tributacao_nacional' => $digitos('codigo_tributacao_nacional'),
            // Com os pontos, como os da HelpFlux ("1.1103.22.00"); a DPS e a
            // Notaas levam só os dígitos (Perfil::nbsSemPontos).
            'nbs' => strlen($nbs) === 9 ? preg_replace('/^(\d)(\d{4})(\d{2})(\d{2})$/', '$1.$2.$3.$4', $nbs) : ($nbs === '' ? null : $request->input('nbs')),
            'aliquota' => str_replace(',', '.', trim((string) $request->input('aliquota'))),
            'ibscbs_cst' => $digitos('ibscbs_cst') ?: null,
            'ibscbs_classificacao_tributaria' => $digitos('ibscbs_classificacao_tributaria') ?: null,
            'ibscbs_indicador_operacao' => $digitos('ibscbs_indicador_operacao') ?: null,
            'manual' => $request->boolean('manual'),
            'exige_endereco_do_tomador' => $request->boolean('exige_endereco_do_tomador'),
        ]);

        $tupla = ['ibscbs_cst', 'ibscbs_classificacao_tributaria', 'ibscbs_indicador_operacao'];
        $resto = fn (string $campo) => implode(',', array_diff($tupla, [$campo]));

        return $request->validate([
            'chave' => ['required', 'string', 'max:40', 'regex:/^[a-z][a-z0-9_]*$/',
                Rule::unique(Perfil::class)->where('empresa_id', $empresa->id)->ignore($perfil?->id)],
            'rotulo' => ['required', 'string', 'max:80'],
            'item_lista_servico' => ['nullable', 'string', 'regex:/^\d{1,2}\.\d{2}$/'],
            'codigo_tributacao_nacional' => ['required', 'digits:6'],
            'nbs' => ['nullable', 'regex:/^\d\.\d{4}\.\d{2}\.\d{2}$/'],
            'descricao_padrao' => ['required', 'string', 'max:255'],
            'local_prestacao_padrao' => ['required', Rule::in(['prestador', 'tomador'])],
            // Duas casas, como a coluna: com mais, o banco arredondaria calado.
            'aliquota' => ['required', 'decimal:0,2', 'between:0,5'],
            'manual' => ['boolean'],
            // No cIndOp 100501 (software e desenvolvimento) o IBS incide no
            // endereço do tomador, e a DPS sem ele é recusada (E0239).
            'exige_endereco_do_tomador' => ['boolean', 'accepted_if:ibscbs_indicador_operacao,100501'],
            'ibscbs_cst' => ['nullable', 'digits:3', 'required_with:'.$resto('ibscbs_cst')],
            'ibscbs_classificacao_tributaria' => ['nullable', 'digits:6', 'required_with:'.$resto('ibscbs_classificacao_tributaria')],
            'ibscbs_indicador_operacao' => ['nullable', 'digits:6', 'required_with:'.$resto('ibscbs_indicador_operacao')],
            'procedencia' => ['required', 'string', 'min:20', 'max:2000'],
        ], [
            'chave.regex' => 'A chave é em minúsculas, sem espaço nem acento (como "software" ou "consultoria_ti").',
            'chave.unique' => 'Esta empresa já tem um perfil com essa chave.',
            'rotulo.required' => 'Informe o nome do serviço, o que aparece na tela de emissão.',
            'item_lista_servico.regex' => 'O item da LC 116 é como "1.05" ou "4.10".',
            'codigo_tributacao_nacional.required' => 'Informe o código de tributação nacional (cTribNac).',
            'codigo_tributacao_nacional.digits' => 'O código de tributação nacional tem 6 dígitos (como 010501).',
            'nbs.regex' => 'O NBS tem 9 dígitos (como 1.1103.22.00).',
            'descricao_padrao.required' => 'Informe a descrição que a nota sugere.',
            'aliquota.between' => 'A alíquota do ISS vai de 0 a 5%.',
            'aliquota.decimal' => 'A alíquota do ISS tem no máximo duas casas (como 2,01).',
            'exige_endereco_do_tomador.accepted_if' => 'Com o indicador da operação 100501 o IBS incide no endereço do cliente: marque "Exige o endereço do cliente" (sem ele a DPS é recusada, E0239).',
            'ibscbs_cst.required_with' => 'A tupla IBS/CBS vai inteira ou não vai: falta o CST.',
            'ibscbs_classificacao_tributaria.required_with' => 'A tupla IBS/CBS vai inteira ou não vai: falta a classificação tributária.',
            'ibscbs_indicador_operacao.required_with' => 'A tupla IBS/CBS vai inteira ou não vai: falta o indicador da operação.',
            'ibscbs_cst.digits' => 'O CST do IBS/CBS tem 3 dígitos.',
            'ibscbs_classificacao_tributaria.digits' => 'A classificação tributária tem 6 dígitos.',
            'ibscbs_indicador_operacao.digits' => 'O indicador da operação tem 6 dígitos.',
            'procedencia.required' => 'Diga de que nota real do portal os códigos saíram (número, data e prestador).',
            'procedencia.min' => 'Diga de que nota real do portal os códigos saíram (número, data e prestador).',
        ]);
    }
}

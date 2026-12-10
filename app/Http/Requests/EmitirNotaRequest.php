<?php

namespace App\Http\Requests;

use App\Models\Empresa;
use App\Rules\ValidCpfCnpj;
use App\Services\Emissor\Emissores;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * O que a tela de emissão aceita.
 *
 * Repare no que NÃO está aqui: perfil de serviço, código de tributação, item
 * da lista, alíquota. Nada disso vem do formulário. São dados fiscais que
 * saem de `config/fiscal.php`, e aceitá-los do navegador seria deixar a nota
 * ser emitida com o código que o cliente digitasse.
 */
class EmitirNotaRequest extends FormRequest
{
    /**
     * O valor chega da tela com a máscara de reais ("1.500,00") e vira o
     * número que a validação e a coluna entendem. Sem vírgula ele já veio
     * como número ("1500.00") e fica como está: tirar o ponto aí
     * multiplicaria o valor por cem.
     */
    protected function prepareForValidation(): void
    {
        $valor = (string) $this->input('valor', '');

        if (str_contains($valor, ',')) {
            $this->merge(['valor' => str_replace(['R$', ' ', '.', ','], ['', '', '', '.'], $valor)]);
        }

        // Só o admin escolhe por onde a nota sai; a emissora segue o
        // FISCAL_EMISSOR, mesmo que o campo chegue no corpo.
        if (! $this->user()?->ehAdmin()) {
            $this->merge(['emissor' => null]);
        }
    }

    public function rules(): array
    {
        // Pelo Portal Nacional, o software e o desenvolvimento exigem o
        // endereço inteiro do tomador (E0239). Escolhido o portal, a falta é
        // recusada aqui, e não desviada em silêncio para a Notaas
        // (Emissores::paraNovaNota), o que contrariaria a escolha.
        // Outra empresa só tem o portal (Emissores::gatewayDesejado).
        $exigeEndereco = Rule::requiredIf(fn () => ($this->input('emissor') === 'nacional' || $this->user()->empresa_id !== Empresa::PRINCIPAL)
            && (bool) config('fiscal.perfis.'.$this->input('perfil').'.exige_endereco_do_tomador'));

        return [
            // O formulário escolhe ENTRE os perfis definidos no servidor, e
            // nunca os códigos em si. Perfil desconhecido é recusado aqui, e
            // perfil que só sai automático (licenciamento de SaaS) também:
            // emitir à mão o que a cobrança já emite é nota em duplicidade.
            'perfil' => ['required', Rule::in($this->perfisManuais())],

            'tomador_tipo' => ['required', Rule::in(['pf', 'pj'])],
            'tomador_documento' => ['required', 'string', new ValidCpfCnpj],
            'tomador_nome' => ['required', 'string', 'max:255'],
            'tomador_email' => ['nullable', 'email', 'max:255'],

            'tomador_cep' => [$exigeEndereco, 'nullable', 'string', 'max:9'],
            'tomador_logradouro' => [$exigeEndereco, 'nullable', 'string', 'max:255'],
            'tomador_numero' => ['nullable', 'string', 'max:20'],
            'tomador_complemento' => ['nullable', 'string', 'max:255'],
            'tomador_bairro' => [$exigeEndereco, 'nullable', 'string', 'max:255'],
            'tomador_cidade' => ['required', 'string', 'max:255'],
            'tomador_uf' => ['required', 'string', 'size:2'],
            'tomador_ibge' => [$exigeEndereco, 'nullable', 'string', 'size:7'],

            // Onde o atendimento foi feito. Vira o local da prestação, que pode
            // divergir do município onde o ISS é devido.
            'local_prestacao_nome' => ['required', 'string', 'max:255'],
            'local_prestacao_ibge' => ['required', 'string', 'size:7'],

            'descricao' => ['required', 'string', 'max:1000'],
            // O teto é o da coluna (decimal 10,2), como na API: passar dele
            // era erro de banco, uma tela de erro em vez de uma recusa.
            'valor' => ['required', 'numeric', 'min:0.01', 'max:99999999.99'],

            // Por onde a nota sai, entre os gateways disponíveis. Vazio segue
            // o FISCAL_EMISSOR. Não é código fiscal: a tributação continua
            // saindo de config/fiscal.php pelo perfil.
            'emissor' => ['nullable', Rule::in(array_keys(Emissores::disponiveis($this->user()->empresa)))],

            // O identificador do formulário aberto, contra o clique duplo.
            // Opcional: uma tela aberta antes do deploy chega sem ele.
            'envio' => ['nullable', 'uuid'],
        ];
    }

    /**
     * Perfis que se emitem à mão.
     *
     * @return array<int, string>
     */
    private function perfisManuais(): array
    {
        return collect(config('fiscal.perfis'))
            ->filter(fn ($perfil) => $perfil['manual'] ?? true)
            ->keys()
            ->all();
    }

    public function messages(): array
    {
        return [
            'perfil.required' => 'Escolha o tipo de serviço da nota.',
            'perfil.in' => 'Esse tipo de serviço não pode ser emitido por aqui.',
            'valor.min' => 'O valor da nota precisa ser maior que zero.',
            'valor.max' => 'O valor passa do limite de uma nota (R$ 99.999.999,99).',
            'local_prestacao_ibge.required' => 'Escolha onde o atendimento foi feito (o CEP preenche o município).',
            'tomador_cidade.required' => 'A cidade do cliente é obrigatória na nota.',
            'tomador_uf.required' => 'A UF do cliente é obrigatória na nota.',
            'emissor.in' => 'Esse emissor não está disponível agora.',
            'tomador_cep.required' => 'O Portal Nacional exige o CEP do cliente neste serviço.',
            'tomador_logradouro.required' => 'O Portal Nacional exige o logradouro do cliente neste serviço.',
            'tomador_bairro.required' => 'O Portal Nacional exige o bairro do cliente neste serviço.',
            'tomador_ibge.required' => 'Não achamos o município pelo CEP, e o Portal Nacional exige ele neste serviço. Confira o CEP.',
        ];
    }
}

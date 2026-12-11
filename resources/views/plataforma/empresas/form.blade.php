<x-app-layout>
    @php
        $nova = ! $empresa->exists;
        $campo = 'w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-emerald-500 focus:ring-emerald-500 disabled:bg-gray-50 disabled:text-gray-500';
        $inicial = [
            'cnpj' => old('cnpj', $empresa->cnpj ? \App\Support\Documento::formatar($empresa->cnpj) : ''),
            'razao' => old('razao_social', $empresa->razao_social ?? ''),
            'ibge' => old('codigo_municipio', $empresa->codigo_municipio ?? ''),
            'municipio' => old('nome_municipio', $empresa->nome_municipio ?? ''),
        ];
    @endphp

    <x-slot name="header">
        <h2 class="text-2xl font-semibold leading-tight text-white">{{ $nova ? 'Nova empresa' : $empresa->nome }}</h2>
        <p class="mt-1 text-sm text-emerald-200">{{ $nova ? 'O emitente: um CNPJ, uma empresa.' : 'Dados do emitente.' }}</p>
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-3xl px-4 sm:px-6 lg:px-8">
            <form method="POST" action="{{ $nova ? route('plataforma.empresas.store') : route('plataforma.empresas.update', $empresa) }}"
                  x-data="cadastroDaEmpresa(@js($inicial))" class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-emerald-900/5">
                @csrf
                @unless($nova) @method('PUT') @endunless

                <x-cabecalho-da-secao icone="cliente" titulo="Emitente" subtitulo="Os dados que vão nas notas da empresa." />

                @if($travada)
                    <p class="mb-4 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                        Esta empresa já emitiu: CNPJ, município e série ficam como estão. Empresa que mudou de CNPJ é outra empresa.
                    </p>
                @elseif($cnpjTravado)
                    <p class="mb-4 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                        O certificado desta empresa já foi enviado e conferido contra este CNPJ, que por isso fica como está.
                    </p>
                @endif

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div>
                        <label for="cnpj" class="mb-1.5 block text-sm font-medium text-gray-700">CNPJ <span class="text-red-500">*</span></label>
                        <div class="flex gap-2">
                            <input id="cnpj" name="cnpj" type="text" required maxlength="18" x-model="cnpj" @disabled($cnpjTravado) class="{{ $campo }}">
                            @unless($cnpjTravado)
                                <button type="button" @click="buscar()" :disabled="buscando"
                                        class="whitespace-nowrap rounded-lg border border-emerald-200 px-3 text-sm font-medium text-emerald-700 transition hover:bg-emerald-50 disabled:opacity-50">
                                    <span x-text="buscando ? 'Buscando…' : 'Buscar na Receita'"></span>
                                </button>
                            @endunless
                        </div>
                        <p x-show="aviso" x-text="aviso" class="mt-1 text-xs text-amber-700"></p>
                        @error('cnpj') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="nome" class="mb-1.5 block text-sm font-medium text-gray-700">Nome curto <span class="text-red-500">*</span></label>
                        <input id="nome" name="nome" type="text" required maxlength="60" value="{{ old('nome', $empresa->nome) }}" class="{{ $campo }}">
                        <p class="mt-1 text-xs text-gray-500">O que aparece nas telas, como "HelpFlux".</p>
                        @error('nome') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="sm:col-span-2">
                        <label for="razao_social" class="mb-1.5 block text-sm font-medium text-gray-700">Razão social <span class="text-red-500">*</span></label>
                        <input id="razao_social" name="razao_social" type="text" required maxlength="255" x-model="razao" class="{{ $campo }}">
                        @error('razao_social') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="nome_municipio" class="mb-1.5 block text-sm font-medium text-gray-700">Município <span class="text-red-500">*</span></label>
                        <input id="nome_municipio" name="nome_municipio" type="text" required maxlength="255" x-model="municipio" @disabled($travada) class="{{ $campo }}">
                        @error('nome_municipio') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="codigo_municipio" class="mb-1.5 block text-sm font-medium text-gray-700">Código IBGE do município <span class="text-red-500">*</span></label>
                        <input id="codigo_municipio" name="codigo_municipio" type="text" required inputmode="numeric" maxlength="7" x-model="ibge" @disabled($travada) class="{{ $campo }}">
                        <p class="mt-1 text-xs text-gray-500">Ao salvar, o convênio do município com o Ambiente Nacional é conferido no ADN.</p>
                        @error('codigo_municipio') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="serie_dps" class="mb-1.5 block text-sm font-medium text-gray-700">Série da DPS <span class="text-red-500">*</span></label>
                        <input id="serie_dps" name="serie_dps" type="text" required inputmode="numeric" maxlength="5" value="{{ old('serie_dps', $empresa->serie_dps) }}" @disabled($travada) class="{{ $campo }}">
                        <p class="mt-1 text-xs text-gray-500">De 00001 a 49999. Pergunte qual série a empresa já usa noutro sistema e escolha outra: a mesma DPS duas vezes é recusada.</p>
                        @error('serie_dps') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                </div>

                <div class="mt-6 rounded-lg border border-gray-200 bg-gray-50 px-4 py-3 text-sm">
                    <p class="font-medium text-gray-800">Simples Nacional, ME ou EPP</p>
                    <p class="mt-0.5 text-gray-600">Tributos federais e municipal apurados pelo Simples, sem regime especial: o caso que a DPS de hoje sabe montar. MEI, lucro presumido e lucro real ainda não emitem por aqui.</p>
                    @if($nova)
                        <label class="mt-3 flex items-start gap-2">
                            <input type="checkbox" name="confirma_simples" value="1" @checked(old('confirma_simples')) class="mt-0.5 rounded border-gray-300 text-emerald-600 focus:ring-emerald-500">
                            <span class="text-gray-700">Confirmei que a empresa é ME ou EPP do Simples Nacional, com tudo apurado pelo Simples.</span>
                        </label>
                        @error('confirma_simples') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    @endif
                </div>

                <div class="mt-6 flex items-center justify-end gap-4">
                    <a href="{{ $nova ? route('plataforma.empresas.index') : route('plataforma.empresas.show', $empresa) }}" class="text-sm font-medium text-gray-500 hover:text-gray-700">Voltar</a>
                    <button type="submit" class="rounded-lg bg-emerald-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-emerald-700">
                        {{ $nova ? 'Cadastrar empresa' : 'Salvar' }}
                    </button>
                </div>
            </form>
        </div>
    </div>

    @push('scripts')
    <script>
        // A Receita preenche razão social e município; o CEP dela traz o nome
        // do município com acento, como as notas mostram. A busca é
        // conveniência: falhou, os campos seguem editáveis.
        function cadastroDaEmpresa(inicial) {
            return {
                ...inicial,
                buscando: false,
                aviso: '',
                async buscar() {
                    const cnpj = this.cnpj.replace(/[^0-9A-Za-z]/g, '').toUpperCase();
                    this.aviso = '';
                    if (cnpj.length !== 14) { this.aviso = 'O CNPJ tem 14 caracteres.'; return; }

                    this.buscando = true;
                    try {
                        const r = await fetch(`/consultas/cnpj/${cnpj}`, { headers: { Accept: 'application/json' } });
                        if (r.status !== 200) { this.aviso = 'Não achamos esse CNPJ na Receita. Preencha na mão.'; return; }
                        const d = await r.json();
                        this.razao = d.nome || this.razao;
                        this.municipio = d.cidade || this.municipio;
                        this.ibge = d.ibge || this.ibge;
                        if (d.situacao && d.situacao.toUpperCase() !== 'ATIVA') {
                            this.aviso = `Atenção: na Receita Federal este CNPJ consta como ${d.situacao}.`;
                        }
                        if (d.cep) {
                            const c = await fetch(`/consultas/cep/${d.cep}`);
                            if (c.ok) {
                                const e = await c.json();
                                this.municipio = e.cidade || this.municipio;
                                this.ibge = e.ibge || this.ibge;
                            }
                        }
                    } catch (e) {
                        this.aviso = 'A busca não respondeu. Preencha na mão.';
                    } finally {
                        this.buscando = false;
                    }
                },
            };
        }
    </script>
    @endpush
</x-app-layout>

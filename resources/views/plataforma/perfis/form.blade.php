<x-app-layout>
    @php
        $novo = ! $perfil->exists;
        $campo = 'w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-emerald-500 focus:ring-emerald-500 disabled:bg-gray-50 disabled:text-gray-500';
        $rotulo = 'mb-1.5 block text-sm font-medium text-gray-700';
        $ajuda = 'mt-1 text-xs text-gray-500';
        $local = old('local_prestacao_padrao', $perfil->local_prestacao_padrao);
    @endphp

    <x-slot name="header">
        <h2 class="text-2xl font-semibold leading-tight text-white">{{ $novo ? 'Novo perfil' : $perfil->rotulo }}</h2>
        <p class="mt-1 text-sm text-emerald-200">{{ $empresa->nome }}: os códigos fiscais de um serviço, copiados de uma nota real dela.</p>
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-3xl px-4 sm:px-6 lg:px-8">
            <form method="POST" action="{{ $novo ? route('plataforma.perfis.store', $empresa) : route('plataforma.perfis.update', [$empresa, $perfil->id]) }}"
                  class="space-y-6">
                @csrf
                @unless($novo) @method('PUT') @endunless

                @if($usado)
                    <p class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                        Já saiu nota com este perfil. A mudança vale para as próximas; as que já saíram não mudam.
                    </p>
                @endif

                <div class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-emerald-900/5">
                    <x-cabecalho-da-secao icone="servico" titulo="Serviço" subtitulo="Como ele aparece na tela de emissão." />
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <label for="rotulo" class="{{ $rotulo }}">Nome do serviço <span class="text-red-500">*</span></label>
                            <input id="rotulo" name="rotulo" type="text" required maxlength="80" value="{{ old('rotulo', $perfil->rotulo) }}" class="{{ $campo }}">
                            @error('rotulo') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="chave" class="{{ $rotulo }}">Chave <span class="text-red-500">*</span></label>
                            <input id="chave" name="chave" type="text" required maxlength="40" value="{{ old('chave', $perfil->chave) }}" @disabled(! $novo) class="{{ $campo }}">
                            <p class="{{ $ajuda }}">{{ $novo ? 'Em minúsculas, como "software". Vai nas notas e nas aplicações da API, e não muda depois.' : 'Não muda: as notas e as aplicações guardam a chave.' }}</p>
                            @error('chave') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div class="sm:col-span-2">
                            <label for="descricao_padrao" class="{{ $rotulo }}">Descrição sugerida <span class="text-red-500">*</span></label>
                            <input id="descricao_padrao" name="descricao_padrao" type="text" required maxlength="255" value="{{ old('descricao_padrao', $perfil->descricao_padrao) }}" class="{{ $campo }}">
                            <p class="{{ $ajuda }}">O texto do serviço que a tela e a API usam quando ninguém escreve outro.</p>
                            @error('descricao_padrao') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <span class="{{ $rotulo }}">Local da prestação sugerido</span>
                            <div class="flex gap-4 text-sm text-gray-700">
                                <label class="flex items-center gap-2"><input type="radio" name="local_prestacao_padrao" value="prestador" @checked($local === 'prestador') class="border-gray-300 text-emerald-600 focus:ring-emerald-500"> Município da empresa</label>
                                <label class="flex items-center gap-2"><input type="radio" name="local_prestacao_padrao" value="tomador" @checked($local === 'tomador') class="border-gray-300 text-emerald-600 focus:ring-emerald-500"> Onde o cliente está</label>
                            </div>
                            <p class="{{ $ajuda }}">Só a sugestão: a nota grava o município escolhido.</p>
                            @error('local_prestacao_padrao') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div class="space-y-2 text-sm text-gray-700">
                            <input type="hidden" name="manual" value="0">
                            <label class="flex items-start gap-2"><input type="checkbox" name="manual" value="1" @checked(old('manual', $perfil->manual)) class="mt-0.5 rounded border-gray-300 text-emerald-600 focus:ring-emerald-500"> <span>Aparece na tela de emissão <span class="block text-xs text-gray-500">Desmarque para o que só sai pela API, para ninguém emitir de novo à mão.</span></span></label>
                            <input type="hidden" name="exige_endereco_do_tomador" value="0">
                            <label class="flex items-start gap-2"><input type="checkbox" name="exige_endereco_do_tomador" value="1" @checked(old('exige_endereco_do_tomador', $perfil->exige_endereco_do_tomador)) class="mt-0.5 rounded border-gray-300 text-emerald-600 focus:ring-emerald-500"> <span>Exige o endereço do cliente <span class="block text-xs text-gray-500">Quando o IBS incide no endereço do tomador (como o cIndOp 100501): a DPS sem ele é recusada (E0239).</span></span></label>
                        </div>
                    </div>
                </div>

                <div class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-emerald-900/5">
                    <x-cabecalho-da-secao icone="valor" titulo="Tributação" subtitulo="Copiada campo a campo de uma nota real da empresa, emitida no portal para este serviço." />
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                        <div>
                            <label for="codigo_tributacao_nacional" class="{{ $rotulo }}">cTribNac <span class="text-red-500">*</span></label>
                            <input id="codigo_tributacao_nacional" name="codigo_tributacao_nacional" type="text" required inputmode="numeric" maxlength="6" value="{{ old('codigo_tributacao_nacional', $perfil->codigo_tributacao_nacional) }}" class="{{ $campo }}">
                            <p class="{{ $ajuda }}">Conferido nos serviços de {{ $empresa->nome_municipio }} no ADN.</p>
                            @error('codigo_tributacao_nacional') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="nbs" class="{{ $rotulo }}">NBS</label>
                            <input id="nbs" name="nbs" type="text" maxlength="12" value="{{ old('nbs', $perfil->nbs) }}" class="{{ $campo }}">
                            @error('nbs') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="item_lista_servico" class="{{ $rotulo }}">Item da LC 116</label>
                            <input id="item_lista_servico" name="item_lista_servico" type="text" maxlength="5" value="{{ old('item_lista_servico', $perfil->item_lista_servico) }}" class="{{ $campo }}">
                            <p class="{{ $ajuda }}">Só para gente ler: não vai na nota.</p>
                            @error('item_lista_servico') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="aliquota" class="{{ $rotulo }}">Alíquota do ISS (%) <span class="text-red-500">*</span></label>
                            <input id="aliquota" name="aliquota" type="text" required inputmode="decimal" maxlength="5" value="{{ old('aliquota', $perfil->aliquota) }}" class="{{ $campo }}">
                            <p class="{{ $ajuda }}">O ISS (2,01 na HelpFlux), não a alíquota do Simples. A DPS do Portal Nacional não o leva.</p>
                            @error('aliquota') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    <p class="mb-2 mt-6 text-sm font-medium text-gray-700">IBS/CBS</p>
                    <p class="mb-3 text-xs text-gray-500">Os três ou nenhum, e só copiados de uma nota real do mesmo serviço e do mesmo prestador. Sem nota real, deixe em branco: a nota sai sem o grupo.</p>
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                        <div>
                            <label for="ibscbs_cst" class="{{ $rotulo }}">CST</label>
                            <input id="ibscbs_cst" name="ibscbs_cst" type="text" inputmode="numeric" maxlength="3" value="{{ old('ibscbs_cst', $perfil->ibscbs_cst) }}" class="{{ $campo }}">
                            @error('ibscbs_cst') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="ibscbs_classificacao_tributaria" class="{{ $rotulo }}">Classificação tributária</label>
                            <input id="ibscbs_classificacao_tributaria" name="ibscbs_classificacao_tributaria" type="text" inputmode="numeric" maxlength="6" value="{{ old('ibscbs_classificacao_tributaria', $perfil->ibscbs_classificacao_tributaria) }}" class="{{ $campo }}">
                            @error('ibscbs_classificacao_tributaria') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="ibscbs_indicador_operacao" class="{{ $rotulo }}">Indicador da operação</label>
                            <input id="ibscbs_indicador_operacao" name="ibscbs_indicador_operacao" type="text" inputmode="numeric" maxlength="6" value="{{ old('ibscbs_indicador_operacao', $perfil->ibscbs_indicador_operacao) }}" class="{{ $campo }}">
                            @error('ibscbs_indicador_operacao') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    <div class="mt-6">
                        <label for="procedencia" class="{{ $rotulo }}">Procedência <span class="text-red-500">*</span></label>
                        <textarea id="procedencia" name="procedencia" rows="3" required maxlength="2000" class="{{ $campo }}">{{ old('procedencia', $perfil->procedencia) }}</textarea>
                        <p class="{{ $ajuda }}">De que nota real do portal os códigos saíram: número, data e prestador. É o que se confere quando uma nota sai diferente.</p>
                        @error('procedencia') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                </div>

                <div class="flex items-center justify-end gap-4">
                    <a href="{{ route('plataforma.empresas.show', $empresa) }}" class="text-sm font-medium text-gray-500 hover:text-gray-700">Voltar</a>
                    <button type="submit" class="rounded-lg bg-emerald-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-emerald-700">
                        {{ $novo ? 'Cadastrar perfil' : 'Salvar' }}
                    </button>
                </div>
            </form>
        </div>
    </div>
</x-app-layout>

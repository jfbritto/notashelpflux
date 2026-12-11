<x-app-layout>
    @php
        $temMaster = $usuarios->contains(fn ($u) => $u->ehAdmin() && $u->estaAtivo());
        $passos = [
            ['Perfis de serviço, de notas reais da empresa', $perfis->isNotEmpty()],
            ['O primeiro master', $temMaster],
            ['O certificado A1, enviado pelo master na aba Certificado', $certificadoConfigurado],
        ];
    @endphp

    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div>
                <h2 class="text-2xl font-semibold leading-tight text-white">{{ $empresa->nome }}</h2>
                <p class="mt-1 text-sm text-emerald-200">{{ $empresa->razao_social }} · {{ \App\Support\Documento::formatar($empresa->cnpj) }}</p>
            </div>
            <a href="{{ route('plataforma.empresas.index') }}" class="text-sm font-medium text-emerald-100 hover:text-white">Todas as empresas</a>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-5xl space-y-6 px-4 sm:px-6 lg:px-8">
            @if(session('sucesso'))
                <p class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ session('sucesso') }}</p>
            @endif
            @if(session('erro'))
                <p class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ session('erro') }}</p>
            @endif

            @if(collect($passos)->contains(fn ($p) => ! $p[1]))
                <div class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-emerald-900/5">
                    <x-cabecalho-da-secao icone="aviso" titulo="Para a primeira nota" subtitulo="O que falta para esta empresa emitir." />
                    <ul class="space-y-2 text-sm">
                        @foreach($passos as [$passo, $feito])
                            <li class="flex items-center gap-2 {{ $feito ? 'text-gray-400 line-through' : 'text-gray-800' }}">
                                <span class="h-2 w-2 rounded-full {{ $feito ? 'bg-emerald-400' : 'bg-amber-400' }}"></span>{{ $passo }}
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <div class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-emerald-900/5">
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <x-cabecalho-da-secao icone="cliente" titulo="Emitente" subtitulo="Simples Nacional, ME ou EPP, tudo apurado pelo Simples." />
                    <div class="flex items-center gap-3">
                        <form method="POST" action="{{ route('plataforma.empresas.convenio', $empresa) }}">
                            @csrf
                            <button type="submit" class="text-xs font-medium text-gray-500 hover:text-emerald-700">Conferir convênio</button>
                        </form>
                        <a href="{{ route('plataforma.empresas.edit', $empresa) }}" class="text-xs font-medium text-emerald-700 hover:text-emerald-800">Editar</a>
                    </div>
                </div>
                <dl class="grid grid-cols-1 gap-4 text-sm sm:grid-cols-3">
                    <div>
                        <dt class="text-xs text-gray-500">Município</dt>
                        <dd class="text-gray-800">{{ $empresa->nome_municipio }} <span class="text-gray-400">({{ $empresa->codigo_municipio }})</span></dd>
                    </div>
                    <div>
                        <dt class="text-xs text-gray-500">Série da DPS</dt>
                        <dd class="tabular-nums text-gray-800">{{ $empresa->serie_dps }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-gray-500">Certificado A1</dt>
                        <dd class="text-gray-800">
                            @if($certificado)
                                Enviado, válido até {{ $certificado->valido_ate->setTimezone('America/Sao_Paulo')->format('d/m/Y') }}
                            @elseif($certificadoConfigurado)
                                O arquivo do servidor
                            @else
                                <span class="text-amber-700">Ainda não enviado</span>
                            @endif
                        </dd>
                    </div>
                </dl>
            </div>

            <div class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-emerald-900/5">
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <x-cabecalho-da-secao icone="servico" titulo="Perfis de serviço" subtitulo="Todo código fiscal da nota sai daqui, nunca do formulário nem da API." />
                    <a href="{{ route('plataforma.perfis.create', $empresa) }}" class="text-xs font-medium text-emerald-700 hover:text-emerald-800">Novo perfil</a>
                </div>
                @if($perfis->isEmpty())
                    <p class="text-sm text-gray-500">Nenhum perfil ainda. Sem perfil, a empresa não emite pela tela nem pela API.</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="border-b border-gray-100">
                                <tr>
                                    <th class="py-2 pr-4 text-left text-xs font-semibold uppercase tracking-wider text-gray-500">Serviço</th>
                                    <th class="py-2 pr-4 text-left text-xs font-semibold uppercase tracking-wider text-gray-500">cTribNac</th>
                                    <th class="py-2 pr-4 text-left text-xs font-semibold uppercase tracking-wider text-gray-500">IBS/CBS</th>
                                    <th class="py-2 pr-4 text-left text-xs font-semibold uppercase tracking-wider text-gray-500">Na tela</th>
                                    <th class="py-2"></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-50">
                                @foreach($perfis as $perfil)
                                    <tr data-perfil="{{ $perfil->chave }}">
                                        <td class="py-3 pr-4">
                                            <p class="font-medium text-gray-800">{{ $perfil->rotulo }}</p>
                                            <p class="text-xs text-gray-400">{{ $perfil->chave }}</p>
                                        </td>
                                        <td class="whitespace-nowrap py-3 pr-4 tabular-nums text-gray-700">{{ $perfil->codigo_tributacao_nacional }}</td>
                                        <td class="whitespace-nowrap py-3 pr-4 tabular-nums text-gray-700">
                                            {{ $perfil->temIbsCbs() ? "{$perfil->ibscbs_cst} / {$perfil->ibscbs_classificacao_tributaria} / {$perfil->ibscbs_indicador_operacao}" : 'sem o grupo' }}
                                        </td>
                                        <td class="whitespace-nowrap py-3 pr-4 text-gray-700">{{ $perfil->manual ? 'Sim' : 'Só pela API' }}</td>
                                        <td class="py-3 text-right">
                                            <a href="{{ route('plataforma.perfis.edit', [$empresa, $perfil->id]) }}" class="text-xs font-medium text-gray-500 hover:text-emerald-700">Editar</a>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>

            <div class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-emerald-900/5">
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <x-cabecalho-da-secao icone="usuarios" titulo="Usuários" subtitulo="A plataforma cria só o primeiro master; os outros usuários são criados por ele." />
                    @unless($temMaster)
                        <a href="{{ route('plataforma.masters.create', $empresa) }}" class="text-xs font-medium text-emerald-700 hover:text-emerald-800">Primeiro master</a>
                    @endunless
                </div>
                @if($usuarios->isEmpty())
                    <p class="text-sm text-gray-500">Ninguém ainda. Crie o primeiro master.</p>
                @else
                    <ul class="divide-y divide-gray-50 text-sm">
                        @foreach($usuarios as $usuario)
                            <li class="flex items-center justify-between py-2.5 {{ $usuario->estaAtivo() ? '' : 'opacity-60' }}">
                                <span>
                                    <span class="font-medium text-gray-800">{{ $usuario->name }}</span>
                                    <span class="ml-2 text-xs text-gray-400">{{ $usuario->email }}</span>
                                </span>
                                <span class="text-xs text-gray-500">{{ $usuario->rotuloDoPapel() }}{{ $usuario->estaAtivo() ? '' : ', desativado' }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </div>
    </div>
</x-app-layout>

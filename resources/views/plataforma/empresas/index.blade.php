<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div>
                <h2 class="text-2xl font-semibold leading-tight text-white">Empresas</h2>
                <p class="mt-1 text-sm text-emerald-200">Quem emite pelo sistema. As notas de cada uma ficam só com ela.</p>
            </div>
            <a href="{{ route('plataforma.empresas.create') }}" class="inline-flex items-center gap-2 rounded-lg bg-white px-4 py-2.5 text-sm font-semibold text-emerald-800 shadow-sm transition hover:bg-emerald-50">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                Nova empresa
            </a>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-5xl px-4 sm:px-6 lg:px-8">
            @if(session('sucesso'))
                <p class="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ session('sucesso') }}</p>
            @endif

            <div class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-emerald-900/5">
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="border-b border-emerald-100 bg-emerald-50/60">
                            <tr>
                                <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-gray-500">Empresa</th>
                                <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-gray-500">Município</th>
                                <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-gray-500">Série</th>
                                <th class="px-6 py-3 text-right text-xs font-semibold uppercase tracking-wider text-gray-500">Perfis</th>
                                <th class="px-6 py-3 text-right text-xs font-semibold uppercase tracking-wider text-gray-500">Usuários</th>
                                <th class="px-6 py-3"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-50">
                            @foreach($empresas as $empresa)
                                <tr class="transition hover:bg-gray-50" data-empresa="{{ $empresa->cnpj }}">
                                    <td class="px-6 py-4">
                                        <p class="font-medium text-gray-800">{{ $empresa->nome }}</p>
                                        <p class="text-xs text-gray-400">{{ $empresa->razao_social }} · {{ \App\Support\Documento::formatar($empresa->cnpj) }}</p>
                                    </td>
                                    <td class="whitespace-nowrap px-6 py-4 text-gray-700">{{ $empresa->nome_municipio }}</td>
                                    <td class="whitespace-nowrap px-6 py-4 tabular-nums text-gray-700">{{ $empresa->serie_dps }}</td>
                                    <td class="whitespace-nowrap px-6 py-4 text-right tabular-nums text-gray-700">{{ $empresa->perfis_count }}</td>
                                    <td class="whitespace-nowrap px-6 py-4 text-right tabular-nums text-gray-700">{{ $empresa->usuarios_count }}</td>
                                    <td class="whitespace-nowrap px-6 py-4 text-right">
                                        <a href="{{ route('plataforma.empresas.show', $empresa) }}" class="text-xs font-medium text-emerald-700 hover:text-emerald-800">Abrir</a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

            <p class="mt-3 text-xs text-gray-500">Daqui não se vê nota de cliente. O cadastro é assistido: a empresa nasce aqui, os perfis saem de notas reais dela, e o master dela envia o certificado e cria os outros usuários.</p>
        </div>
    </div>
</x-app-layout>

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div>
                <h2 class="text-2xl font-semibold leading-tight text-white">Usuários</h2>
                <p class="mt-1 text-sm text-emerald-200">Quem entra na plataforma e o que cada um alcança.</p>
            </div>
            <a href="{{ route('usuarios.create') }}" class="inline-flex items-center gap-2 rounded-lg bg-white px-4 py-2.5 text-sm font-semibold text-emerald-800 shadow-sm transition hover:bg-emerald-50">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                Novo usuário
            </a>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-5xl px-4 sm:px-6 lg:px-8">
            @if(session('sucesso'))
                <p class="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ session('sucesso') }}</p>
            @endif
            @if(session('erro'))
                <p class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ session('erro') }}</p>
            @endif

            <div class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-emerald-900/5">
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="border-b border-emerald-100 bg-emerald-50/60">
                            <tr>
                                <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-gray-500">Nome</th>
                                <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-gray-500">Papel</th>
                                <th class="whitespace-nowrap px-6 py-3 text-right text-xs font-semibold uppercase tracking-wider text-gray-500">Notas emitidas</th>
                                <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-gray-500">Situação</th>
                                <th class="whitespace-nowrap px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-gray-500">Duas etapas</th>
                                <th class="px-6 py-3"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-50">
                            @foreach($usuarios as $usuario)
                                <tr class="transition hover:bg-gray-50 {{ $usuario->estaAtivo() ? '' : 'opacity-60' }}" data-usuario="{{ $usuario->email }}">
                                    <td class="px-6 py-4">
                                        <p class="font-medium text-gray-800">
                                            {{ $usuario->name }}
                                            @if($usuario->is($eu))
                                                <span class="ml-1 rounded-full bg-gray-100 px-2 py-0.5 text-xs font-normal text-gray-500">você</span>
                                            @endif
                                        </p>
                                        <p class="text-xs text-gray-400">{{ $usuario->email }}</p>
                                    </td>
                                    <td class="px-6 py-4">
                                        <span class="inline-flex whitespace-nowrap rounded-full border px-2.5 py-0.5 text-xs font-medium {{ $usuario->ehAdmin() ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-gray-200 bg-gray-50 text-gray-600' }}">
                                            {{ $usuario->rotuloDoPapel() }}
                                        </span>
                                    </td>
                                    <td class="whitespace-nowrap px-6 py-4 text-right tabular-nums text-gray-700">{{ $usuario->notas_emitidas_count }}</td>
                                    <td class="whitespace-nowrap px-6 py-4 text-xs">
                                        @if($usuario->estaAtivo())
                                            <span class="text-emerald-700">Ativo</span>
                                        @else
                                            <span class="text-gray-500">Desativado em {{ $usuario->desativado_em->setTimezone('America/Sao_Paulo')->format('d/m/Y') }}</span>
                                        @endif
                                    </td>
                                    <td class="whitespace-nowrap px-6 py-4 text-xs">
                                        @if($usuario->temDoisFatores())
                                            <span class="text-emerald-700">Ligada</span>
                                        @else
                                            <span class="text-amber-700" title="Liga no próximo login">Pendente</span>
                                        @endif
                                    </td>
                                    <td class="whitespace-nowrap px-6 py-4 text-right">
                                        <div class="flex items-center justify-end gap-3">
                                            <a href="{{ route('usuarios.edit', $usuario) }}" class="text-xs font-medium text-gray-500 hover:text-emerald-700">Editar</a>
                                            @unless($usuario->is($eu))
                                                @if($usuario->temDoisFatores() && ! $usuario->plataforma)
                                                    <form method="POST" action="{{ route('usuarios.zerar-dois-fatores', $usuario) }}"
                                                          onsubmit="return confirm('Zerar a verificação em duas etapas de {{ addslashes($usuario->name) }}? Use quando ele perder o celular e os códigos: no próximo login ele liga o aplicativo de novo, só com a senha.')">
                                                        @csrf
                                                        <button type="submit" class="text-xs font-medium text-gray-500 hover:text-amber-700">Zerar 2 etapas</button>
                                                    </form>
                                                @endif
                                                @if($usuario->estaAtivo())
                                                    <form method="POST" action="{{ route('usuarios.desativar', $usuario) }}"
                                                          onsubmit="return confirm('Desativar o acesso de {{ addslashes($usuario->name) }}? Ele sai na hora e não entra mais, até ser reativado.')">
                                                        @csrf
                                                        <button type="submit" class="text-xs font-medium text-red-600 hover:text-red-700">Desativar</button>
                                                    </form>
                                                @else
                                                    <form method="POST" action="{{ route('usuarios.reativar', $usuario) }}">
                                                        @csrf
                                                        <button type="submit" class="text-xs font-medium text-emerald-700 hover:text-emerald-800">Reativar</button>
                                                    </form>
                                                @endif
                                            @endunless
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

            {{-- O que cada papel alcança, do User::PAPEIS: a mesma frase do formulário. --}}
            <div class="mt-6 grid gap-3 sm:grid-cols-2">
                @foreach(\App\Models\User::PAPEIS as [$nomeDoPapel, $alcance])
                    <div class="rounded-xl bg-white px-5 py-4 text-sm shadow-sm ring-1 ring-emerald-900/5">
                        <p class="font-medium text-gray-800">{{ $nomeDoPapel }}</p>
                        <p class="mt-0.5 text-gray-500">{{ $alcance }}</p>
                    </div>
                @endforeach
            </div>
            <p class="mt-3 text-xs text-gray-500">Usuário não se apaga, se desativa: as notas guardam quem as emitiu. Quem é desativado sai na hora e não entra mais até ser reativado.</p>
        </div>
    </div>
</x-app-layout>

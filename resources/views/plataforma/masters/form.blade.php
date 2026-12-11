<x-app-layout>
    @php
        $campo = 'w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-emerald-500 focus:ring-emerald-500';
    @endphp

    <x-slot name="header">
        <h2 class="text-2xl font-semibold leading-tight text-white">Primeiro master</h2>
        <p class="mt-1 text-sm text-emerald-200">{{ $empresa->nome }}: quem cuida da empresa, envia o certificado e cria os outros usuários.</p>
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-3xl px-4 sm:px-6 lg:px-8">
            <form method="POST" action="{{ route('plataforma.masters.store', $empresa) }}" class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-emerald-900/5">
                @csrf

                <x-cabecalho-da-secao icone="usuarios" titulo="Acesso" subtitulo="O e-mail é o login. O master vê todas as notas da empresa, o certificado e os usuários dela." />

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div>
                        <label for="name" class="mb-1.5 block text-sm font-medium text-gray-700">Nome <span class="text-red-500">*</span></label>
                        <input id="name" name="name" type="text" required maxlength="255" value="{{ old('name') }}" class="{{ $campo }}">
                        @error('name') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="email" class="mb-1.5 block text-sm font-medium text-gray-700">E-mail <span class="text-red-500">*</span></label>
                        <input id="email" name="email" type="email" required maxlength="255" autocomplete="off" value="{{ old('email') }}" class="{{ $campo }}">
                        @error('email') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="password" class="mb-1.5 block text-sm font-medium text-gray-700">Senha inicial <span class="text-red-500">*</span></label>
                        <input id="password" name="password" type="password" required autocomplete="new-password" class="{{ $campo }}">
                        @error('password') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        <p class="mt-1 text-xs text-gray-500">No mínimo 8 caracteres. A pessoa pode trocar depois, no perfil.</p>
                    </div>
                    <div>
                        <label for="password_confirmation" class="mb-1.5 block text-sm font-medium text-gray-700">Confirme a senha</label>
                        <input id="password_confirmation" name="password_confirmation" type="password" required autocomplete="new-password" class="{{ $campo }}">
                    </div>
                </div>

                <div class="mt-6 flex items-center justify-end gap-4">
                    <a href="{{ route('plataforma.empresas.show', $empresa) }}" class="text-sm font-medium text-gray-500 hover:text-gray-700">Voltar</a>
                    <button type="submit" class="rounded-lg bg-emerald-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-emerald-700">Criar master</button>
                </div>
            </form>
        </div>
    </div>
</x-app-layout>

<x-app-layout>
    @php
        $novo = ! $usuario->exists;
        $campo = 'w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-emerald-500 focus:ring-emerald-500';
        $papelEscolhido = old('papel', $usuario->papel ?? 'emissor');
    @endphp

    <x-slot name="header">
        <h2 class="text-2xl font-semibold leading-tight text-white">{{ $novo ? 'Novo usuário' : $usuario->name }}</h2>
        <p class="mt-1 text-sm text-emerald-200">{{ $novo ? 'Quem vai entrar, e o que vai alcançar.' : 'Dados de acesso e papel.' }}</p>
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-3xl px-4 sm:px-6 lg:px-8">
            <form method="POST" action="{{ $novo ? route('usuarios.store') : route('usuarios.update', $usuario) }}"
                  class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-emerald-900/5">
                @csrf
                @unless($novo) @method('PUT') @endunless

                <x-cabecalho-da-secao icone="usuarios" titulo="Acesso" subtitulo="O e-mail é o login." />

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div>
                        <label for="name" class="mb-1.5 block text-sm font-medium text-gray-700">Nome <span class="text-red-500">*</span></label>
                        <input id="name" name="name" type="text" required maxlength="255" value="{{ old('name', $usuario->name) }}" class="{{ $campo }}">
                        @error('name') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="email" class="mb-1.5 block text-sm font-medium text-gray-700">E-mail <span class="text-red-500">*</span></label>
                        <input id="email" name="email" type="email" required maxlength="255" autocomplete="off" value="{{ old('email', $usuario->email) }}" class="{{ $campo }}">
                        @error('email') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                </div>

                <fieldset class="mt-6">
                    <legend class="mb-2 text-sm font-medium text-gray-700">Papel <span class="text-red-500">*</span></legend>
                    <div class="grid gap-3 sm:grid-cols-2">
                        @foreach(\App\Models\User::PAPEIS as $chave => [$nomeDoPapel, $alcance])
                            <label class="flex cursor-pointer gap-3 rounded-lg border px-4 py-3 text-sm transition has-[:checked]:border-emerald-500 has-[:checked]:bg-emerald-50/60 has-[:checked]:ring-1 has-[:checked]:ring-emerald-500 hover:border-emerald-300">
                                <input type="radio" name="papel" value="{{ $chave }}" @checked($papelEscolhido === $chave)
                                       class="mt-0.5 border-gray-300 text-emerald-600 focus:ring-emerald-500">
                                <span>
                                    <span class="block font-medium text-gray-800">{{ $nomeDoPapel }}</span>
                                    <span class="block text-xs text-gray-500">{{ $alcance }}</span>
                                </span>
                            </label>
                        @endforeach
                    </div>
                    @error('papel') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </fieldset>

                <div class="mt-6 grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div>
                        <label for="password" class="mb-1.5 block text-sm font-medium text-gray-700">
                            {{ $novo ? 'Senha inicial' : 'Nova senha' }} @if($novo)<span class="text-red-500">*</span>@endif
                        </label>
                        {{-- new-password: o navegador não preenche com a senha de quem está logado. --}}
                        <input id="password" name="password" type="password" @if($novo) required @endif autocomplete="new-password" class="{{ $campo }}">
                        @error('password') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        <p class="mt-1 text-xs text-gray-500">{{ $novo ? 'No mínimo 8 caracteres. A pessoa pode trocar depois, no perfil.' : 'Deixe em branco para manter a atual.' }}</p>
                    </div>
                    <div>
                        <label for="password_confirmation" class="mb-1.5 block text-sm font-medium text-gray-700">Confirme a senha</label>
                        <input id="password_confirmation" name="password_confirmation" type="password" @if($novo) required @endif autocomplete="new-password" class="{{ $campo }}">
                    </div>
                </div>

                <div class="mt-6 flex items-center justify-end gap-4">
                    <a href="{{ route('usuarios.index') }}" class="text-sm font-medium text-gray-500 hover:text-gray-700">Voltar</a>
                    <button type="submit" class="rounded-lg bg-emerald-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-emerald-700">
                        {{ $novo ? 'Criar usuário' : 'Salvar' }}
                    </button>
                </div>
            </form>
        </div>
    </div>
</x-app-layout>

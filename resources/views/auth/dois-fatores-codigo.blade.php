<x-guest-layout>
    <div class="mb-6">
        <h1 class="text-lg font-semibold text-gray-900">Código de verificação</h1>
        <p class="mt-1 text-sm text-gray-500">Abra o aplicativo autenticador no celular e digite o código de seis dígitos de <strong class="font-medium text-gray-700">Notas HelpFlux</strong>.</p>
    </div>

    <form method="POST" action="{{ route('login.codigo') }}" x-data="{ enviando: false }" @submit="enviando = true">
        @csrf

        <div>
            <x-input-label for="codigo" value="Código" />
            <x-text-input id="codigo" class="mt-1 block w-full text-lg tracking-widest" type="text" name="codigo"
                          inputmode="numeric" autocomplete="one-time-code" maxlength="20" required autofocus />
            <x-input-error :messages="$errors->get('codigo')" class="mt-2" />
        </div>

        <p class="mt-4 text-xs text-gray-500">Sem o celular? Digite no mesmo campo um dos códigos de recuperação que você guardou ao ligar o aplicativo. Cada um vale uma vez.</p>

        <div class="mt-6 flex items-center justify-between">
            <a href="{{ route('login') }}" class="text-sm text-gray-500 underline hover:text-emerald-700">Voltar</a>
            <x-primary-button x-bind:disabled="enviando">Entrar</x-primary-button>
        </div>
    </form>
</x-guest-layout>

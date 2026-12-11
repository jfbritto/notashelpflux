<x-guest-layout>
    <div class="mb-6">
        <h1 class="text-lg font-semibold text-gray-900">Ligue a verificação em duas etapas</h1>
        <p class="mt-1 text-sm text-gray-500">Além da senha, o notas pede um código do seu celular a cada entrada. Assim, quem descobrir a senha não emite nota no nome da empresa. Isso se faz uma vez só.</p>
    </div>

    @include('dois-fatores._qr')

    <form method="POST" action="{{ route('login.dois-fatores') }}" class="mt-5" x-data="{ enviando: false }" @submit="enviando = true">
        @csrf

        <div>
            <x-input-label for="codigo" value="Código do aplicativo" />
            <x-text-input id="codigo" class="mt-1 block w-full text-lg tracking-widest" type="text" name="codigo"
                          inputmode="numeric" autocomplete="one-time-code" maxlength="20" required autofocus />
            <x-input-error :messages="$errors->get('codigo')" class="mt-2" />
        </div>

        <div class="mt-6 flex items-center justify-between">
            <a href="{{ route('login') }}" class="text-sm text-gray-500 underline hover:text-emerald-700">Voltar</a>
            <x-primary-button x-bind:disabled="enviando">Ligar e entrar</x-primary-button>
        </div>
    </form>
</x-guest-layout>

<x-app-layout>
    <x-slot name="header">
        <h2 class="text-2xl font-semibold leading-tight text-white">Trocar de aparelho</h2>
        <p class="mt-1 text-sm text-emerald-200">O aplicativo de antes vale até você digitar o código do novo.</p>
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-xl px-4 sm:px-6 lg:px-8">
            <div class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-emerald-900/5">
                @include('dois-fatores._qr')

                <form method="POST" action="{{ route('dois-fatores.trocar') }}" class="mt-5" x-data="{ enviando: false }" @submit="enviando = true">
                    @csrf

                    <div>
                        <x-input-label for="codigo" value="Código do aplicativo novo" />
                        <x-text-input id="codigo" class="mt-1 block w-full text-lg tracking-widest" type="text" name="codigo"
                                      inputmode="numeric" autocomplete="one-time-code" maxlength="20" required autofocus />
                        <x-input-error :messages="$errors->get('codigo')" class="mt-2" />
                    </div>

                    <div class="mt-4">
                        <x-input-label for="codigo_atual" value="Código do aplicativo atual" />
                        <x-text-input id="codigo_atual" class="mt-1 block w-full tracking-widest" type="text" name="codigo_atual"
                                      inputmode="numeric" autocomplete="one-time-code" maxlength="20" required />
                        <x-input-error :messages="$errors->get('codigo_atual')" class="mt-2" />
                        <p class="mt-1 text-xs text-gray-500">O do celular de antes. Sem ele, use um dos códigos de recuperação.</p>
                    </div>

                    <div class="mt-6 flex items-center justify-between">
                        <a href="{{ route('dois-fatores.index') }}" class="text-sm text-gray-500 underline hover:text-emerald-700">Cancelar</a>
                        <x-primary-button x-bind:disabled="enviando">Trocar</x-primary-button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</x-app-layout>

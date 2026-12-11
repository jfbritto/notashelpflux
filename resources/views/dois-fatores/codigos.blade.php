<x-app-layout>
    <x-slot name="header">
        <h2 class="text-2xl font-semibold leading-tight text-white">Códigos de recuperação</h2>
        <p class="mt-1 text-sm text-emerald-200">Para entrar sem o celular. Eles aparecem só agora.</p>
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-2xl px-4 sm:px-6 lg:px-8">
            <div class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-emerald-900/5"
                 x-data="{ copiado: false, copiar() { navigator.clipboard.writeText(this.$refs.codigos.innerText.trim()).then(() => this.copiado = true) } }">
                <p class="text-sm text-gray-600">Guarde estes códigos num lugar seguro, fora do celular: no gerenciador de senhas ou impressos. Se perder o celular, cada um deles vale uma entrada, no lugar do código do aplicativo.</p>

                <ul x-ref="codigos" class="mt-5 grid grid-cols-2 gap-2 font-mono text-base tracking-wider text-gray-800" data-codigos-de-recuperacao>
                    @foreach($codigos as $codigo)
                        <li class="rounded-lg bg-gray-50 px-3 py-2 text-center ring-1 ring-gray-200">{{ $codigo }}</li>
                    @endforeach
                </ul>

                <p class="mt-5 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">Esta tela não volta. Se precisar de outros, gere novos códigos no seu perfil: os de agora deixam de valer.</p>

                <div class="mt-6 flex flex-wrap items-center justify-between gap-3">
                    <button type="button" @click="copiar()" class="text-sm font-medium text-emerald-700 hover:text-emerald-800">
                        <span x-show="! copiado">Copiar os códigos</span>
                        <span x-show="copiado" x-cloak>Copiados</span>
                    </button>
                    <a href="{{ route('painel') }}" class="inline-flex items-center justify-center rounded-lg bg-emerald-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-emerald-700">Já guardei, continuar</a>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>

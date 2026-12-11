<x-app-layout>
    <x-slot name="header">
        <h2 class="text-2xl font-semibold leading-tight text-white">Verificação em duas etapas</h2>
        <p class="mt-1 text-sm text-emerald-200">O código do celular que o login pede depois da senha.</p>
    </x-slot>

    @php $restantes = count($usuario->dois_fatores_recuperacao ?? []); @endphp

    <div class="py-8">
        <div class="mx-auto max-w-2xl space-y-6 px-4 sm:px-6 lg:px-8">
            <div class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-emerald-900/5">
                <p class="text-sm text-gray-600">
                    Ligada desde {{ $usuario->dois_fatores_confirmado_em->setTimezone('America/Sao_Paulo')->format('d/m/Y \à\s H:i') }}.
                    @if($restantes > 0)
                        Sobram {{ $restantes }} {{ $restantes === 1 ? 'código' : 'códigos' }} de recuperação.
                    @else
                        <span class="font-medium text-amber-700">Não sobra nenhum código de recuperação: gere novos.</span>
                    @endif
                </p>
            </div>

            <div class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-emerald-900/5">
                <h3 class="font-semibold text-gray-800">Códigos de recuperação</h3>
                <p class="mt-1 text-sm text-gray-600">Para quando o celular não estiver à mão. Gerar novos invalida os de antes.</p>
                <form method="POST" action="{{ route('dois-fatores.novos-codigos') }}" class="mt-4 space-y-4"
                      x-data="{ enviando: false }" @submit="if (! confirm('Gerar novos códigos? Os de antes deixam de valer.')) { $event.preventDefault(); return } enviando = true">
                    @csrf
                    <div class="max-w-xs">
                        <x-input-label for="codigo_atual" value="Código do aplicativo atual" />
                        <x-text-input id="codigo_atual" class="mt-1 block w-full tracking-widest" type="text" name="codigo_atual"
                                      inputmode="numeric" autocomplete="one-time-code" maxlength="20" required />
                        <x-input-error :messages="$errors->get('codigo_atual')" class="mt-2" />
                        <p class="mt-1 text-xs text-gray-500">Sem o celular, use um dos códigos de recuperação.</p>
                    </div>
                    <x-primary-button x-bind:disabled="enviando">Gerar novos códigos</x-primary-button>
                </form>
            </div>

            <div class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-emerald-900/5">
                <h3 class="font-semibold text-gray-800">Trocar de aparelho</h3>
                <p class="mt-1 text-sm text-gray-600">Celular novo, ou outro aplicativo autenticador. O de antes deixa de valer, e as sessões abertas em outros aparelhos saem. Sem o celular antigo, use um código de recuperação no lugar do código atual; sem nenhum dos dois, peça a um master para zerar a sua verificação.</p>
                <a href="{{ route('dois-fatores.trocar') }}" class="mt-4 inline-flex items-center justify-center rounded-lg border border-emerald-600 px-5 py-2.5 text-sm font-semibold text-emerald-700 transition hover:bg-emerald-50">Trocar de aparelho</a>
            </div>
        </div>
    </div>
</x-app-layout>

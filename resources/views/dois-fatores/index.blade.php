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
                <form method="POST" action="{{ route('dois-fatores.novos-codigos') }}" class="mt-4"
                      onsubmit="return confirm('Gerar novos códigos? Os de antes deixam de valer.')">
                    @csrf
                    <x-primary-button>Gerar novos códigos</x-primary-button>
                </form>
            </div>

            <div class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-emerald-900/5">
                <h3 class="font-semibold text-gray-800">Trocar de aparelho</h3>
                <p class="mt-1 text-sm text-gray-600">Celular novo, ou outro aplicativo autenticador. O de antes deixa de valer, e as sessões abertas em outros aparelhos saem.</p>
                <a href="{{ route('dois-fatores.trocar') }}" class="mt-4 inline-flex items-center justify-center rounded-lg border border-emerald-600 px-5 py-2.5 text-sm font-semibold text-emerald-700 transition hover:bg-emerald-50">Trocar de aparelho</a>
            </div>
        </div>
    </div>
</x-app-layout>

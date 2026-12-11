{{-- A verificação em duas etapas e o histórico de acessos (11/12/2026). O
     código errado depois da senha certa é o sinal de que alguém tem a senha:
     ele aparece em destaque, para a pessoa trocar. --}}
@php
    $acessos = $user->acessos()->latest('created_at')->latest('id')->limit(10)->get();
    $codigoErrado = $user->acessos()->where('evento', 'codigo_errado')->where('created_at', '>=', now()->subDays(30))->latest('created_at')->first();
@endphp

<section>
    <header>
        <h2 class="text-lg font-medium text-gray-900">Verificação em duas etapas</h2>
        <p class="mt-1 text-sm text-gray-600">
            @if($user->temDoisFatores())
                Ligada desde {{ $user->dois_fatores_confirmado_em->setTimezone('America/Sao_Paulo')->format('d/m/Y') }}: o login pede o código do aplicativo depois da senha.
            @else
                Desligada.
            @endif
        </p>
    </header>

    <a href="{{ route('dois-fatores.index') }}" class="mt-4 inline-flex items-center justify-center rounded-lg border border-emerald-600 px-4 py-2 text-sm font-semibold text-emerald-700 transition hover:bg-emerald-50">Códigos de recuperação e troca de aparelho</a>

    @if($codigoErrado)
        <p class="mt-6 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" data-alerta-codigo-errado>
            Em {{ $codigoErrado->created_at->setTimezone('America/Sao_Paulo')->format('d/m/Y \à\s H:i') }} alguém acertou a sua senha e errou o código ({{ $codigoErrado->navegadorResumido() }}, IP {{ $codigoErrado->ip }}). Se não foi você, troque a senha logo abaixo.
        </p>
    @endif

    <h3 class="mt-8 text-sm font-semibold text-gray-800">Últimos acessos</h3>
    @if($acessos->isEmpty())
        <p class="mt-2 text-sm text-gray-500">Nenhum ainda.</p>
    @else
        <ul class="mt-2 divide-y divide-gray-100 text-sm" data-acessos>
            @foreach($acessos as $acesso)
                <li class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-0.5 py-2">
                    <span class="{{ $acesso->evento === 'codigo_errado' ? 'font-medium text-red-700' : 'text-gray-700' }}">{{ $acesso->rotulo() }}</span>
                    <span class="text-xs text-gray-500" title="{{ $acesso->navegador }}">
                        {{ $acesso->created_at->setTimezone('America/Sao_Paulo')->format('d/m/Y H:i') }} · {{ $acesso->navegadorResumido() }} · {{ $acesso->ip }}
                    </span>
                </li>
            @endforeach
        </ul>
    @endif
</section>

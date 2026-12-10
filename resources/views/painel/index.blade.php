@use('App\Http\Controllers\PainelController', 'Painel')
<x-app-layout>
    @php
        $nomeDoMes = fn ($m) => Painel::nomeDoMes($m);
        $mesEAno = fn ($m) => Painel::mesEAno($m);
        $abreviado = fn ($m) => mb_substr(Painel::nomeDoMes($m), 0, 3);
        $perfis = config('fiscal.perfis');
        // Na legenda, no balão e na tabela, só os serviços que aparecem nos 12
        // meses: a emissora da nutrição não precisa ver "software" vazio.
        $perfisNoGrafico = array_filter($perfis, fn ($chave) => collect($r['meses'])->contains(fn ($m) => ($m['por_perfil'][$chave] ?? 0) > 0), ARRAY_FILTER_USE_KEY);
        $origens = config('fiscal.origens');
        $mes = $r['mes'];
        $porcento = fn (float $v) => number_format($v, 1, ',', '.').'%';
        $atencao = array_filter($r['atencao']);
        $temNotasNoAno = $escala['teto'] > 0;
    @endphp

    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div>
                <h2 class="text-2xl font-semibold leading-tight text-white">Painel</h2>
                <p class="mt-1 text-sm text-emerald-200">
                    {{ $ehAdmin ? 'As notas do CNPJ da HelpFlux, da tela e dos sistemas.' : 'As notas que você emitiu.' }}
                </p>
            </div>
            <a href="{{ route('notas.create') }}" class="inline-flex items-center gap-2 rounded-lg bg-white px-4 py-2.5 text-sm font-semibold text-emerald-800 shadow-sm transition hover:bg-emerald-50">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                Emitir nota
            </a>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8">

            {{-- O filtro, numa linha só acima de tudo: o mês. --}}
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="inline-flex items-center rounded-lg bg-white shadow-sm ring-1 ring-emerald-900/5" data-mes="{{ $mes->format('Y-m') }}">
                    <a href="{{ route('painel', ['mes' => $mesAnterior->format('Y-m')]) }}" class="rounded-l-lg px-3 py-2 text-gray-500 transition hover:bg-gray-50 hover:text-emerald-700" aria-label="Mês anterior">
                        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg>
                    </a>
                    <span class="min-w-40 px-3 text-center text-sm font-medium text-gray-800">{{ $mesEAno($mes) }}</span>
                    @if($mesSeguinte)
                        <a href="{{ route('painel', ['mes' => $mesSeguinte->format('Y-m')]) }}" class="rounded-r-lg px-3 py-2 text-gray-500 transition hover:bg-gray-50 hover:text-emerald-700" aria-label="Mês seguinte">
                            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
                        </a>
                    @else
                        <span class="px-3 py-2 text-gray-200" aria-hidden="true">
                            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path d="M9 6l6 6-6 6"/></svg>
                        </span>
                    @endif
                </div>
                <p class="text-xs text-gray-500">Só notas emitidas, pelo mês da emissão. Canceladas e recusadas não entram no valor.</p>
            </div>

            {{-- O que pede ação, seja qual for o mês. --}}
            @if($atencao)
                <div class="flex flex-wrap items-center gap-x-5 gap-y-2 rounded-xl border border-amber-200 bg-amber-50 px-5 py-3 text-sm text-amber-900" data-atencao>
                    <span class="font-medium">Pedem atenção:</span>
                    @if($r['atencao']['em_emissao'])
                        <a href="{{ route('notas.index') }}" class="underline decoration-amber-300 underline-offset-2 hover:decoration-amber-600">{{ $r['atencao']['em_emissao'] }} em emissão</a>
                    @endif
                    @if($r['atencao']['nao_emitidas'])
                        <a href="{{ route('notas.index', ['situacao' => 'erro']) }}" class="underline decoration-amber-300 underline-offset-2 hover:decoration-amber-600">{{ $r['atencao']['nao_emitidas'] }} não {{ $r['atencao']['nao_emitidas'] === 1 ? 'emitida' : 'emitidas' }} nos últimos 30 dias</a>
                    @endif
                    @if($r['atencao']['cancelamento_pendente'])
                        <a href="{{ route('notas.index') }}" class="underline decoration-amber-300 underline-offset-2 hover:decoration-amber-600">{{ $r['atencao']['cancelamento_pendente'] }} {{ $r['atencao']['cancelamento_pendente'] === 1 ? 'cancelamento aguardando' : 'cancelamentos aguardando' }} confirmação</a>
                    @endif
                </div>
            @endif

            {{-- Os números do mês. Um só em destaque: o valor emitido. --}}
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5">
                <div class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-emerald-900/5 sm:col-span-2 lg:col-span-3 xl:col-span-2" data-kpi="emitido">
                    <p class="text-sm text-gray-500">Emitido em {{ $nomeDoMes($mes) }}</p>
                    <p class="mt-2 text-5xl font-semibold tracking-tight text-gray-900"><x-valor :centavos="$r['emitido']" /></p>
                    <p class="mt-3 text-sm">
                        @if($r['variacao'] === null)
                            <span class="text-gray-400">Sem notas em {{ $nomeDoMes($mesAnterior) }} para comparar.</span>
                        @else
                            @php $subiu = $r['variacao'] >= 0; @endphp
                            <span class="inline-flex items-center gap-1 font-medium {{ $subiu ? 'text-emerald-700' : 'text-red-600' }}" data-variacao>
                                <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                    @if($subiu)<path d="M12 5l7 10H5z"/>@else<path d="M12 19L5 9h14z"/>@endif
                                </svg>
                                {{ $subiu ? 'Subiu' : 'Caiu' }} {{ $porcento(abs($r['variacao'])) }}
                            </span>
                            <span class="text-gray-500">em relação a {{ $nomeDoMes($mesAnterior) }} <span class="whitespace-nowrap">(<x-valor :centavos="$r['anterior']" />)</span></span>
                        @endif
                    </p>
                </div>

                <div class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-emerald-900/5" data-kpi="notas">
                    <p class="text-sm text-gray-500">Notas emitidas</p>
                    <p class="mt-2 text-3xl font-semibold text-gray-900 xl:text-2xl">{{ $r['notas'] }}</p>
                    <p class="mt-3 text-xs text-gray-500">
                        @if($r['ticket'] !== null)
                            Média de <x-valor :centavos="$r['ticket']" /> por nota
                        @else
                            Nenhuma neste mês
                        @endif
                    </p>
                </div>

                <div class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-emerald-900/5" data-kpi="canceladas">
                    <p class="text-sm text-gray-500">Canceladas</p>
                    <p class="mt-2 text-3xl font-semibold text-gray-900 xl:text-2xl">{{ $r['canceladas']['notas'] }}</p>
                    <p class="mt-3 text-xs text-gray-500">
                        @if($r['canceladas']['notas'])
                            <x-valor :centavos="$r['canceladas']['valor']" /> fora do valor emitido
                        @else
                            Nenhuma neste mês
                        @endif
                    </p>
                </div>

                <div class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-emerald-900/5" data-kpi="doze-meses">
                    <p class="text-sm text-gray-500">Últimos 12 meses</p>
                    <p class="mt-2 text-3xl font-semibold text-gray-900 xl:text-2xl"><x-valor :centavos="$r['doze_meses']" /></p>
                    <p class="mt-3 text-xs text-gray-500">Média de <x-valor :centavos="intdiv($r['doze_meses'], \App\Services\ResumoDasNotas::MESES_NO_GRAFICO)" /> por mês</p>
                </div>
            </div>

            {{-- 12 meses até o escolhido, empilhado por serviço. Colunas de no
                 máximo 24px com 2px de branco entre os serviços; o mês
                 escolhido em cor cheia. Cada coluna tem o próprio balão (no
                 foco do teclado também), e a tabela traz todos os números. --}}
            <div class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-emerald-900/5" data-grafico>
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h3 class="text-sm font-semibold text-gray-800">Emitido por mês</h3>
                        <p class="text-xs text-gray-500">De {{ $nomeDoMes($r['meses'][0]['mes']) }} de {{ $r['meses'][0]['mes']->year }} a {{ $nomeDoMes($mes) }} de {{ $mes->year }}, por serviço.</p>
                    </div>
                    <ul class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-gray-600" aria-label="Legenda">
                        @foreach($perfisNoGrafico as $chave => $perfil)
                            <li class="inline-flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-sm" style="background-color: {{ $cores[$chave] }}"></span>{{ $perfil['rotulo'] }}</li>
                        @endforeach
                    </ul>
                </div>

                @if($temNotasNoAno)
                    <div class="relative mt-6 h-56">
                        @foreach($escala['marcas'] as $marca)
                            <div class="absolute inset-x-0 flex items-center" style="bottom: {{ $marca / $escala['teto'] * 100 }}%">
                                <span class="w-16 shrink-0 translate-y-1/2 pr-2 sm:w-20 sm:pr-3 text-right text-[11px] tabular-nums text-gray-400">
                                    <x-valor :centavos="$marca" :texto="Painel::rotuloDoEixo($marca, $escala['teto'])" />
                                </span>
                                <span class="h-px flex-1 {{ $marca === 0 ? 'bg-gray-300' : 'bg-gray-100' }}"></span>
                            </div>
                        @endforeach

                        <div class="absolute inset-y-0 left-16 right-0 flex items-end sm:left-20">
                            @foreach($r['meses'] as $i => $m)
                                @php
                                    $escolhido = $m['mes']->equalTo($mes);
                                    $presentes = array_values(array_filter(array_keys($perfis), fn ($p) => ($m['por_perfil'][$p] ?? 0) > 0));
                                    $ultimo = end($presentes);
                                    $lado = $i < 2 ? 'left-0' : ($i > count($r['meses']) - 3 ? 'right-0' : 'left-1/2 -translate-x-1/2');
                                @endphp
                                <div class="group relative flex h-full flex-1 cursor-default items-end justify-center outline-none" tabindex="0"
                                     aria-label="{{ $nomeDoMes($m['mes']) }} de {{ $m['mes']->year }}: {{ $m['notas'] }} notas" data-coluna="{{ $m['mes']->format('Y-m') }}">
                                    @if($m['total'] > 0)
                                        <div class="flex w-full max-w-6 flex-col-reverse gap-[2px] transition {{ $escolhido ? '' : 'opacity-50 group-hover:opacity-100 group-focus:opacity-100' }}"
                                             style="height: {{ $m['total'] / $escala['teto'] * 100 }}%">
                                            @foreach($presentes as $p)
                                                <div class="min-h-[2px] {{ $p === $ultimo ? 'rounded-t' : '' }}" style="flex: {{ $m['por_perfil'][$p] }} 1 0%; background-color: {{ $cores[$p] }}"></div>
                                            @endforeach
                                        </div>
                                    @endif

                                    <div class="pointer-events-none absolute top-0 z-10 hidden w-60 rounded-lg bg-white p-3 text-xs shadow-lg ring-1 ring-gray-900/10 group-hover:block group-focus:block {{ $lado }}" role="tooltip">
                                        <p class="font-medium text-gray-500">{{ $mesEAno($m['mes']) }}</p>
                                        <p class="mt-1 text-base font-semibold text-gray-900"><x-valor :centavos="$m['total']" /></p>
                                        <ul class="mt-2 space-y-1">
                                            @foreach($perfisNoGrafico as $chave => $perfil)
                                                <li class="flex items-center justify-between gap-3">
                                                    <span class="inline-flex items-center gap-1.5 text-gray-500"><span class="h-0.5 w-3 rounded-full" style="background-color: {{ $cores[$chave] }}"></span>{{ $perfil['rotulo'] }}</span>
                                                    <span class="font-medium text-gray-800"><x-valor :centavos="$m['por_perfil'][$chave] ?? 0" /></span>
                                                </li>
                                            @endforeach
                                        </ul>
                                        <p class="mt-2 text-gray-400">{{ $m['notas'] }} {{ $m['notas'] === 1 ? 'nota' : 'notas' }}</p>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                    <div class="ml-16 mt-2 flex sm:ml-20">
                        @foreach($r['meses'] as $m)
                            <span class="flex-1 text-center text-[11px] {{ $m['mes']->equalTo($mes) ? 'font-semibold text-gray-800' : 'text-gray-400' }}">
                                <span class="sm:hidden">{{ mb_strtoupper(mb_substr($nomeDoMes($m['mes']), 0, 1)) }}</span><span class="hidden sm:inline">{{ $abreviado($m['mes']) }}</span>@if($m['mes']->month === 1 || $loop->first)<span class="block text-[10px] text-gray-300">{{ $m['mes']->year }}</span>@endif
                            </span>
                        @endforeach
                    </div>

                    <details class="mt-4 text-sm">
                        <summary class="cursor-pointer text-xs font-medium text-gray-500 hover:text-emerald-700">Ver os números em tabela</summary>
                        <div class="mt-3 overflow-x-auto">
                            <table class="w-full text-xs" data-tabela-do-grafico>
                                <thead class="border-b border-gray-100 text-gray-500">
                                    <tr>
                                        <th class="py-2 pr-4 text-left font-medium">Mês</th>
                                        @foreach($perfisNoGrafico as $perfil)
                                            <th class="py-2 pr-4 text-right font-medium">{{ $perfil['rotulo'] }}</th>
                                        @endforeach
                                        <th class="py-2 pr-4 text-right font-medium">Total</th>
                                        <th class="py-2 text-right font-medium">Notas</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-50 tabular-nums">
                                    @foreach(array_reverse($r['meses']) as $m)
                                        <tr>
                                            <td class="py-1.5 pr-4 text-gray-600">{{ $mesEAno($m['mes']) }}</td>
                                            @foreach(array_keys($perfisNoGrafico) as $chave)
                                                <td class="py-1.5 pr-4 text-right text-gray-700"><x-valor :centavos="$m['por_perfil'][$chave] ?? 0" /></td>
                                            @endforeach
                                            <td class="py-1.5 pr-4 text-right font-medium text-gray-900"><x-valor :centavos="$m['total']" /></td>
                                            <td class="py-1.5 text-right text-gray-700">{{ $m['notas'] }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </details>
                @else
                    <p class="mt-6 rounded-lg bg-gray-50 px-4 py-8 text-center text-sm text-gray-500">Nenhuma nota emitida nesses 12 meses.</p>
                @endif
            </div>

            <div class="grid gap-6 lg:grid-cols-2">
                {{-- Do mês: quanto cada serviço trouxe, com a cor do gráfico. --}}
                <div class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-emerald-900/5" data-por-servico>
                    <h3 class="text-sm font-semibold text-gray-800">Por serviço</h3>
                    <p class="text-xs text-gray-500">Em {{ $nomeDoMes($mes) }}.</p>
                    @forelse($r['por_perfil'] as $chave => $soma)
                        @php $parte = $r['emitido'] ? $soma['valor'] / $r['emitido'] * 100 : 0; @endphp
                        <div class="mt-4">
                            <div class="flex items-baseline justify-between gap-3 text-sm">
                                <span class="inline-flex items-center gap-2 text-gray-700"><span class="h-2.5 w-2.5 rounded-sm" style="background-color: {{ $cores[$chave] ?? '#9ca3af' }}"></span>{{ $perfis[$chave]['rotulo'] ?? $chave }}</span>
                                <span class="font-medium text-gray-900"><x-valor :centavos="$soma['valor']" /></span>
                            </div>
                            <div class="mt-1.5 h-2 rounded-full bg-gray-100">
                                <div class="h-2 rounded-full" style="width: {{ max($parte, 1) }}%; background-color: {{ $cores[$chave] ?? '#9ca3af' }}"></div>
                            </div>
                            <p class="mt-1 text-xs text-gray-400">{{ $soma['notas'] }} {{ $soma['notas'] === 1 ? 'nota' : 'notas' }} · {{ $porcento($parte) }} do mês</p>
                        </div>
                    @empty
                        <p class="mt-4 text-sm text-gray-400">Nenhuma nota emitida neste mês.</p>
                    @endforelse
                </div>

                @if($ehAdmin)
                    {{-- Só o master: de onde vieram as notas (a tela ou cada SaaS). Uma
                         medida só, então uma cor só. --}}
                    <div class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-emerald-900/5" data-por-origem>
                        <h3 class="text-sm font-semibold text-gray-800">Por origem</h3>
                        <p class="text-xs text-gray-500">A tela ou o sistema que pediu a nota, em {{ $nomeDoMes($mes) }}.</p>
                        @forelse($r['por_origem'] as $chave => $soma)
                            @php $parte = $r['emitido'] ? $soma['valor'] / $r['emitido'] * 100 : 0; @endphp
                            <div class="mt-4">
                                <div class="flex items-center justify-between gap-3 text-sm">
                                    <span class="inline-flex items-center gap-2 text-gray-700">
                                        @if($icone = \App\Support\MarcasDasOrigens::icone($chave))
                                            <img src="{{ $icone }}" alt="" width="16" height="16" class="h-4 w-4 object-contain">
                                        @else
                                            {{-- A manual sai da tela: um monitor, no cinza da lista. --}}
                                            <svg class="h-4 w-4 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/></svg>
                                        @endif
                                        {{ $origens[$chave] ?? $chave }}
                                    </span>
                                    <span class="font-medium text-gray-900"><x-valor :centavos="$soma['valor']" /></span>
                                </div>
                                <div class="mt-1.5 h-2 rounded-full bg-gray-100">
                                    <div class="h-2 rounded-full bg-emerald-600" style="width: {{ max($parte, 1) }}%"></div>
                                </div>
                                <p class="mt-1 text-xs text-gray-400">{{ $soma['notas'] }} {{ $soma['notas'] === 1 ? 'nota' : 'notas' }} · {{ $porcento($parte) }} do mês</p>
                            </div>
                        @empty
                            <p class="mt-4 text-sm text-gray-400">Nenhuma nota emitida neste mês.</p>
                        @endforelse
                    </div>
                @endif

                <div class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-emerald-900/5 {{ $ehAdmin ? 'lg:col-span-2' : '' }}" data-clientes>
                    <h3 class="text-sm font-semibold text-gray-800">Maiores clientes</h3>
                    <p class="text-xs text-gray-500">Em {{ $nomeDoMes($mes) }}, pelo valor emitido.</p>
                    @if($r['clientes'])
                        <table class="mt-3 w-full text-sm">
                            <thead class="border-b border-gray-100 text-xs text-gray-500">
                                <tr>
                                    <th class="py-2 pr-4 text-left font-medium">Cliente</th>
                                    <th class="py-2 pr-4 text-right font-medium">Notas</th>
                                    <th class="py-2 text-right font-medium">Valor</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-50">
                                @foreach($r['clientes'] as $cliente)
                                    <tr>
                                        <td class="py-2 pr-4 text-gray-800">{{ $cliente['nome'] }}</td>
                                        <td class="py-2 pr-4 text-right tabular-nums text-gray-600">{{ $cliente['notas'] }}</td>
                                        <td class="py-2 text-right font-medium tabular-nums text-gray-900"><x-valor :centavos="$cliente['valor']" /></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @else
                        <p class="mt-4 text-sm text-gray-400">Nenhuma nota emitida neste mês.</p>
                    @endif
                </div>
            </div>
        </div>
    </div>
</x-app-layout>

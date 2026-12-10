<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div>
                <h2 class="text-2xl font-semibold leading-tight text-white">Notas fiscais</h2>
                <p class="mt-1 text-sm text-emerald-200">
                    {{ auth()->user()->ehAdmin() ? 'Todas as notas do CNPJ da HelpFlux, da tela e dos sistemas.' : 'As notas emitidas por aqui.' }}
                </p>
            </div>
            <a href="{{ route('notas.create') }}" class="inline-flex items-center gap-2 rounded-lg bg-white px-4 py-2.5 text-sm font-semibold text-emerald-800 shadow-sm transition hover:bg-emerald-50">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                Emitir nota
            </a>
        </div>
    </x-slot>

    @php
        // Como cada origem aparece na tela. "Manual" é quem emitiu aqui;
        // as demais chegaram pela API do SaaS correspondente. A lista vem de
        // config/fiscal.php; aqui só se escolhe o visual, e origem sem marca
        // própria cai no cinza em vez de sumir do filtro.
        //
        // Cada SaaS aparece com o próprio ícone e a paleta da própria logo
        // (08/12/2026), copiados do repositório dele: o favicon, ou o ícone
        // do app quando não há SVG, em public/img/origens. O texto vai no
        // tom escuro da marca (contraste de leitura em letra pequena), e o
        // fundo e a borda no tom principal, bem claros.
        $marcas = [
            'treinaedu' => ['icone' => 'treinaedu.png', 'texto' => '#4926F0', 'tom' => '#6D4EFF'],
            'helpdiet' => ['icone' => 'helpdiet.png', 'texto' => '#3B7B45', 'tom' => '#3B7B45'],
            'hotelemdia' => ['icone' => 'hotelemdia.svg', 'texto' => '#092A49', 'tom' => '#0E7C7D'],
            'helpcheck' => ['icone' => 'helpcheck.svg', 'texto' => '#1A45D6', 'tom' => '#3B82FF'],
            'nutriii' => ['icone' => 'nutriii.svg', 'texto' => '#5D1CB6', 'tom' => '#8A59F6'],
        ];
        $cinza = 'bg-gray-100 text-gray-600 border-gray-200';
        $origens = collect(config('fiscal.origens'))->mapWithKeys(fn ($rotulo, $chave) => [$chave => [
            $chave === 'manual' ? $rotulo : 'API · '.$rotulo,
            isset($marcas[$chave]) ? '' : $cinza,
            isset($marcas[$chave]) ? "color: {$marcas[$chave]['texto']}; background-color: {$marcas[$chave]['tom']}14; border-color: {$marcas[$chave]['tom']}4D" : null,
            isset($marcas[$chave]) ? asset('img/origens/'.$marcas[$chave]['icone']) : null,
        ]])->all();
        $ehAdmin = auth()->user()->ehAdmin();
        $filtrando = request()->hasAny(['perfil', 'origem']) || $situacao !== '';
    @endphp

    <div class="py-8" x-data="{ cancelando: null, clienteDaNota: '' }">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            @if(session('sucesso'))
                <p class="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                    {{ session('sucesso') }}
                </p>
            @endif
            @if(session('erro'))
                <p class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                    {{ session('erro') }}
                </p>
            @endif
            @error('motivo')
                <p class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</p>
            @enderror

            {{-- Filtros de leitura: separar por situação, por tipo de serviço
                 e, para o admin, por onde a nota nasceu. Selects enviam
                 sozinhos. A situação padrão esconde as recusadas e as
                 canceladas (NotaController::SITUACOES). --}}
            <form method="GET" action="{{ route('notas.index') }}" class="mb-4 flex flex-wrap items-center gap-3">
                <select name="situacao" onchange="this.form.submit()" aria-label="Situação"
                        class="rounded-lg border-gray-300 text-sm focus:border-emerald-500 focus:ring-emerald-500">
                    @foreach(\App\Http\Controllers\NotaController::SITUACOES as $chave => [$rotuloDaSituacao])
                        <option value="{{ $chave }}" @selected($situacao === $chave)>{{ $rotuloDaSituacao }}</option>
                    @endforeach
                </select>

                <select name="perfil" onchange="this.form.submit()"
                        class="rounded-lg border-gray-300 text-sm focus:border-emerald-500 focus:ring-emerald-500">
                    <option value="">Todos os serviços</option>
                    @foreach($perfis as $chave => $dados)
                        <option value="{{ $chave }}" @selected(request('perfil') === $chave)>{{ $dados['rotulo'] }}</option>
                    @endforeach
                </select>

                @if($ehAdmin)
                    <select name="origem" onchange="this.form.submit()"
                            class="rounded-lg border-gray-300 text-sm focus:border-emerald-500 focus:ring-emerald-500">
                        <option value="">Todas as origens</option>
                        @foreach($origens as $chave => [$rotuloOrigem])
                            <option value="{{ $chave }}" @selected(request('origem') === $chave)>{{ $rotuloOrigem }}</option>
                        @endforeach
                    </select>
                @endif

                @if($filtrando)
                    <a href="{{ route('notas.index') }}" class="text-xs text-gray-500 hover:text-gray-700">Limpar filtros</a>
                @endif

                {{-- Só para o admin: o plano da Notaas é por mês e todas as
                     origens somam (NotaController::notasDoMes). Fica âmbar a
                     partir de 80% do limite e vermelho ao chegar nele. --}}
                @if($notasDoMes !== null)
                    @php
                        $noLimite = $limiteDoMes && $notasDoMes >= $limiteDoMes;
                        $corDoMes = match (true) {
                            $noLimite => 'border-red-200 bg-red-50 text-red-800',
                            $limiteDoMes && $notasDoMes >= $limiteDoMes * 0.8 => 'border-amber-200 bg-amber-50 text-amber-800',
                            default => 'border-gray-200 bg-white text-gray-600',
                        };
                    @endphp
                    <span class="ml-auto rounded-full border px-3 py-1 text-xs {{ $corDoMes }}" data-contador-do-mes>
                        Notaas neste mês: <strong>{{ $notasDoMes }}</strong>@if($limiteDoMes) de {{ $limiteDoMes }}@endif
                        @if($noLimite)
                            · limite do plano atingido, confira no painel da Notaas antes de emitir
                        @endif
                    </span>
                @endif
            </form>

            <div class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-emerald-900/5">
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="border-b border-emerald-100 bg-emerald-50/60">
                            <tr>
                                <th class="whitespace-nowrap px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-gray-500">Data</th>
                                <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-gray-500">Cliente</th>
                                <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-gray-500">Serviço</th>
                                <th class="whitespace-nowrap px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-gray-500">
                                    {{-- O olhinho: esconde os valores neste navegador (a escolha
                                         fica no localStorage; o <head> do layout aplica antes de
                                         desenhar). Os ícones trocam pela mesma classe (app.css), sem Alpine. --}}
                                    <span class="inline-flex items-center gap-1.5">
                                        Valor
                                        <button type="button" data-olho-dos-valores
                                                x-data="{ escondidos: document.documentElement.classList.contains('valores-escondidos') }"
                                                x-on:click="escondidos = ! escondidos; document.documentElement.classList.toggle('valores-escondidos', escondidos); localStorage.setItem('notas:valores-escondidos', escondidos ? '1' : '0')"
                                                x-bind:aria-pressed="escondidos ? 'true' : 'false'"
                                                x-bind:aria-label="escondidos ? 'Mostrar os valores' : 'Esconder os valores'"
                                                x-bind:title="escondidos ? 'Mostrar os valores' : 'Esconder os valores'"
                                                aria-label="Esconder os valores" title="Esconder os valores"
                                                class="-m-1 rounded p-1 text-gray-400 transition hover:text-emerald-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500">
                                            <svg class="so-com-valores-visiveis h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
                                            <svg class="so-com-valores-escondidos h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.6 5.1A10.7 10.7 0 0 1 12 5c6.4 0 10 7 10 7a17.6 17.6 0 0 1-2.6 3.5M6.6 6.6C3.7 8.4 2 12 2 12s3.6 7 10 7a9.7 9.7 0 0 0 5.4-1.6"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/><path d="M3 3l18 18"/></svg>
                                        </button>
                                    </span>
                                </th>
                                @if($ehAdmin)
                                    <th class="whitespace-nowrap px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-gray-500">Emissor</th>
                                @endif
                                <th class="px-6 py-3 text-left text-xs font-semibold uppercase tracking-wider text-gray-500">Situação</th>
                                <th class="whitespace-nowrap px-6 py-3 text-right text-xs font-semibold uppercase tracking-wider text-gray-500">Documentos</th>
                                <th class="px-6 py-3"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-50">
                            @forelse($notas as $nota)
                                <tr class="transition hover:bg-gray-50">
                                    <td class="whitespace-nowrap px-6 py-4 text-xs text-gray-500">{{ $nota->created_at->format('d/m/Y') }}</td>
                                    <td class="px-6 py-4">
                                        <p class="font-medium text-gray-800">{{ $nota->tomador_nome }}</p>
                                        <p class="text-xs text-gray-400">
                                            {{-- Cada pedaço inteiro: se faltar espaço, quebra entre o
                                                 documento e a cidade, nunca no meio de "Santa Maria de Jetibá". --}}
                                            <span class="whitespace-nowrap tabular-nums">{{ $nota->documentoDoTomador() }} <span aria-hidden="true">·</span></span>
                                            <span class="whitespace-nowrap">{{ $nota->local_prestacao_nome }}</span>
                                        </p>
                                    </td>
                                    <td class="px-6 py-4">
                                        <p class="text-xs font-medium text-gray-700">{{ $perfis[$nota->perfil]['rotulo'] ?? ucfirst($nota->perfil) }}</p>
                                        @php
                                            [$rotuloOrigem, $corOrigem, $estiloOrigem, $iconeOrigem] = $origens[$nota->origem] ?? [ucfirst($nota->origem), $cinza, null, null];
                                            // Quem emitiu: só existe pra nota manual (a de API não tem um
                                            // usuário por trás, o próprio selo de origem já diz que foi
                                            // automático). Primeiro nome só, pra não estourar o selo.
                                            if ($nota->origem === 'manual' && $nota->autora) {
                                                $rotuloOrigem .= ' · '.explode(' ', $nota->autora->name)[0];
                                            }
                                        @endphp
                                        <span class="mt-1 inline-flex items-center gap-1 whitespace-nowrap rounded-full border py-0.5 pr-2 text-[11px] font-medium {{ $iconeOrigem ? 'pl-1' : 'pl-2' }} {{ $corOrigem }}" @if($estiloOrigem) style="{{ $estiloOrigem }}" @endif>
                                            @if($iconeOrigem)
                                                {{-- O nome já está no selo: o ícone é enfeite para o leitor de tela. --}}
                                                <img src="{{ $iconeOrigem }}" alt="" width="16" height="16" class="h-4 w-4 shrink-0 object-contain">
                                            @endif
                                            {{ $rotuloOrigem }}
                                        </span>
                                    </td>
                                    <td class="whitespace-nowrap px-6 py-4 font-semibold text-gray-800" data-valor>
                                        <span class="valor-empilhado">
                                            <span class="valor-real">R$ {{ number_format($nota->valor, 2, ',', '.') }}</span>
                                            <span class="valor-mascara tracking-widest text-gray-400">R$ ••••</span>
                                        </span>
                                    </td>
                                    {{-- O gateway gravado na criação, que a nota não troca mais
                                         (Emissores). Só o admin, que é quem escolhe. --}}
                                    @if($ehAdmin)
                                        <td class="whitespace-nowrap px-6 py-4 text-xs text-gray-600" data-emissor="{{ $nota->emissor }}">{{ $nota->rotuloDoEmissor() }}</td>
                                    @endif
                                    <td class="px-6 py-4">
                                        {{-- As quatro situações aparecem como são. Nota recusada não pode
                                             se passar por pendente: no TreinaEdu isso escondeu uma nota
                                             parada por um dia. --}}
                                        @php
                                            [$rotulo, $cor] = match ($nota->status) {
                                                'emitida' => ['Emitida', 'bg-emerald-50 text-emerald-700 border-emerald-200'],
                                                'erro' => ['Não emitida', 'bg-red-50 text-red-700 border-red-200'],
                                                'cancelada' => ['Cancelada', 'bg-gray-100 text-gray-600 border-gray-200'],
                                                default => ['Em emissão', 'bg-amber-50 text-amber-700 border-amber-200'],
                                            };
                                        @endphp
                                        <span class="inline-flex whitespace-nowrap rounded-full border px-2 py-0.5 text-xs font-medium {{ $cor }}">{{ $rotulo }}</span>
                                        {{-- O número do DANFSe, para achar a nota no portal. Número
                                             comprido é de nota antiga que a correção de 08/12/2026
                                             não alcançou, e fica de fora. --}}
                                        @if(in_array($nota->status, ['emitida', 'cancelada'], true) && filled($nota->numero) && strlen($nota->numero) <= 15)
                                            <span class="ml-1 whitespace-nowrap text-xs tabular-nums text-gray-500">nº {{ $nota->numero }}</span>
                                        @endif
                                        {{-- Cancelamento pedido é ASSÍNCRONO: a nota continua "Emitida" (o
                                             documento ainda vale) até o emissor confirmar. Sem este aviso,
                                             clicar em Cancelar pareceria não ter feito nada. --}}
                                        @if($nota->status === 'emitida' && $nota->cancelamento_solicitado_em)
                                            <span class="mt-1 block max-w-xs text-xs font-medium text-amber-600">Cancelamento pedido, aguardando confirmação</span>
                                        @elseif($nota->status === 'emitida' && $nota->cancelamento_recusado)
                                            {{-- A prefeitura recusou o pedido: a nota vale, e o botão
                                                 Cancelar volta para quem quiser tentar de novo. --}}
                                            <span class="mt-1 block max-w-sm text-xs font-medium text-red-600">Cancelamento recusado: {{ $nota->cancelamento_recusado }}</span>
                                        @endif
                                        {{-- Em emissão sem o id do emissor: o envio ficou sem resposta.
                                             Sem este aviso ela parece uma nota normal esperando a
                                             prefeitura, e ninguém confere nada. --}}
                                        @if($nota->status === 'processando' && ! $nota->id_no_emissor)
                                            <p class="mt-1 max-w-sm text-xs text-amber-700">
                                                {{ $nota->aguardaReenvio()
                                                    ? 'O emissor não confirmou o recebimento. A plataforma tenta de novo sozinha, sem duplicar.'
                                                    : 'O emissor não confirmou o recebimento. Confira no '.$nota->painelDoEmissor().' antes de emitir de novo.' }}
                                            </p>
                                        @endif
                                        @if($nota->status === 'erro')
                                            <p class="mt-1 max-w-sm text-xs text-gray-500">{{ $nota->erro }}</p>
                                        @elseif($nota->status === 'cancelada' && $nota->motivo_cancelamento)
                                            <p class="mt-1 max-w-sm text-xs text-gray-400">{{ $nota->motivo_cancelamento }}</p>
                                        @endif
                                    </td>
                                    <td class="whitespace-nowrap px-6 py-4">
                                        <div class="flex items-center justify-end gap-3">
                                            @if($nota->pdf_url)
                                                <a href="{{ $nota->pdf_url }}" target="_blank" rel="noopener" class="font-medium text-emerald-600 hover:text-emerald-700">PDF</a>
                                            @endif
                                            @if($nota->xml_url)
                                                <a href="{{ $nota->xml_url }}" target="_blank" rel="noopener" class="font-medium text-gray-500 hover:text-gray-700">XML</a>
                                            @endif
                                            {{-- Autorizada e sem PDF: o aviso de documentos prontos da
                                                 Notaas pode não vir. A reconciliação vai atrás no primeiro
                                                 dia; o botão é para quem não quer esperar. --}}
                                            @php
                                                $buscarPdf = $nota->status === 'emitida' && ! $nota->cancelamento_solicitado_em
                                                    && ! $nota->pdf_url && $nota->id_no_emissor
                                                    && ($ehAdmin || $nota->origem === 'manual');
                                            @endphp
                                            @if($buscarPdf)
                                                <form method="POST" action="{{ route('notas.verificar', $nota) }}">
                                                    @csrf
                                                    <button type="submit" class="text-xs font-medium text-emerald-600 hover:text-emerald-700">Buscar PDF</button>
                                                </form>
                                            @elseif(! $nota->pdf_url && ! $nota->xml_url)
                                                <span class="text-xs text-gray-300">&mdash;</span>
                                            @endif
                                        </div>
                                    </td>
                                    <td class="whitespace-nowrap px-6 py-4 text-right">
                                        <div class="flex items-center justify-end gap-3">
                                            @if($nota->origem === 'manual')
                                                <a href="{{ route('notas.create', ['repetir' => $nota->id]) }}"
                                                   class="text-xs font-medium text-gray-500 hover:text-emerald-700">Repetir</a>
                                            @endif
                                            {{-- Sem isso, quem cancela ou emite fica sem saber que a
                                                 confirmação leva minutos: a reconciliação só roda a cada
                                                 5 min, e o cron não avisa ninguém. --}}
                                            @if(($nota->status === 'processando' || ($nota->status === 'emitida' && $nota->cancelamento_solicitado_em)) && ($ehAdmin || $nota->origem === 'manual'))
                                                <form method="POST" action="{{ route('notas.verificar', $nota) }}">
                                                    @csrf
                                                    <button type="submit" class="text-xs font-medium text-gray-500 hover:text-emerald-700">Verificar agora</button>
                                                </form>
                                            @endif
                                            @if($nota->status === 'emitida' && ! $nota->cancelamento_solicitado_em && ($ehAdmin || $nota->origem === 'manual'))
                                                <button type="button"
                                                        @click="cancelando = {{ $nota->id }}; clienteDaNota = @js($nota->tomador_nome)"
                                                        class="text-xs font-medium text-red-400 hover:text-red-600">Cancelar</button>
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="{{ $ehAdmin ? 8 : 7 }}" class="px-6 py-12 text-center">
                                        <span class="mx-auto mb-3 flex h-14 w-14 items-center justify-center rounded-2xl bg-emerald-900">
                                            <x-simbolo-da-nota class="h-9 w-9" />
                                        </span>
                                        <p class="text-sm font-medium text-gray-500">
                                            {{ $filtrando ? 'Nenhuma nota com esses filtros.' : 'Nenhuma nota emitida ainda.' }}
                                        </p>
                                        @unless($filtrando)
                                            <p class="mt-1 text-xs text-gray-400">Emita a primeira pelo botão acima.</p>
                                        @endunless
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                @if($notas->hasPages())
                    <div class="border-t border-gray-100 px-6 py-4">{{ $notas->links() }}</div>
                @endif
            </div>
        </div>

        {{-- Cancelamento: pede a justificativa, porque no padrão nacional o
             cancelamento é um evento fiscal com motivo, e sai no documento. --}}
        <div x-show="cancelando !== null" x-cloak
             class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4"
             @keydown.escape.window="cancelando = null">
            <div class="w-full max-w-md rounded-xl bg-white p-6 shadow-xl" @click.outside="cancelando = null">
                <h3 class="text-sm font-bold text-gray-800">Cancelar a nota de <span x-text="clienteDaNota"></span></h3>
                <p class="mt-1 text-xs text-gray-500">
                    O cancelamento é um evento fiscal registrado na prefeitura, com prazo do município.
                    Explique o motivo: ele fica no documento.
                </p>

                <form method="POST" :action="`{{ url('/notas') }}/${cancelando}/cancelar`" class="mt-4">
                    @csrf
                    <label for="motivo" class="mb-1.5 block text-xs font-medium text-gray-700">Motivo do cancelamento</label>
                    <textarea id="motivo" name="motivo" rows="3" required minlength="15" maxlength="255"
                              placeholder="Ex.: valor lançado errado, nota emitida em duplicidade"
                              class="w-full rounded-lg border-gray-300 text-sm focus:border-red-400 focus:ring-red-400"></textarea>

                    <div class="mt-4 flex items-center justify-end gap-3">
                        <button type="button" @click="cancelando = null" class="text-sm text-gray-500 hover:text-gray-700">Voltar</button>
                        <button type="submit" class="rounded-lg bg-red-600 px-4 py-2 text-sm font-semibold text-white transition hover:bg-red-700">
                            Cancelar a nota
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</x-app-layout>

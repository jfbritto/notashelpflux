<x-app-layout>
    <x-slot name="header">
        <h2 class="text-2xl font-semibold leading-tight text-white">Certificado A1</h2>
        <p class="mt-1 text-sm text-emerald-200">O certificado digital que assina as notas do Portal Nacional e a conexão com a Sefin.</p>
    </x-slot>

    @php
        $certificado = $situacao->certificado;
        $registro = $certificado?->registro();
        $data = fn ($momento, $formato = 'd/m/Y') => $momento?->setTimezone('America/Sao_Paulo')->format($formato);
        [$rotuloDoEstado, $corDoEstado] = match ($situacao->estado) {
            \App\Services\Emissor\Nacional\SituacaoDoCertificado::EM_DIA => ['Em dia', 'bg-emerald-50 text-emerald-700 border-emerald-200'],
            \App\Services\Emissor\Nacional\SituacaoDoCertificado::VENCENDO => ['Vence em breve', 'bg-amber-50 text-amber-700 border-amber-200'],
            \App\Services\Emissor\Nacional\SituacaoDoCertificado::URGENTE => ['Vence nesta semana', 'bg-red-50 text-red-700 border-red-200'],
            \App\Services\Emissor\Nacional\SituacaoDoCertificado::VENCIDO => ['Vencido', 'bg-red-50 text-red-700 border-red-200'],
            \App\Services\Emissor\Nacional\SituacaoDoCertificado::COM_PROBLEMA => ['Com problema', 'bg-red-50 text-red-700 border-red-200'],
            default => ['Não configurado', 'bg-gray-100 text-gray-600 border-gray-200'],
        };
        $campo = 'w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm focus:border-emerald-500 focus:ring-emerald-500';
        $rotulo = 'text-xs font-medium uppercase tracking-wider text-gray-400';
    @endphp

    <div class="py-8">
        <div class="mx-auto max-w-4xl px-4 sm:px-6 lg:px-8">
            @if(session('sucesso'))
                <p class="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ session('sucesso') }}</p>
            @endif
            @if(session('erro'))
                <p class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ session('erro') }}</p>
            @endif

            {{-- O em uso, como a Sefin vai ver: titular, validade e de onde veio. --}}
            <div class="mb-6 rounded-xl bg-white p-6 shadow-sm ring-1 ring-emerald-900/5" data-certificado-em-uso>
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <x-cabecalho-da-secao icone="certificado" titulo="Certificado em uso"
                                          :subtitulo="'Ambiente do Portal Nacional: '.(config('fiscal.nacional.ambiente') === 'producao' ? 'produção' : 'produção restrita (homologação)')" />
                    <span class="inline-flex whitespace-nowrap rounded-full border px-2.5 py-0.5 text-xs font-medium {{ $corDoEstado }}" data-estado="{{ $situacao->estado }}">{{ $rotuloDoEstado }}</span>
                </div>

                @if($situacao->aviso())
                    <p class="mb-5 rounded-lg border px-4 py-3 text-sm {{ $situacao->grave() ? 'border-red-200 bg-red-50 text-red-800' : 'border-amber-200 bg-amber-50 text-amber-800' }}">
                        {{-- Aqui mesmo: "na aba Certificado" vira "abaixo". --}}
                        {{ str_replace(['enviado na aba Certificado', 'Envie o novo na aba Certificado'], ['enviado abaixo', 'Envie o novo abaixo'], $situacao->aviso()) }}
                    </p>
                @endif

                @if($certificado)
                    <dl class="grid grid-cols-1 gap-x-6 gap-y-4 sm:grid-cols-2">
                        <div class="sm:col-span-2">
                            <dt class="{{ $rotulo }}">Titular</dt>
                            <dd class="mt-1 text-sm font-medium text-gray-800">{{ $certificado->titular() }}</dd>
                        </div>
                        <div>
                            <dt class="{{ $rotulo }}">CNPJ</dt>
                            <dd class="mt-1 text-sm tabular-nums text-gray-800">{{ \App\Support\Documento::formatar((string) $certificado->cnpj()) }}</dd>
                        </div>
                        <div>
                            <dt class="{{ $rotulo }}">Emitido por</dt>
                            <dd class="mt-1 text-sm text-gray-800">{{ $certificado->emitidoPor() ?? '-' }}</dd>
                        </div>
                        <div>
                            <dt class="{{ $rotulo }}">Válido de</dt>
                            <dd class="mt-1 text-sm tabular-nums text-gray-800">{{ $data($certificado->validoDesde(), 'd/m/Y H:i') }}</dd>
                        </div>
                        <div>
                            <dt class="{{ $rotulo }}">Válido até</dt>
                            <dd class="mt-1 text-sm tabular-nums text-gray-800">
                                {{ $data($certificado->validoAte(), 'd/m/Y H:i') }}
                                @php $dias = $certificado->diasParaVencer(); @endphp
                                <span class="text-gray-500">({{ $dias < 0 ? 'vencido' : ($dias === 0 ? 'vence hoje' : ($dias === 1 ? 'falta 1 dia' : "faltam {$dias} dias")) }})</span>
                            </dd>
                        </div>
                        <div>
                            <dt class="{{ $rotulo }}">De onde vem</dt>
                            <dd class="mt-1 text-sm text-gray-800">
                                @if($registro)
                                    Enviado nesta aba em {{ $data($registro->created_at, 'd/m/Y H:i') }}@if($registro->enviadoPor) por {{ $registro->enviadoPor->name }}@endif
                                @else
                                    Arquivo do servidor (NACIONAL_CERTIFICADO no .env)
                                @endif
                            </dd>
                        </div>
                        <div>
                            <dt class="{{ $rotulo }}">Impressão digital (SHA-256)</dt>
                            <dd class="mt-1 font-mono text-xs text-gray-600" title="{{ $certificado->impressaoDigital() }}">{{ implode(' ', str_split(substr($certificado->impressaoDigital(), 0, 16), 4)) }}…</dd>
                        </div>
                    </dl>

                    <form method="POST" action="{{ route('certificado.conferir') }}" class="mt-5 flex flex-wrap items-center gap-3 border-t border-gray-100 pt-4"
                          x-data="{ conferindo: false }" @submit="conferindo = true">
                        @csrf
                        <button type="submit" :disabled="conferindo"
                                class="rounded-lg border border-emerald-600 px-4 py-2 text-sm font-semibold text-emerald-700 transition hover:bg-emerald-50 disabled:cursor-wait disabled:opacity-60">
                            <span x-text="conferindo ? 'Conferindo...' : 'Conferir com a Sefin'">Conferir com a Sefin</span>
                        </button>
                        <p class="text-xs text-gray-500">Faz uma consulta à Sefin com este certificado, sem emitir nada.</p>
                    </form>
                @elseif($situacao->problema)
                    <p class="text-sm text-gray-600">Envie um certificado abaixo para o Portal Nacional voltar a emitir.</p>
                @else
                    <p class="text-sm text-gray-600">Nenhum certificado configurado: as notas saem pela Notaas. Envie o certificado abaixo para usar o Portal Nacional.</p>
                @endif
            </div>

            {{-- A troca: o novo só entra depois de passar em tudo
                 (TrocarCertificado). Até lá, o atual segue em uso. --}}
            <div class="mb-6 rounded-xl bg-white p-6 shadow-sm ring-1 ring-emerald-900/5">
                <x-cabecalho-da-secao icone="troca" titulo="{{ $certificado ? 'Trocar o certificado' : 'Enviar o certificado' }}"
                                      subtitulo="O arquivo .pfx ou .p12 que a autoridade certificadora entregou, com a senha dele." />

                <form method="POST" action="{{ route('certificado.store') }}" enctype="multipart/form-data"
                      x-data="{ enviando: false }" @submit="enviando = true" @pageshow.window="enviando = false">
                    @csrf
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <label for="certificado" class="mb-1.5 block text-sm font-medium text-gray-700">Arquivo do certificado <span class="text-red-500">*</span></label>
                            <input id="certificado" name="certificado" type="file" accept=".pfx,.p12" required
                                   class="block w-full text-sm text-gray-600 file:mr-3 file:rounded-lg file:border-0 file:bg-emerald-50 file:px-4 file:py-2.5 file:text-sm file:font-medium file:text-emerald-800 hover:file:bg-emerald-100">
                            @error('certificado') <p class="mt-1 text-xs text-red-600" data-erro-do-certificado>{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="senha_do_certificado" class="mb-1.5 block text-sm font-medium text-gray-700">Senha do certificado <span class="text-red-500">*</span></label>
                            {{-- autocomplete off: o navegador ofereceria a senha do login. --}}
                            <input id="senha_do_certificado" name="senha_do_certificado" type="password" required autocomplete="off" class="{{ $campo }}">
                            @error('senha_do_certificado') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    <div class="mt-4 rounded-lg bg-gray-50 px-4 py-3 text-xs text-gray-600">
                        <p class="font-medium text-gray-700">Antes de entrar no lugar do atual, o novo é conferido:</p>
                        <ul class="mt-1 list-inside list-disc space-y-0.5">
                            <li>a senha abre o arquivo, inclusive no formato antigo, que é convertido;</li>
                            <li>a chave privada corresponde ao certificado;</li>
                            <li>o CNPJ é o da empresa ({{ \App\Support\Documento::formatar($situacao->empresa->cnpj) }}), o certificado já vale e não vence antes do atual;</li>
                            <li>a Sefin aceita a conexão com ele, sem emitir nada.</li>
                        </ul>
                        <p class="mt-2">Se algo falhar, nada muda e o atual continua em uso. O arquivo e a senha ficam guardados cifrados; o certificado anterior é apagado e fica só no histórico.</p>
                    </div>

                    <div class="mt-4 flex justify-end">
                        <button type="submit" :disabled="enviando"
                                class="rounded-lg bg-emerald-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-emerald-700 disabled:cursor-wait disabled:opacity-60">
                            <span x-text="enviando ? 'Conferindo...' : 'Conferir e trocar'">Conferir e trocar</span>
                        </button>
                    </div>
                </form>
            </div>

            {{-- Quem é avisado, e quando (AvisarCertificadoCommand). --}}
            <div class="mb-6 rounded-xl bg-white p-6 shadow-sm ring-1 ring-emerald-900/5" data-avisos>
                <x-cabecalho-da-secao icone="aviso" titulo="Avisos de vencimento" subtitulo="Para a troca não pegar ninguém de surpresa." />

                <ul class="space-y-2 text-sm text-gray-700">
                    <li>Na plataforma: uma faixa no topo de todas as telas do admin, a partir de {{ config('fiscal.nacional.dias_de_aviso_do_certificado') }} dias antes do vencimento.</li>
                    <li>
                        Por e-mail, para {{ $destinatarios->implode(', ') ?: 'nenhum admin' }}:
                        a {{ collect($diasDeAviso)->filter()->implode(', ') }} dias do vencimento e no dia, toda semana depois de vencido e todo dia se o certificado não abrir.
                    </li>
                </ul>
                @unless($emailLigado)
                    <p class="mt-4 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800" data-email-desligado>
                        O envio de e-mail não está configurado no servidor (MAIL_MAILER={{ config('mail.default') }}): os avisos por e-mail ficam só no log até o MAIL_* do .env ser preenchido.
                    </p>
                @endunless
            </div>

            @if($historico->isNotEmpty())
                <div class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-emerald-900/5">
                    <x-cabecalho-da-secao icone="historico" titulo="Certificados anteriores" subtitulo="Só os dados de leitura: o arquivo e a senha foram apagados na troca." />

                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="border-b border-gray-100 text-left text-xs uppercase tracking-wider text-gray-400">
                                <tr>
                                    <th class="py-2 pr-4 font-medium">Válido até</th>
                                    <th class="py-2 pr-4 font-medium">Enviado</th>
                                    <th class="py-2 font-medium">Substituído em</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-50 text-gray-700">
                                @foreach($historico as $anterior)
                                    <tr>
                                        <td class="py-2 pr-4 tabular-nums">{{ $data($anterior->valido_ate) }}</td>
                                        <td class="py-2 pr-4">{{ $data($anterior->created_at) }}@if($anterior->enviadoPor) por {{ $anterior->enviadoPor->name }}@endif</td>
                                        <td class="py-2 tabular-nums">{{ $data($anterior->substituido_em) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endif
        </div>
    </div>
</x-app-layout>

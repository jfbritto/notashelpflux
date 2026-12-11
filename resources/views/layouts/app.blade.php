<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        {{-- A plataforma é clara, e só. Sem isto o navegador escurece a
             página por conta própria quando o sistema está em modo escuro, e o
             resultado é um cinza lavado que não é o desenho de ninguém. --}}
        <meta name="color-scheme" content="light">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>{{ config('app.name', 'Laravel') }}</title>
        <link rel="icon" href="/favicon.svg" type="image/svg+xml">

        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600,700&display=swap" rel="stylesheet" />

        {{-- O olhinho da lista (10/12/2026): com os valores escondidos neste
             navegador, a classe entra antes do primeiro desenho, e o valor
             não pisca na tela enquanto o Alpine carrega. --}}
        <script>
            if (localStorage.getItem('notas:valores-escondidos') === '1') {
                document.documentElement.classList.add('valores-escondidos');
            }
        </script>

        <!-- Scripts -->
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="font-sans text-gray-900 antialiased">
        <div class="min-h-screen bg-[#f1f5f2]">
            {{-- O topo verde, da navegação ao título da tela, termina na borda
                 serrilhada de um recibo: é a identidade da plataforma. --}}
            <div class="borda-de-recibo bg-emerald-900">
                @include('layouts.navigation')

                @isset($header)
                    <header>
                        <div class="mx-auto max-w-7xl px-4 pb-8 pt-6 sm:px-6 lg:px-8">
                            {{ $header }}
                        </div>
                    </header>
                @endisset
            </div>

            {{-- O certificado A1 vencendo, vencido ou com problema, em todas as
                 telas do admin (SituacaoDoCertificado). Na própria aba não:
                 lá a situação já está no topo. --}}
            @can('admin')
                @php $avisoDoCertificado = request()->routeIs('certificado.*') ? null : \App\Services\Emissor\Nacional\SituacaoDoCertificado::avisoEmCache(auth()->user()->empresa); @endphp
                @if($avisoDoCertificado)
                    <div class="mx-auto max-w-7xl px-4 pt-6 sm:px-6 lg:px-8">
                        <p class="rounded-lg border px-4 py-3 text-sm {{ $avisoDoCertificado['grave'] ? 'border-red-200 bg-red-50 text-red-800' : 'border-amber-200 bg-amber-50 text-amber-800' }}" data-aviso-do-certificado>
                            {{ $avisoDoCertificado['texto'] }}
                            <a href="{{ route('certificado.index') }}" class="ml-1 whitespace-nowrap font-semibold underline">Abrir a aba Certificado</a>
                        </p>
                    </div>
                @endif
            @endcan

            {{-- O que o login avisa ao entrar, como o código de recuperação
                 gasto (DoisFatoresController). --}}
            @if(session('aviso_de_acesso'))
                <div class="mx-auto max-w-7xl px-4 pt-6 sm:px-6 lg:px-8">
                    <p class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800" data-aviso-de-acesso>{{ session('aviso_de_acesso') }}</p>
                </div>
            @endif

            <!-- Page Content -->
            <main>
                {{ $slot }}
            </main>
        </div>
        @stack('scripts')
    </body>
</html>

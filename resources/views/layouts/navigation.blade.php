{{-- Mora dentro do topo verde do layout (layouts/app), por isso as cores claras. --}}
<nav x-data="{ open: false }" class="border-b border-emerald-800/70">
    <!-- Primary Navigation Menu -->
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        <div class="flex justify-between h-16">
            <div class="flex">
                <!-- Logo -->
                <div class="shrink-0 flex items-center">
                    <a href="{{ route('dashboard') }}">
                        <x-application-logo />
                    </a>
                </div>

                <!-- Navigation Links -->
                <div class="hidden space-x-8 sm:-my-px sm:ms-10 sm:flex">
                    <x-nav-link :href="route('painel')" :active="request()->routeIs('painel')">
                        Painel
                    </x-nav-link>
                    <x-nav-link :href="route('notas.index')" :active="request()->routeIs('notas.*')">
                        Notas fiscais
                    </x-nav-link>
                    @can('admin')
                        <x-nav-link :href="route('certificado.index')" :active="request()->routeIs('certificado.*')">
                            Certificado
                            @if(\App\Services\Emissor\Nacional\SituacaoDoCertificado::avisoEmCache(auth()->user()->empresa))
                                {{-- O mesmo aviso da faixa, para quem já está na aba. --}}
                                <span class="ml-1.5 h-2 w-2 rounded-full bg-amber-400" aria-label="pede atenção"></span>
                            @endif
                        </x-nav-link>
                        <x-nav-link :href="route('usuarios.index')" :active="request()->routeIs('usuarios.*')">
                            Usuários
                        </x-nav-link>
                    @endcan
                    {{-- A plataforma: o cadastro das empresas clientes. --}}
                    @can('plataforma')
                        <x-nav-link :href="route('plataforma.empresas.index')" :active="request()->routeIs('plataforma.*')">
                            Empresas
                        </x-nav-link>
                    @endcan
                </div>
            </div>

            <div class="flex items-center gap-1 sm:gap-2">
            {{-- O olhinho (10/12/2026): esconde os valores em todas as telas,
                 neste navegador. A escolha fica no localStorage, o <head> do
                 layout a aplica antes de desenhar, e os ícones trocam pela
                 classe do <html> (app.css). O clique é do app.js. --}}
            <button type="button" data-olho-dos-valores onclick="window.alternarValores()"
                    aria-pressed="false" aria-label="Esconder os valores" title="Esconder os valores"
                    class="rounded-md p-2 text-emerald-200 transition hover:bg-emerald-800 hover:text-white focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-300">
                <svg class="so-com-valores-visiveis h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
                <svg class="so-com-valores-escondidos h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.6 5.1A10.7 10.7 0 0 1 12 5c6.4 0 10 7 10 7a17.6 17.6 0 0 1-2.6 3.5M6.6 6.6C3.7 8.4 2 12 2 12s3.6 7 10 7a9.7 9.7 0 0 0 5.4-1.6"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/><path d="M3 3l18 18"/></svg>
            </button>

            <!-- Settings Dropdown -->
            <div class="hidden sm:flex sm:items-center sm:ms-6">
                <x-dropdown align="right" width="48">
                    <x-slot name="trigger">
                        <button class="inline-flex items-center gap-2 rounded-md border border-transparent px-2 py-1.5 text-sm font-medium leading-4 text-emerald-100 transition duration-150 ease-in-out hover:text-white focus:outline-none">
                            <span class="flex h-7 w-7 items-center justify-center rounded-full bg-emerald-700 text-xs font-semibold text-white">{{ mb_strtoupper(mb_substr(Auth::user()->name, 0, 1)) }}</span>
                            <div>{{ Auth::user()->name }}</div>

                            <div class="ms-1">
                                <svg class="fill-current h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd" />
                                </svg>
                            </div>
                        </button>
                    </x-slot>

                    <x-slot name="content">
                        <x-dropdown-link :href="route('profile.edit')">
                            {{ __('Profile') }}
                        </x-dropdown-link>

                        <!-- Authentication -->
                        <form method="POST" action="{{ route('logout') }}">
                            @csrf

                            <x-dropdown-link :href="route('logout')"
                                    onclick="event.preventDefault();
                                                this.closest('form').submit();">
                                {{ __('Log Out') }}
                            </x-dropdown-link>
                        </form>
                    </x-slot>
                </x-dropdown>
            </div>

            <!-- Hamburger -->
            <div class="-me-2 flex items-center sm:hidden">
                <button @click="open = ! open" class="inline-flex items-center justify-center rounded-md p-2 text-emerald-200 transition duration-150 ease-in-out hover:bg-emerald-800 hover:text-white focus:bg-emerald-800 focus:text-white focus:outline-none">
                    <svg class="h-6 w-6" stroke="currentColor" fill="none" viewBox="0 0 24 24">
                        <path :class="{'hidden': open, 'inline-flex': ! open }" class="inline-flex" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16" />
                        <path :class="{'hidden': ! open, 'inline-flex': open }" class="hidden" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </button>
            </div>
            </div>
        </div>
    </div>

    <!-- Responsive Navigation Menu -->
    <div :class="{'block': open, 'hidden': ! open}" class="hidden sm:hidden">
        <div class="pt-2 pb-3 space-y-1">
            <x-responsive-nav-link :href="route('painel')" :active="request()->routeIs('painel')">
                Painel
            </x-responsive-nav-link>
            <x-responsive-nav-link :href="route('notas.index')" :active="request()->routeIs('notas.*')">
                Notas fiscais
            </x-responsive-nav-link>
            @can('admin')
                <x-responsive-nav-link :href="route('certificado.index')" :active="request()->routeIs('certificado.*')">
                    Certificado
                </x-responsive-nav-link>
                <x-responsive-nav-link :href="route('usuarios.index')" :active="request()->routeIs('usuarios.*')">
                    Usuários
                </x-responsive-nav-link>
            @endcan
            @can('plataforma')
                <x-responsive-nav-link :href="route('plataforma.empresas.index')" :active="request()->routeIs('plataforma.*')">
                    Empresas
                </x-responsive-nav-link>
            @endcan
        </div>

        <!-- Responsive Settings Options -->
        <div class="border-t border-emerald-800 pb-1 pt-4">
            <div class="px-4">
                <div class="text-base font-medium text-white">{{ Auth::user()->name }}</div>
                <div class="text-sm font-medium text-emerald-200">{{ Auth::user()->email }}</div>
            </div>

            <div class="mt-3 space-y-1">
                <x-responsive-nav-link :href="route('profile.edit')">
                    {{ __('Profile') }}
                </x-responsive-nav-link>

                <!-- Authentication -->
                <form method="POST" action="{{ route('logout') }}">
                    @csrf

                    <x-responsive-nav-link :href="route('logout')"
                            onclick="event.preventDefault();
                                        this.closest('form').submit();">
                        {{ __('Log Out') }}
                    </x-responsive-nav-link>
                </form>
            </div>
        </div>
    </div>
</nav>

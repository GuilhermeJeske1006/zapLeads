@php
    $brand = app(\App\Services\WhiteLabel\BrandContext::class);
    $empresa = app(\App\Services\Tenancy\TenantContext::class)->empresa();
    $domain = $brand->domain();
    if (request()->routeIs('admin.*', 'brand.panel.*')
        || ($domain?->empresa_id !== null && (int) $domain->empresa_id !== $empresa?->id)) {
        $empresa = null;
    }
    $companyLogo = $empresa?->logo_url;
    $brandName = ($companyLogo ? $empresa->nome : null) ?: $brand->name();
    $panelFont = \App\Models\Empresa::PANEL_FONTS[$empresa?->painel_fonte] ?? null;
    $isDenseWorkspace = request()->routeIs(
        'admin.tenants.studio',
        'admin.agents.*',
        'admin.costs.*',
        'chat.*',
        'leads.*',
        'simulador.*'
    );
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-theme="{{ $brand->theme() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="app-authenticated" content="1">
    <title>{{ $brandName }} - {{ $title ?? '' }}</title>

    @if ($brand->brand()?->favicon_path)
        <link rel="icon" href="{{ $brand->faviconUrl() }}" />
    @else
        <link rel="icon" type="image/png" href="{{ asset('favicon/favicon-96x96.png') }}" sizes="96x96" />
        <link rel="icon" type="image/svg+xml" href="{{ asset('favicon/favicon.svg') }}" />
        <link rel="shortcut icon" href="{{ asset('favicon/favicon.ico') }}" />
        <link rel="apple-touch-icon" sizes="180x180" href="{{ asset('favicon/apple-touch-icon.png') }}" />
        <link rel="manifest" href="{{ asset('favicon/site.webmanifest') }}" />
    @endif

    <meta name="color-scheme" content="{{ $brand->theme() }}">
    <meta name="theme-color" content="{{ $brand->backgroundColor() }}">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
    @stack('styles')
    <x-brand-theme :panel-primary="$empresa?->painel_cor_primaria" :panel-background="$empresa?->painel_cor_fundo" :panel-font="$panelFont" />
    <style>
        [x-cloak] { display: none !important; }
    </style>
</head>
<body class="app-layout bg-gray-950 text-gray-100 font-inter antialiased"
      style="background-color: var(--panel-background, var(--brand-bg, #030712));"
      x-data="{
          sidebarOpen: false,
          denseWorkspace: @js($isDenseWorkspace),
          sidebarCollapsed: false,
          userOverride: null,
          computeCollapsed() {
              const w = window.innerWidth;
              if (w < 768) return false;
              if (this.userOverride !== null) return this.userOverride;
              if (w < 1024) return true;
              if (this.denseWorkspace && w < 1280) return true;
              try {
                  const saved = localStorage.getItem('app_sidebar_collapsed');
                  if (saved === '1') return true;
                  if (saved === '0') return false;
              } catch (e) {}
              return false;
          },
          init() {
              this.sidebarCollapsed = this.computeCollapsed();
          },
          toggleSidebarCollapse() {
              this.sidebarCollapsed = !this.sidebarCollapsed;
              this.userOverride = this.sidebarCollapsed;
              if (window.innerWidth >= 1024) {
                  try { localStorage.setItem('app_sidebar_collapsed', this.sidebarCollapsed ? '1' : '0'); } catch (e) {}
              }
          },
          expandAndFocus(selector) {
              this.sidebarCollapsed = false;
              this.userOverride = false;
              this.$nextTick(() => document.querySelector(selector)?.focus());
          },
          handleResize() {
              if (window.innerWidth >= 768) this.sidebarOpen = false;
              if (this.userOverride === null) {
                  this.sidebarCollapsed = this.computeCollapsed();
              }
          }
      }"
      @keydown.escape.window="sidebarOpen = false"
      @resize.window="handleResize()">

<a href="#main-content" class="sr-only focus:not-sr-only focus:fixed focus:top-4 focus:left-4 focus:z-[100] focus:px-4 focus:py-2 focus:bg-green-500 focus:text-black focus:rounded-lg focus:font-medium focus:text-sm">{{ __('messages.skip_to_content') }}</a>

<div class="flex h-full overflow-hidden">
    {{-- Sidebar: fixed column from md up (collapsible icon rail), drawer below md --}}
    <div x-show="sidebarOpen" x-cloak x-transition.opacity class="fixed inset-0 z-40 bg-black/60 md:hidden" @click="sidebarOpen = false" aria-hidden="true"></div>

    <aside id="app-sidebar"
           x-trap.inert.noscroll="sidebarOpen && window.innerWidth < 768"
           :data-collapsed="sidebarCollapsed ? 'true' : 'false'"
           class="hidden md:flex flex-col w-64 md:w-56 xl:w-60 bg-gray-900 border-r border-gray-800 flex-shrink-0"
           :class="sidebarOpen && 'max-md:flex max-md:fixed max-md:inset-y-0 max-md:left-0 max-md:z-50 max-md:shadow-2xl'">
        {{-- Logo --}}
        <div class="sidebar-header flex items-center gap-2.5 px-4 py-4 border-b border-gray-800 min-w-0">
            <img src="{{ $companyLogo ?? $brand->logoUrl() }}" alt="" class="h-8 max-w-10 object-contain shrink-0">
            <span class="sidebar-label text-base font-bold text-white truncate" title="{{ $brandName }}">{{ $brandName }}</span>
            <button type="button" @click="toggleSidebarCollapse()"
                    :aria-expanded="(!sidebarCollapsed).toString()"
                    aria-controls="app-sidebar"
                    :aria-label="sidebarCollapsed ? @js(__('messages.expand_menu')) : @js(__('messages.collapse_menu'))"
                    :title="sidebarCollapsed ? @js(__('messages.expand_menu')) : @js(__('messages.collapse_menu'))"
                    class="sidebar-expanded-only hidden md:inline-flex ml-auto shrink-0 w-8 h-8 items-center justify-center text-gray-400 hover:text-white hover:bg-gray-800 rounded-lg transition-colors">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 19l-7-7 7-7m8 14l-7-7 7-7"/></svg>
            </button>
            <button type="button" @click="sidebarOpen = false" aria-label="{{ __('messages.close_menu') }}"
                    class="md:hidden ml-auto shrink-0 w-11 h-11 flex items-center justify-center text-gray-400 hover:text-white rounded-lg">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>

        {{-- Nav --}}
        <nav class="sidebar-nav flex-1 px-2.5 py-3.5 space-y-1 overflow-y-auto overflow-x-hidden" aria-label="{{ __('messages.main_menu') }}">
            @include('layouts.partials.nav')
        </nav>

        {{-- User --}}
        <div class="sidebar-footer-area px-2.5 py-3 border-t border-gray-800 relative" x-data="{ open: false }" @keydown.escape.window="open = false">
            <button @click="open = !open" :aria-expanded="open.toString()" aria-haspopup="true"
                    title="{{ auth()->user()->name }} ({{ auth()->user()->email }})"
                    class="sidebar-user-btn w-full flex items-center gap-2.5 px-2.5 py-2 rounded-lg transition-colors group {{ request()->routeIs('profile*') ? 'bg-green-600/10 ring-1 ring-green-600/20' : 'hover:bg-gray-800' }}" type="button">
                <div class="w-8 h-8 bg-green-600/20 border border-green-600/30 rounded-full flex items-center justify-center text-sm font-semibold text-green-400 shrink-0">
                    {{ strtoupper(substr(auth()->user()->name, 0, 1)) }}
                </div>
                <div class="sidebar-label flex-1 min-w-0 text-left">
                    <p class="text-sm font-medium text-white truncate">{{ auth()->user()->name }}</p>
                    <p class="text-xs text-gray-500 truncate">{{ auth()->user()->email }}</p>
                </div>
                <svg class="sidebar-label w-4 h-4 text-gray-500 shrink-0 transition-transform" :class="open ? 'rotate-180' : ''" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
                </svg>
            </button>

            {{-- Dropdown --}}
            <div
                x-show="open"
                x-transition:enter="transition ease-out duration-100"
                x-transition:enter-start="opacity-0 translate-y-1"
                x-transition:enter-end="opacity-100 translate-y-0"
                x-transition:leave="transition ease-in duration-75"
                x-transition:leave-start="opacity-100 translate-y-0"
                x-transition:leave-end="opacity-0 translate-y-1"
                @click.outside="open = false"
                role="menu"
                class="sidebar-user-menu mt-1 bg-gray-800 border border-gray-700 rounded-lg overflow-hidden shadow-xl"
                style="display: none"
            >
                <a href="{{ route('profile.edit') }}"
                   class="flex items-center gap-3 px-4 py-2.5 text-sm text-gray-300 hover:bg-gray-700 hover:text-white transition-colors">
                    <svg class="w-4 h-4 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/>
                    </svg>
                    {{ __('Profile') }}
                </a>

                <div class="border-t border-gray-700">
                    <form action="{{ route('logout') }}" method="POST">
                        @csrf
                        <button type="submit" class="w-full flex items-center gap-3 px-4 py-2.5 text-sm text-gray-300 hover:bg-red-600/10 hover:text-red-400 transition-colors">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/>
                            </svg>
                            {{ __('messages.logout') }}
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </aside>
    <script>
        (function () {
            var el = document.getElementById('app-sidebar');
            if (!el) return;
            var w = window.innerWidth;
            var dense = @json($isDenseWorkspace);
            var collapsed = false;
            if (w >= 768) {
                if (w < 1024) {
                    collapsed = true;
                } else if (dense && w < 1280) {
                    collapsed = true;
                } else {
                    try { collapsed = localStorage.getItem('app_sidebar_collapsed') === '1'; } catch (e) {}
                }
            }
            el.setAttribute('data-collapsed', collapsed ? 'true' : 'false');
        })();
    </script>

    {{-- Main --}}
    <div class="flex-1 min-w-0 min-h-0 flex flex-col overflow-hidden">
        {{-- Topbar --}}
        <header class="bg-gray-900 border-b border-gray-800 px-4 sm:px-6 py-3.5 flex items-center gap-2.5 sm:gap-3 min-w-0">
            <button type="button" @click="sidebarOpen = true" aria-controls="app-sidebar" :aria-expanded="sidebarOpen.toString()" aria-label="{{ __('messages.open_menu') }}"
                    class="md:hidden shrink-0 w-11 h-11 -ml-1 flex items-center justify-center text-gray-300 hover:text-white hover:bg-gray-800 rounded-lg">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"/></svg>
            </button>
            <button type="button" @click="toggleSidebarCollapse()"
                    aria-controls="app-sidebar"
                    :aria-expanded="(!sidebarCollapsed).toString()"
                    :aria-label="sidebarCollapsed ? @js(__('messages.expand_menu')) : @js(__('messages.collapse_menu'))"
                    :title="sidebarCollapsed ? @js(__('messages.expand_menu')) : @js(__('messages.collapse_menu'))"
                    class="sidebar-topbar-expand hidden md:inline-flex shrink-0 w-9 h-9 -ml-1 items-center justify-center text-gray-400 hover:text-white hover:bg-gray-800 rounded-lg transition-colors">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 5l7 7-7 7M5 5l7 7-7 7"/>
                </svg>
            </button>
            @if ($companyLogo)
                <img src="{{ $companyLogo }}" alt="{{ $brandName }}" class="md:hidden h-7 max-w-12 object-contain shrink-0">
            @endif
            <h1 class="min-w-0 text-base sm:text-lg font-semibold text-white truncate" title="{{ $title ?? '' }}">{{ $title ?? '' }}</h1>
            @if (auth()->user()?->isMasterAdmin() && request()->routeIs('admin.*'))
                <span class="hidden sm:inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-semibold border border-violet-500/30 bg-violet-500/15 text-violet-200 shrink-0">
                    Superadmin
                </span>
            @endif
            <div class="ml-auto flex shrink-0 items-center gap-2">
                <a href="{{ route('lang.switch', 'pt_BR') }}" lang="pt-BR" title="Português" @if (app()->getLocale() === 'pt_BR') aria-current="true" @endif
                   class="min-w-[36px] min-h-[36px] sm:min-w-0 sm:min-h-0 inline-flex items-center justify-center px-2.5 py-1.5 sm:px-2 sm:py-1 text-xs rounded    {{ app()->getLocale() === 'pt_BR' ? 'bg-green-600 text-white' : 'text-gray-300 hover:text-white' }}">PT</a>
                <a href="{{ route('lang.switch', 'es') }}" lang="es" title="Español" @if (app()->getLocale() === 'es') aria-current="true" @endif
                   class="min-w-[36px] min-h-[36px] sm:min-w-0 sm:min-h-0 inline-flex items-center justify-center px-2.5 py-1.5 sm:px-2 sm:py-1 text-xs rounded    {{ app()->getLocale() === 'es' ? 'bg-green-600 text-white' : 'text-gray-300 hover:text-white' }}">ES</a>
            </div>
        </header>

        {{-- Content --}}
        <main id="main-content" class="flex-1 min-h-0 overflow-y-auto bg-gray-950">
            <div class="p-4 sm:p-6">
                @if (session('success'))
                    <div class="ui-alert ui-alert-success mb-4" role="status">
                        {{ session('success') }}
                    </div>
                @endif
                {{ $slot }}
            </div>
        </main>
    </div>
</div>

{{-- Toast (Livewire events) --}}
<div
    x-data="{ show: false, message: '', type: 'success' }"
    x-on:toast.window="message = $event.detail[0]?.message ?? $event.detail.message; type = $event.detail[0]?.type ?? $event.detail.type ?? 'success'; show = true; setTimeout(() => show = false, 3000)"
    x-show="show"
    x-transition
    :role="type === 'error' ? 'alert' : 'status'"
    :aria-live="type === 'error' ? 'assertive' : 'polite'"
    class="fixed bottom-4 right-4 max-w-[calc(100%-2rem)] sm:bottom-6 sm:right-6 z-50 px-4 py-3 rounded-xl text-sm font-medium shadow-lg break-words"
    :class="{ success:'bg-green-600 text-white', info: 'bg-gray-700 text-white' }[type] ?? 'bg-red-600 text-white'"
    style="display:none"
>
    <span x-text="message"></span>
</div>

{{-- Global confirmation modal --}}
<x-confirm-modal />

@livewireScripts
@stack('scripts')
</body>
</html>

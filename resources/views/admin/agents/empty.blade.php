<x-app-layout>
    <x-slot name="title">Superadmin — Agentes &amp; Fluxos</x-slot>

    <div class="ui-card space-y-4 max-w-2xl">
        <div>
            <p class="text-xs font-semibold uppercase tracking-wider text-violet-300">Painel Admin — Agentes &amp; Fluxos</p>
            <h2 class="text-base font-semibold text-white mt-1">Nenhuma empresa cadastrada ainda</h2>
            <p class="text-sm text-gray-400 mt-1">
                Provisione ou cadastre uma empresa primeiro para configurar agentes IA, fluxos personalizados, integrações e templates para ela.
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <a href="{{ route('admin.tenants.create') }}" class="ui-btn ui-btn-sm ui-btn-primary">
                + Criar Nova Empresa
            </a>
            <a href="{{ route('admin.operations.index') }}" class="ui-btn ui-btn-sm ui-btn-secondary">
                Ir para Operações &amp; Empresas →
            </a>
        </div>
    </div>
</x-app-layout>

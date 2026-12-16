@php($deletionErrors = $errors->getBag('tenantDeletion'))
<section id="excluir-empresa" class="ui-card mt-6 scroll-mt-6 space-y-5 border border-red-900/60" aria-labelledby="tenant-danger-heading">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <h2 id="tenant-danger-heading" class="text-lg font-semibold text-white">Status e exclusão da empresa</h2>
        @if ($empresa->ativo)
            <span class="ui-badge ui-badge-green">Ativa</span>
        @else
            <span class="ui-badge ui-badge-red">Inativa</span>
        @endif
    </div>

    <div class="space-y-2">
        @if ($empresa->ativo)
            <p class="ui-hint">Desativar tira o catálogo do ar, desliga bot, piloto automático e envio automático e para o motor de agentes, ferramentas e workflows. Os dados ficam guardados.</p>
            <form method="POST" action="{{ route('admin.tenants.status', $empresa) }}"
                  data-confirm="{{ 'Desativar ' . $empresa->nome . '? Bots e automações param na hora.' }}"
                  data-confirm-title="Desativar empresa"
                  data-confirm-tone="warning"
                  data-confirm-action="Desativar empresa">
                @csrf
                <input type="hidden" name="action" value="deactivate">
                <button type="submit" class="ui-btn ui-btn-warning">
                    Desativar empresa
                </button>
            </form>
        @else
            <p class="ui-hint">Reativar volta o catálogo e o motor de IA. Bot, piloto automático e envio automático continuam desligados até alguém ligar de novo.</p>
            <form method="POST" action="{{ route('admin.tenants.status', $empresa) }}">
                @csrf
                <input type="hidden" name="action" value="reactivate">
                <button type="submit" class="ui-btn ui-btn-secondary">Reativar empresa</button>
            </form>
        @endif
    </div>

    <div class="space-y-3 border-t border-gray-800 pt-5">
        <h3 class="text-base font-semibold text-white">Excluir empresa</h3>
        <p class="ui-hint">
            Apaga a empresa e todos os dados dela (leads, conversas, agentes, workflows, integrações, bases de conhecimento, membros) e desativa os domínios próprios. Não dá para desfazer. A conta do proprietário continua existindo.
        </p>

        @if ($empresa->ativo)
            <p class="ui-alert ui-alert-info">Desative a empresa antes de excluí-la.</p>
        @else
            <form method="POST" action="{{ route('admin.tenants.destroy', $empresa) }}" class="space-y-3">
                @csrf
                @method('DELETE')
                <div class="max-w-sm">
                    <label for="tenant-delete-confirmation" class="ui-label">Digite <strong>{{ $empresa->slug }}</strong> para confirmar</label>
                    <input id="tenant-delete-confirmation" name="confirmacao" type="text" autocomplete="off" required
                           class="ui-control"
                           @if ($deletionErrors->has('confirmacao')) aria-invalid="true" aria-describedby="tenant-delete-confirmation-error" @endif>
                    @if ($deletionErrors->has('confirmacao'))
                        <p id="tenant-delete-confirmation-error" class="ui-error" role="alert">{{ $deletionErrors->first('confirmacao') }}</p>
                    @endif
                </div>
                <button type="submit" class="ui-btn ui-btn-danger">Excluir empresa definitivamente</button>
            </form>
        @endif
    </div>
</section>

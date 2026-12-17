@if ($ownerMode === 'new')
    <div class="grid grid-cols-1 {{ $prefix === 'wiz' ? 'md:grid-cols-2' : '' }} gap-4 pt-2">
        <div>
            <label for="{{ $prefix }}-owner-name" class="ui-label">
                Nome do responsável <span class="ui-required">*</span>
            </label>
            <input id="{{ $prefix }}-owner-name" type="text" wire:model="ownerName"
                   placeholder="Ex.: Dra. Marina Silva"
                   class="ui-control"
                   @error('ownerName') aria-invalid="true" aria-describedby="{{ $prefix }}-owner-name-err" @enderror>
            @error('ownerName') <p id="{{ $prefix }}-owner-name-err" class="ui-error" role="alert">{{ $message }}</p> @enderror
        </div>

        <div>
            <label for="{{ $prefix }}-owner-email" class="ui-label">
                E-mail de login <span class="ui-required">*</span>
            </label>
            <input id="{{ $prefix }}-owner-email" type="email" wire:model="ownerEmail"
                   placeholder="marina@clinica.com.br"
                   class="ui-control"
                   @error('ownerEmail') aria-invalid="true" aria-describedby="{{ $prefix }}-owner-email-err" @enderror>
            @error('ownerEmail') <p id="{{ $prefix }}-owner-email-err" class="ui-error" role="alert">{{ $message }}</p> @enderror
        </div>

        <div class="{{ $prefix === 'wiz' ? 'md:col-span-2' : '' }}">
            <label for="{{ $prefix }}-owner-password" class="ui-label">
                Senha inicial <span class="ui-required">*</span>
            </label>
            <div class="flex flex-col sm:flex-row gap-2">
                <input id="{{ $prefix }}-owner-password" type="text" wire:model="ownerPassword"
                       placeholder="Mínimo 8 caracteres"
                       autocomplete="new-password"
                       class="ui-control font-mono"
                       @error('ownerPassword') aria-invalid="true" aria-describedby="{{ $prefix }}-owner-password-err" @enderror>
                <button type="button" wire:click="generatePassword" class="ui-btn ui-btn-secondary shrink-0">
                    Gerar senha segura
                </button>
            </div>
            <p class="ui-hint">Ao concluir, exibiremos as credenciais uma única vez com botão para copiar e enviar ao cliente.</p>
            @error('ownerPassword') <p id="{{ $prefix }}-owner-password-err" class="ui-error" role="alert">{{ $message }}</p> @enderror
        </div>
    </div>
@else
    <div class="space-y-4 pt-2">
        @if ($eligibleUsers->isNotEmpty())
            <div>
                <label for="{{ $prefix }}-existing-owner-id" class="ui-label">Selecionar usuário disponível</label>
                <select id="{{ $prefix }}-existing-owner-id" wire:model="existingOwnerId" class="ui-control">
                    <option value="">— Selecione um usuário ou digite o e-mail abaixo —</option>
                    @foreach ($eligibleUsers as $u)
                        <option value="{{ $u->id }}">
                            {{ $u->name }} ({{ $u->email }}){{ $u->is_master_admin ? ' — Superadmin' : '' }}
                        </option>
                    @endforeach
                </select>
            </div>
        @else
            <div class="ui-alert ui-alert-info text-xs">
                Nenhum usuário existente sem empresa disponível no momento. Você pode voltar para <strong>Criar novo usuário proprietário</strong>.
            </div>
        @endif

        <div>
            <label for="{{ $prefix }}-existing-owner-email" class="ui-label">Ou informe o e-mail do usuário existente</label>
            <input id="{{ $prefix }}-existing-owner-email" type="email" wire:model="existingOwnerEmail"
                   placeholder="usuario@empresa.com"
                   class="ui-control"
                   @error('existingOwnerEmail') aria-invalid="true" aria-describedby="{{ $prefix }}-existing-owner-email-err" @enderror>
            @error('existingOwnerEmail') <p id="{{ $prefix }}-existing-owner-email-err" class="ui-error" role="alert">{{ $message }}</p> @enderror
            <p class="ui-hint">Cada usuário pode ser proprietário principal de uma empresa (mas pode participar de várias como membro da equipe).</p>
        </div>
    </div>
@endif

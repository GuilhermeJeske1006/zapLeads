<?php

namespace App\Livewire\Platform;

use App\Models\Brand;
use App\Models\Domain;
use App\Models\Empresa;
use App\Services\Operations\AuditLogger;
use App\Services\WhiteLabel\BrandConfig;
use App\Services\WhiteLabel\DomainService;
use InvalidArgumentException;
use Livewire\Component;

/**
 * Superadmin Livewire CRUD for White Label Brands and Custom Domains:
 * create/edit validated brands, link brands to empresas, register domains, verify DNS, provision TLS, and revoke.
 */
class DomainsManager extends Component
{
    // Brand create/edit form
    public ?int $editingBrandId = null;
    public string $brandSlug = '';
    public string $brandNome = '';
    public string $brandCorPrimaria = '#16a34a';
    public string $brandCorFundo = '#030712';
    public string $brandTema = 'dark';
    public string $brandSuporteEmail = '';
    public string $brandSuporteUrl = '';
    public string $brandTermosUrl = '';

    // Assign brand to empresa
    public ?int $assignBrandId = null;
    public ?int $assignEmpresaId = null;

    // Domain form
    public ?int $domainBrandId = null;
    public ?int $domainEmpresaId = null;
    public string $domainHostname = '';
    public string $domainTipo = Domain::TYPE_TENANT_CUSTOM;

    public string $feedback = '';

    public function mount(): void
    {
        $this->authorizeSuperAdmin();
        $firstBrandId = Brand::orderBy('id')->value('id');
        $this->domainBrandId = $firstBrandId;
        $this->assignBrandId = $firstBrandId;
    }

    public function editBrand(int $brandId): void
    {
        $this->authorizeSuperAdmin();
        $brand = Brand::findOrFail($brandId);
        $this->editingBrandId = $brand->id;
        $this->brandSlug = $brand->slug;
        $this->brandNome = $brand->nome;
        $this->brandCorPrimaria = $brand->cor_primaria ?: '#16a34a';
        $this->brandCorFundo = $brand->cor_fundo ?: '#030712';
        $this->brandTema = $brand->tema ?: 'dark';
        $this->brandSuporteEmail = (string) ($brand->suporte_email ?? '');
        $this->brandSuporteUrl = (string) ($brand->suporte_url ?? '');
        $this->brandTermosUrl = (string) ($brand->termos_url ?? '');
    }

    public function cancelBrandEdit(): void
    {
        $this->reset('editingBrandId', 'brandSlug', 'brandNome', 'brandSuporteEmail', 'brandSuporteUrl', 'brandTermosUrl');
        $this->brandCorPrimaria = '#16a34a';
        $this->brandCorFundo = '#030712';
        $this->brandTema = 'dark';
    }

    public function createBrand(): void
    {
        $this->authorizeSuperAdmin();
        $payload = [
            'slug' => $this->brandSlug,
            'nome' => $this->brandNome,
            'cor_primaria' => $this->brandCorPrimaria,
            'cor_fundo' => $this->brandCorFundo,
            'tema' => $this->brandTema,
            'suporte_email' => $this->brandSuporteEmail ?: null,
            'suporte_url' => $this->brandSuporteUrl ?: null,
            'termos_url' => $this->brandTermosUrl ?: null,
        ];

        try {
            if ($this->editingBrandId) {
                $brand = Brand::findOrFail($this->editingBrandId);
                $existing = $brand->only(['slug', 'logo_path', 'favicon_path', 'login_titulo', 'login_subtitulo', 'modulos', 'ativo']);
                $normalized = BrandConfig::normalize(array_merge($existing, $payload, ['slug' => $brand->slug]));
                $brand->update($normalized);
                $action = 'brand.updated';
                $msg = "Marca '{$brand->nome}' atualizada.";
            } else {
                $brand = app(DomainService::class)->createBrand($payload);
                $action = 'brand.created';
                $msg = "Marca '{$brand->nome}' criada.";
            }
        } catch (InvalidArgumentException $e) {
            $this->addError('brandNome', $e->getMessage());

            return;
        }

        app(AuditLogger::class)->record(
            action: $action,
            actor: auth()->user(),
            brand: $brand,
            targetType: 'brand',
            targetId: $brand->id,
            context: ['slug' => $brand->slug],
        );

        $this->cancelBrandEdit();
        $this->domainBrandId = $brand->id;
        $this->assignBrandId = $brand->id;
        $this->feedback = $msg;
    }

    public function assignBrandToEmpresa(): void
    {
        $this->authorizeSuperAdmin();
        if (!$this->assignEmpresaId) {
            return;
        }

        $empresa = Empresa::findOrFail($this->assignEmpresaId);
        $brand = $this->assignBrandId ? Brand::findOrFail($this->assignBrandId) : null;
        $empresa->update(['brand_id' => $brand?->id]);

        app(AuditLogger::class)->record(
            action: 'brand.assigned_to_empresa',
            actor: auth()->user(),
            empresa: $empresa,
            brand: $brand,
            targetType: 'empresa',
            targetId: $empresa->id,
            context: ['brand_id' => $brand?->id],
        );

        $this->feedback = $brand
            ? "Empresa '{$empresa->nome}' vinculada à marca '{$brand->nome}'."
            : "Empresa '{$empresa->nome}' voltou para a marca padrão.";
    }

    public function registerDomain(): void
    {
        $this->authorizeSuperAdmin();
        $this->resetErrorBag();
        $this->feedback = '';
        if (!$this->domainBrandId) {
            $this->addError('domainHostname', 'Selecione uma marca.');

            return;
        }

        $brand = Brand::findOrFail($this->domainBrandId);
        $empresa = $this->domainEmpresaId ? Empresa::findOrFail($this->domainEmpresaId) : null;

        try {
            $domain = app(DomainService::class)->register($brand, $this->domainHostname, $this->domainTipo, $empresa);
        } catch (InvalidArgumentException $e) {
            $this->addError('domainHostname', $e->getMessage());

            return;
        }

        app(AuditLogger::class)->record(
            action: 'domain.registered',
            actor: auth()->user(),
            empresa: $empresa,
            brand: $brand,
            targetType: 'domain',
            targetId: $domain->id,
            context: ['hostname' => $domain->hostname, 'tipo' => $domain->tipo],
        );

        $this->reset('domainHostname');
        $this->feedback = "Domínio '{$domain->hostname}' cadastrado (status: pending).";
    }

    public function verifyDns(int $domainId): void
    {
        $this->authorizeSuperAdmin();
        $this->resetErrorBag();
        $this->feedback = '';
        $domain = Domain::findOrFail($domainId);
        $updated = app(DomainService::class)->verifyDns($domain);
        $this->feedback = "DNS de '{$updated->hostname}': {$updated->status}" . ($updated->last_error ? " ({$updated->last_error})" : '');
    }

    public function provisionTls(int $domainId): void
    {
        $this->authorizeSuperAdmin();
        $this->resetErrorBag();
        $this->feedback = '';
        $domain = Domain::findOrFail($domainId);
        try {
            $updated = app(DomainService::class)->provisionTls($domain);
        } catch (InvalidArgumentException $e) {
            $this->addError("domain.{$domain->id}", $e->getMessage());

            return;
        }
        $this->feedback = "TLS de '{$updated->hostname}': {$updated->tls_status} (status domínio: {$updated->status}).";
    }

    public function disableDomain(int $domainId): void
    {
        $this->authorizeSuperAdmin();
        $this->resetErrorBag();
        $this->feedback = '';
        $domain = Domain::findOrFail($domainId);
        app(DomainService::class)->disable($domain, 'Desativado pelo superadmin');

        app(AuditLogger::class)->record(
            action: 'domain.disabled',
            actor: auth()->user(),
            brand: $domain->brand,
            targetType: 'domain',
            targetId: $domain->id,
            context: ['hostname' => $domain->hostname],
        );

        $this->feedback = "Domínio '{$domain->hostname}' desativado e token rotacionado.";
    }

    /** A brand still serving empresas or live domains is kept: move the empresas and disable the domains first. */
    public function deleteBrand(int $brandId): void
    {
        $this->authorizeSuperAdmin();
        $this->resetErrorBag();
        $this->feedback = '';
        $brand = Brand::withCount('empresas')->findOrFail($brandId);

        if ($brand->empresas_count > 0) {
            $this->addError("brand.{$brand->id}", "A marca '{$brand->nome}' ainda tem {$brand->empresas_count} empresa(s). Vincule-as a outra marca antes de excluir.");

            return;
        }
        if ($brand->domains()->where('status', '!=', Domain::STATUS_DISABLED)->exists()) {
            $this->addError("brand.{$brand->id}", "Desative os domínios da marca '{$brand->nome}' antes de excluí-la.");

            return;
        }

        app(AuditLogger::class)->record(
            action: 'brand.deleted',
            actor: auth()->user(),
            targetType: 'brand',
            targetId: $brand->id,
            context: ['slug' => $brand->slug, 'nome' => $brand->nome],
        );
        $nome = $brand->nome;
        $brand->delete();

        if ($this->editingBrandId === $brandId) {
            $this->cancelBrandEdit();
        }
        $firstBrandId = Brand::orderBy('id')->value('id');
        if ($this->domainBrandId === $brandId) {
            $this->domainBrandId = $firstBrandId;
        }
        if ($this->assignBrandId === $brandId) {
            $this->assignBrandId = $firstBrandId;
        }
        $this->feedback = "Marca '{$nome}' excluída.";
    }

    /** Only a disabled domain is deleted: disabling revokes TLS and rotates the DNS token first. */
    public function deleteDomain(int $domainId): void
    {
        $this->authorizeSuperAdmin();
        $this->resetErrorBag();
        $this->feedback = '';
        $domain = Domain::findOrFail($domainId);

        if ($domain->status !== Domain::STATUS_DISABLED) {
            $this->addError("domain.{$domain->id}", 'Desative o domínio antes de excluí-lo.');

            return;
        }

        app(AuditLogger::class)->record(
            action: 'domain.deleted',
            actor: auth()->user(),
            brand: $domain->brand,
            targetType: 'domain',
            targetId: $domain->id,
            context: ['hostname' => $domain->hostname],
        );
        $hostname = $domain->hostname;
        $domain->delete();
        $this->feedback = "Domínio '{$hostname}' excluído.";
    }

    private function authorizeSuperAdmin(): void
    {
        abort_unless(auth()->user()?->isMasterAdmin(), 403);
    }

    public function render()
    {
        $this->authorizeSuperAdmin();

        return view('livewire.platform.domains-manager', [
            'brands' => Brand::withCount(['empresas', 'domains'])->orderBy('nome')->get(),
            'domains' => Domain::with(['brand:id,nome,ativo', 'empresa:id,nome'])->orderByDesc('id')->get(),
            'empresas' => Empresa::orderBy('nome')->get(['id', 'nome']),
        ]);
    }
}

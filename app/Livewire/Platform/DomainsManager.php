<?php

namespace App\Livewire\Platform;

use App\Models\Brand;
use App\Models\Domain;
use App\Models\Empresa;
use App\Services\Operations\AuditLogger;
use App\Services\WhiteLabel\DomainService;
use InvalidArgumentException;
use Livewire\Component;

/**
 * Superadmin Livewire CRUD for White Label Brands and Custom Domains:
 * create validated brands, register domains, verify DNS TXT/CNAME, provision TLS, and revoke.
 */
class DomainsManager extends Component
{
    // Brand form
    public string $brandSlug = '';
    public string $brandNome = '';
    public string $brandCorPrimaria = '#16a34a';
    public string $brandCorFundo = '#030712';
    public string $brandTema = 'dark';
    public string $brandSuporteEmail = '';

    // Domain form
    public ?int $domainBrandId = null;
    public ?int $domainEmpresaId = null;
    public string $domainHostname = '';
    public string $domainTipo = Domain::TYPE_TENANT_CUSTOM;

    public string $feedback = '';

    public function mount(): void
    {
        $this->authorizeSuperAdmin();
        $this->domainBrandId = Brand::orderBy('id')->value('id');
    }

    public function createBrand(): void
    {
        $this->authorizeSuperAdmin();
        try {
            $brand = app(DomainService::class)->createBrand([
                'slug' => $this->brandSlug,
                'nome' => $this->brandNome,
                'cor_primaria' => $this->brandCorPrimaria,
                'cor_fundo' => $this->brandCorFundo,
                'tema' => $this->brandTema,
                'suporte_email' => $this->brandSuporteEmail ?: null,
            ]);
        } catch (InvalidArgumentException $e) {
            $this->addError('brandNome', $e->getMessage());

            return;
        }

        app(AuditLogger::class)->record(
            action: 'brand.created',
            actor: auth()->user(),
            brand: $brand,
            targetType: 'brand',
            targetId: $brand->id,
            context: ['slug' => $brand->slug],
        );

        $this->reset('brandSlug', 'brandNome', 'brandSuporteEmail');
        $this->domainBrandId = $brand->id;
        $this->feedback = "Marca '{$brand->nome}' criada.";
    }

    public function registerDomain(): void
    {
        $this->authorizeSuperAdmin();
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
        $domain = Domain::findOrFail($domainId);
        $updated = app(DomainService::class)->verifyDns($domain);
        $this->feedback = "DNS de '{$updated->hostname}': {$updated->status}" . ($updated->last_error ? " ({$updated->last_error})" : '');
    }

    public function provisionTls(int $domainId): void
    {
        $this->authorizeSuperAdmin();
        $domain = Domain::findOrFail($domainId);
        try {
            $updated = app(DomainService::class)->provisionTls($domain);
        } catch (InvalidArgumentException $e) {
            $this->addError('domainHostname', $e->getMessage());

            return;
        }
        $this->feedback = "TLS de '{$updated->hostname}': {$updated->tls_status} (status domínio: {$updated->status}).";
    }

    public function disableDomain(int $domainId): void
    {
        $this->authorizeSuperAdmin();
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

    private function authorizeSuperAdmin(): void
    {
        abort_unless(auth()->user()?->isMasterAdmin(), 403);
    }

    public function render()
    {
        $this->authorizeSuperAdmin();

        return view('livewire.platform.domains-manager', [
            'brands' => Brand::withCount(['empresas', 'domains'])->orderBy('nome')->get(),
            'domains' => Domain::with(['brand:id,nome', 'empresa:id,nome'])->orderByDesc('id')->get(),
            'empresas' => Empresa::orderBy('nome')->get(['id', 'nome']),
        ]);
    }
}

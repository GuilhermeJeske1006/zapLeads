<?php

namespace App\Console\Commands;

use App\Models\Brand;
use App\Models\Domain;
use App\Models\Empresa;
use App\Services\WhiteLabel\DomainService;
use Illuminate\Console\Command;
use InvalidArgumentException;

/** Operator tool for white-label brands and custom domain verification/TLS lifecycle. */
class ManageDomains extends Command
{
    protected $signature = 'domains:manage
                            {acao : listar | criar-marca | registrar | verificar-dns | provisionar-tls | atualizar | desativar}
                            {--slug= : Slug da marca (criar-marca ou registrar)}
                            {--nome= : Nome da marca (criar-marca)}
                            {--cor= : Cor primária #RRGGBB (criar-marca)}
                            {--modulos= : Lista de módulos separados por vírgula}
                            {--host= : Hostname normalizado}
                            {--tipo=tenant_custom : admin | product | tenant_subdomain | tenant_custom | partner}
                            {--empresa= : ID da empresa (opcional)}';

    protected $description = 'Gerencia marcas white label, verificação DNS e provisionamento TLS de domínios.';

    public function handle(DomainService $service): int
    {
        try {
            return match ((string) $this->argument('acao')) {
                'listar' => $this->listDomains(),
                'criar-marca' => $this->createBrand($service),
                'registrar' => $this->register($service),
                'verificar-dns' => $this->verifyDns($service),
                'provisionar-tls' => $this->provisionTls($service),
                'atualizar' => $this->refresh($service),
                'desativar' => $this->disable($service),
                default => $this->failWith('Ação desconhecida.'),
            };
        } catch (InvalidArgumentException $e) {
            return $this->failWith($e->getMessage());
        }
    }

    private function listDomains(): int
    {
        $rows = Domain::with('brand')->orderBy('hostname')->get()->map(fn (Domain $d) => [
            $d->hostname,
            $d->tipo,
            $d->brand?->slug ?? '-',
            $d->empresa_id ?? '-',
            $d->status,
            $d->tls_status,
            $d->last_error ?? '-',
        ])->all();

        $this->table(['hostname', 'tipo', 'marca', 'empresa_id', 'status', 'tls', 'erro'], $rows);

        return self::SUCCESS;
    }

    private function createBrand(DomainService $service): int
    {
        $brand = $service->createBrand(array_filter([
            'slug' => (string) $this->option('slug'),
            'nome' => (string) $this->option('nome'),
            'cor_primaria' => $this->option('cor') ?: '#16a34a',
            'modulos' => $this->parseModules(),
        ], static fn ($v) => $v !== null));

        $this->info("Marca #{$brand->id} ({$brand->slug}) criada.");

        return self::SUCCESS;
    }

    private function register(DomainService $service): int
    {
        $brand = Brand::where('slug', (string) $this->option('slug'))->first();
        if (!$brand) {
            return $this->failWith('Marca não encontrada para --slug.');
        }

        $empresa = $this->option('empresa') ? Empresa::find((int) $this->option('empresa')) : null;
        if ($this->option('empresa') && !$empresa) {
            return $this->failWith('Empresa não encontrada para --empresa.');
        }

        $domain = $service->register(
            $brand,
            (string) $this->option('host'),
            (string) $this->option('tipo'),
            $empresa,
            $this->parseModules(),
        );

        $dns = $domain->dnsInstructions();
        $this->info("Domínio {$domain->hostname} registrado (status: {$domain->status}).");
        $this->line("TXT:   {$dns['txt']['host']} -> {$dns['txt']['value']}");
        if ($dns['cname']) {
            $this->line("CNAME: {$dns['cname']['host']} -> {$dns['cname']['target']}");
        }

        return self::SUCCESS;
    }

    private function verifyDns(DomainService $service): int
    {
        $domain = $this->findDomain();
        $domain = $service->verifyDns($domain);
        $this->info("DNS {$domain->hostname}: status={$domain->status}" . ($domain->last_error ? " ({$domain->last_error})" : ''));

        return self::SUCCESS;
    }

    private function provisionTls(DomainService $service): int
    {
        $domain = $this->findDomain();
        $domain = $service->provisionTls($domain);
        $this->info("TLS {$domain->hostname}: status={$domain->status}, tls={$domain->tls_status}" . ($domain->last_error ? " ({$domain->last_error})" : ''));

        return self::SUCCESS;
    }

    private function refresh(DomainService $service): int
    {
        $domain = $this->findDomain();
        $domain = $service->refreshStatus($domain);
        $this->info("Status {$domain->hostname}: status={$domain->status}, tls={$domain->tls_status}");

        return self::SUCCESS;
    }

    private function disable(DomainService $service): int
    {
        $domain = $this->findDomain();
        $domain = $service->disable($domain, 'Desativado pelo operador.');
        $this->info("Domínio {$domain->hostname} desativado e token rotacionado.");

        return self::SUCCESS;
    }

    private function findDomain(): Domain
    {
        $host = Domain::normalizeHostname((string) $this->option('host'));
        $domain = Domain::where('hostname', $host)->first();
        if (!$domain) {
            throw new InvalidArgumentException("Domínio não encontrado: {$host}");
        }

        return $domain;
    }

    /** @return list<string>|null */
    private function parseModules(): ?array
    {
        $raw = $this->option('modulos');
        if ($raw === null || trim((string) $raw) === '') {
            return null;
        }

        return array_values(array_filter(array_map('trim', explode(',', (string) $raw))));
    }

    private function failWith(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}

<?php

namespace App\Console\Commands;

use App\Models\Empresa;
use App\Models\EmpresaUser;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Idempotent, batched backfill from the legacy 1:1 empresas.user_id ownership into empresa_users.
 * Ambiguous or orphaned records (missing user_id or missing User row) are reported and left untouched
 * for manual review — never merged into a default tenant.
 */
class BackfillTenantMemberships extends Command
{
    protected $signature = 'tenancy:backfill-memberships
                            {--dry-run : Mostra o que seria criado sem gravar no banco}
                            {--chunk=200 : Quantidade de empresas por lote}';

    protected $description = 'Popula empresa_users a partir de empresas.user_id de forma idempotente, em lotes.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $chunk = max(1, (int) $this->option('chunk'));

        $scanned = 0;
        $created = 0;
        $existing = 0;
        $blocked = 0;

        Empresa::query()->orderBy('id')->chunkById($chunk, function ($empresas) use ($dryRun, &$scanned, &$created, &$existing, &$blocked) {
            $userIds = $empresas->pluck('user_id')->filter()->unique()->all();
            $validUsers = User::whereIn('id', $userIds)->pluck('id')->flip();

            foreach ($empresas as $empresa) {
                $scanned++;

                if (!$empresa->user_id || !$validUsers->has($empresa->user_id)) {
                    $blocked++;
                    $this->warn("Bloqueada para revisão: empresa #{$empresa->id} sem user_id válido.");

                    continue;
                }

                $exists = EmpresaUser::where('empresa_id', $empresa->id)
                    ->where('user_id', $empresa->user_id)
                    ->exists();

                if ($exists) {
                    $existing++;

                    continue;
                }

                if (!$dryRun) {
                    EmpresaUser::firstOrCreate(
                        ['empresa_id' => $empresa->id, 'user_id' => $empresa->user_id],
                        ['role' => EmpresaUser::ROLE_OWNER],
                    );
                }

                $created++;
            }
        });

        $prefix = $dryRun ? '[dry-run] ' : '';
        $this->info("{$prefix}Empresas: {$scanned} | Criados: {$created} | Já existentes: {$existing} | Bloqueados: {$blocked}");

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Models\HandoffCase;
use App\Models\Lead;
use App\Models\LeadContact;
use App\Models\LeadSocio;
use App\Services\Receita\RegistryName;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;

/**
 * A MEI's registry name carries the owner's CPF. New data is cleaned on the way in (RegistryName);
 * this removes what was saved before. It cannot be undone: try --dry-run first.
 */
class RemoveStoredCpfs extends Command
{
    protected $signature = 'leads:remove-cpf {--dry-run : only count what would change}';

    protected $description = 'Remove CPF numbers saved in lead names, registry data and contact evidence';

    /** Keys of the JSON columns that hold registry names or evidence; other values (phones) are left alone. */
    private const JSON_KEYS = ['nome', 'razao_social', 'nome_fantasia', 'evidencia', 'decisor'];

    public function handle(): int
    {
        $counts = [
            'leads'    => $this->clean(Lead::query(), ['nome', 'razao_social', 'decisor_nome'], ['cnpj_candidatos', 'dossie']),
            'contacts' => $this->clean(LeadContact::query(), ['evidencia'], []),
            'partners' => $this->clean(LeadSocio::query(), ['nome'], []),
            'cases'    => $this->clean(HandoffCase::query(), ['resumo'], ['detalhes']),
        ];

        $this->info(($this->option('dry-run') ? 'Would remove CPF numbers from: ' : 'CPF numbers removed from: ')
            . collect($counts)->map(fn (int $n, string $what) => "{$n} {$what}")->implode(', ') . '.');

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $columns
     * @param  list<string>  $json
     */
    private function clean(\Illuminate\Database\Eloquent\Builder $query, array $columns, array $json): int
    {
        $changed = 0;
        $query->lazyById(500)->each(function (Model $model) use ($columns, $json, &$changed) {
            $values = [];
            foreach ($columns as $column) {
                $value = $model->getAttribute($column);
                if (is_string($value) && ($clean = RegistryName::withoutCpf($value)) !== $value) {
                    $values[$column] = trim($clean);
                }
            }
            foreach ($json as $column) {
                $value = $model->getAttribute($column);
                if (is_array($value) && ($clean = $this->cleanArray($value)) !== $value) {
                    $values[$column] = $clean;
                }
            }
            if ($values === []) {
                return;
            }
            $changed++;
            if (!$this->option('dry-run')) {
                $model->forceFill($values)->saveQuietly();
            }
        });

        return $changed;
    }

    private function cleanArray(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->cleanArray($value);
            } elseif (is_string($value) && in_array($key, self::JSON_KEYS, true)) {
                $data[$key] = RegistryName::withoutCpf($value);
            }
        }

        return $data;
    }
}

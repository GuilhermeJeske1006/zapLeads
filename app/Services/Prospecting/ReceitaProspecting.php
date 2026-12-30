<?php

namespace App\Services\Prospecting;

use App\Models\ProspectingSearch;
use App\Services\Receita\ReceitaImporter;
use App\Services\Receita\RegistryName;
use App\Support\NomeNormalizer;
use App\Support\Phone;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use RuntimeException;

/** Discovers businesses directly in the imported registry, without buying map searches. */
class ReceitaProspecting
{
    public function __construct(private readonly ReceitaImporter $importer) {}

    public function coverage(): array
    {
        try {
            $current = $this->importer->current();

            return ['available' => $current !== null, 'month' => $current?->mes,
                'states' => $current ? explode(',', $current->ufs) : []];
        } catch (\Throwable) {
            return ['available' => false, 'month' => null, 'states' => []];
        }
    }

    /** Explicit CNAEs avoid silently interpreting a commercial description as a registry activity. */
    public function discover(ProspectingSearch $search, int $limit): Collection
    {
        if (($search->empresa->country ?: 'BR') !== 'BR') {
            throw new RuntimeException('prospecting.receita_brazil_only');
        }

        $filters = Validator::make($search->filtros ?? [], [
            'uf' => ['required', 'regex:/^[A-Z]{2}$/'],
            'municipio' => 'required|string|min:2|max:100',
            'cnaes' => 'required|array|min:1|max:20',
            'cnaes.*' => ['required', 'regex:/^\d{7}$/'],
            'portes' => 'sometimes|array|max:4',
            'portes.*' => 'in:MEI,ME,EPP,DEMAIS',
            'abertura_desde' => 'nullable|date_format:Y-m-d',
            'abertura_ate' => 'nullable|date_format:Y-m-d'.(! empty($search->filtros['abertura_desde']) ? '|after_or_equal:abertura_desde' : ''),
        ])->validate();

        $coverage = $this->coverage();
        if (! $coverage['available'] || ! in_array($filters['uf'], $coverage['states'], true)) {
            throw new RuntimeException($coverage['available'] ? 'prospecting.receita_no_coverage' : 'prospecting.receita_unavailable');
        }

        $query = DB::connection('receita')->table('atual.estabelecimentos as e')
            ->join('atual.empresas as em', 'em.cnpj_basico', '=', 'e.cnpj_basico')
            ->leftJoin('atual.simples as s', 's.cnpj_basico', '=', 'e.cnpj_basico')
            ->where('e.uf', $filters['uf'])
            ->where('e.municipio', NomeNormalizer::lugar($filters['municipio']))
            ->whereIn('e.cnae', $filters['cnaes'])
            ->when($filters['abertura_desde'] ?? null, fn ($q, $date) => $q->where('e.data_inicio', '>=', $date))
            ->when($filters['abertura_ate'] ?? null, fn ($q, $date) => $q->where('e.data_inicio', '<=', $date));

        if ($portes = $filters['portes'] ?? []) {
            $query->where(function ($q) use ($portes) {
                if (in_array('MEI', $portes, true)) {
                    $q->orWhere('s.opcao_mei', true);
                }
                $codes = array_keys(array_filter(['01' => 'ME', '03' => 'EPP', '05' => 'DEMAIS'], fn ($p) => in_array($p, $portes, true)));
                if ($codes) {
                    $q->orWhere(fn ($other) => $other->whereIn('em.porte', $codes)
                        ->where(fn ($notMei) => $notMei->whereNull('s.opcao_mei')->orWhere('s.opcao_mei', false)));
                }
            });
        }

        // The copy stores places folded ("sao jose"): the lead shows the city as the user wrote it.
        $cidade = self::placeName($filters['municipio']);
        $leads = collect();
        // Keyset batches bound memory and check duplicates in the application's own database.
        $after = '';
        $limit = max(1, min(60, $limit));
        for ($page = 0; $page < 25 && $leads->count() < $limit; $page++) {
            $rows = (clone $query)->where('e.cnpj', '>', $after)->orderBy('e.cnpj')->limit(100)
                ->get(['e.*', 'em.razao_social', 'em.porte', 's.opcao_mei']);
            if ($rows->isEmpty()) {
                break;
            }
            $known = $search->empresa->leads()->whereIn('cnpj', $rows->pluck('cnpj'))->get()->keyBy('cnpj');
            foreach ($rows as $row) {
                $after = $row->cnpj;
                if (isset($known[$row->cnpj]) && ! empty($search->filtros['apenas_novos'])) {
                    continue;
                }
                $lead = DB::transaction(function () use ($search, $row, $coverage, $cidade) {
                    // Serialize discovery with other searches of this tenant, including job retries.
                    $search->empresa()->lockForUpdate()->firstOrFail();
                    $phone = $row->telefone1 ?: $row->telefone2 ?: '';
                    $lead = $search->empresa->leads()->where('cnpj', $row->cnpj)->first();
                    // A number the empresa already has is that lead (customer, discarded, in conversation).
                    if (! $lead && ($e164 = Phone::canonical($phone, 'BR'))) {
                        $lead = $search->empresa->leads()->where('telefone_e164', $e164)
                            ->whereIn('source', ['internet', 'manual'])->orderBy('id')->first();
                    }
                    if ($lead) {
                        if (! empty($search->filtros['apenas_novos'])) {
                            return null;
                        }
                        $lead->update(['prospecting_search_id' => $search->id]);

                        return $lead;
                    }

                    return $search->empresa->leads()->create([
                        'prospecting_search_id' => $search->id,
                        'source' => 'internet', 'external_source' => 'receita', 'external_id' => $row->cnpj,
                        'nome' => RegistryName::clean($row->nome_fantasia) ?: RegistryName::clean($row->razao_social) ?: $row->cnpj,
                        'telefone' => $phone,
                        'cidade' => $cidade,
                        'endereco' => collect([$row->logradouro, $row->numero, $row->bairro,
                            $cidade.' - '.$row->uf, $row->cep, 'Brasil'])->filter()->join(', '),
                        'porte' => $row->opcao_mei ? 'MEI' : (['01' => 'ME', '03' => 'EPP', '05' => 'DEMAIS'][$row->porte] ?? null),
                        'is_mei' => (bool) $row->opcao_mei,
                        'cnpj' => $row->cnpj, 'cnpj_match_status' => 'encontrado',
                        'cnpj_match_metodo' => 'receita', 'cnpj_match_score' => 100,
                        'dossie' => ['cnae' => $row->cnae, 'origem_cadastro' => [
                            'fonte' => 'receita', 'mes' => $coverage['month'], 'consultado_em' => now()->toIso8601String(),
                        ]],
                    ]);
                });
                if (! $lead) {
                    continue;
                }
                $leads->put($lead->id, $lead);
                if ($leads->count() >= $limit) {
                    break;
                }
            }
        }

        return $leads->values();
    }

    /** "SÃO JOSÉ DOS CAMPOS" → "São José dos Campos" */
    private static function placeName(string $name): string
    {
        $words = explode(' ', Str::title(mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)))));

        foreach ($words as $i => $word) {
            if ($i > 0 && in_array(mb_strtolower($word), ['da', 'das', 'de', 'do', 'dos', 'e'], true)) {
                $words[$i] = mb_strtolower($word);
            }
        }

        return implode(' ', $words);
    }
}

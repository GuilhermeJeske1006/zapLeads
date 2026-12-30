<?php

namespace App\Services\Enrichment;

use App\Models\Lead;
use App\Services\Enrichment\Cnpj\CnpjLookup;
use App\Services\Receita\ReceitaImporter;
use App\Services\Receita\RegistryName;
use App\Support\Cnpj;
use App\Support\Endereco;
use App\Support\NomeNormalizer;
use App\Support\Trigram;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Finds a lead's CNPJ in our copy of the registry (receita:import). There is no free search by
 * name, so it is done here, in this order:
 *   1. telefone: the lead's phone is the one registered (unless several companies share it);
 *   2. site: the CNPJ printed on the lead's site, confirmed in the copy or, outside it, BrasilAPI;
 *   3. nome: name and address against the companies of the lead's city, accepted only with a
 *      clear winner; otherwise the candidates are kept for the user to choose.
 */
class CnpjMatcher
{
    /** Name candidates kept per lead, out of a short list ranked by the cheap similarity. */
    private const CANDIDATES = 5;

    private const SHORT_LIST = 15;

    /**
     * Weights of the name and address score (0-100). The same street number is the strongest
     * address evidence (the same door); a CEP often covers a whole street, or a small town.
     */
    private const PESO_NOME = 60;

    private const PESO_CEP = 10;

    private const PESO_RUA = 10;

    private const PESO_NUMERO = 15;

    private const PESO_TELEFONE = 20;

    /**
     * Candidates shown for a manual choice: a good score, or the same street or door with a
     * weaker name. Generic words ("salão de beleza", "auto mecânica") alone bring unrelated
     * companies to 40-50.
     */
    private const MIN_CANDIDATO = 55;

    private const MIN_CANDIDATO_COM_ENDERECO = 45;

    /**
     * City first, then the name: the cost stays bounded by the size of the city whatever the name
     * (searching a short name through the trigram indexes scans the whole state). Fine up to ≈ 200k
     * establishments per city; a capital like São Paulo would need razao_busca copied onto
     * estabelecimentos.
     */
    private const COLUMNS = 'e.cnpj, e.cnpj_basico, e.nome_fantasia, em.razao_social, e.logradouro, e.numero, e.bairro, e.cep, e.municipio, e.uf, '
        .'greatest(similarity(e.nome_busca, :nome1), similarity(coalesce(em.razao_busca, \'\'), :nome2)) as sim_nome';

    /** @var list<string>|null */
    private ?array $covered = null;

    public bool $unavailable = false;

    public function __construct(
        private readonly CnpjLookup $lookup,
        private readonly ReceitaImporter $importer,
    ) {}

    /** @param list<string> $phones E.164 numbers found for the lead besides its own phone */
    public function match(Lead $lead, array $phones = []): CnpjMatchResult
    {
        $endereco = Endereco::forLead($lead->endereco, $lead->cidade);
        $municipio = NomeNormalizer::lugar($endereco->municipio) ?: null;
        $nome = self::leadName((string) $lead->nome, $municipio, $endereco->uf);
        $inCopy = $this->covers($endereco->uf);

        /** @var array<string, array{row: object, telefone: bool}> $pool */
        $pool = [];

        // 1. Phone
        if ($inCopy) {
            $hits = $this->local(fn () => $this->byPhone(array_filter([$lead->telefone_e164, ...$phones]), $endereco->uf, $nome), collect());
            if ($found = self::phoneWinner($hits, $municipio, $endereco)) {
                return CnpjMatchResult::found($found->cnpj, 'telefone', 100);
            }
            foreach ($hits as $hit) {
                $pool[$hit->cnpj] = ['row' => $hit, 'telefone' => true];
            }
        }

        // 2. CNPJ on the lead's site
        if ($site = Cnpj::normalize($lead->cnpj_site)) {
            if ($found = $this->bySite($site, $endereco->uf, $municipio, $nome)) {
                return $found;
            }
        }

        // 3. Name and address
        if ($this->covers($endereco->uf) && $municipio !== null && $endereco->uf !== null && $nome !== '') {
            $rows = $this->local(function () use ($endereco, $municipio, $nome) {
                $city = $this->resolveCity($endereco->uf, $municipio);

                return $city !== null ? $this->byName($nome, $endereco->uf, $city) : [];
            }, []);
            foreach ($rows as $row) {
                $pool[$row->cnpj] ??= ['row' => $row, 'telefone' => false];
            }
        }

        $candidatos = collect($pool)
            ->map(fn (array $c) => self::candidate($c['row'], $endereco, $c['telefone']))
            ->sortByDesc('pontos')
            ->values();

        return $this->decide($candidatos, $municipio);
    }

    /**
     * A clear winner is accepted; close ones are left for the user. Branches of the winner's own
     * company don't make it unclear (same partners and size): it is measured against the best
     * candidate of another company.
     */
    private function decide(Collection $candidatos, ?string $municipio): CnpjMatchResult
    {
        $best = $candidatos->first();
        if ($best === null) {
            return CnpjMatchResult::notFound();
        }

        $rival = $candidatos->first(fn (array $c) => substr($c['cnpj'], 0, 8) !== substr($best['cnpj'], 0, 8));
        $min = (int) config('services.receita.match_min', 70);
        $gap = (int) config('services.receita.match_gap', 15);

        if (($municipio === null || $best['municipio'] === $municipio) && $best['score'] >= $min && ($rival === null || $gap <= $best['pontos'] - $rival['pontos'])) {
            return CnpjMatchResult::found($best['cnpj'], $best['telefone'] ? 'telefone' : 'nome', $best['score']);
        }

        $worth = $candidatos->filter(fn (array $c) => $c['score'] >= self::MIN_CANDIDATO
            || ($c['score'] >= self::MIN_CANDIDATO_COM_ENDERECO && array_intersect($c['evidencias'], ['rua', 'numero', 'telefone']) !== []))
            ->take(self::CANDIDATES)
            ->map(fn (array $c) => Arr::except($c, ['pontos', 'telefone']))
            ->values()->all();

        return $worth === [] ? CnpjMatchResult::notFound() : CnpjMatchResult::ambiguous($worth);
    }

    /**
     * Establishments registered with one of the lead's phones. Old registrations keep mobiles
     * without the ninth digit ("47 9691-8841"), so both forms are searched.
     */
    private function byPhone(array $phones, ?string $uf, string $nome): Collection
    {
        $forms = self::phoneForms($phones);
        if ($forms === []) {
            return collect();
        }

        $named = [];
        foreach (array_values($forms) as $i => $form) {
            $named["tel{$i}"] = $form;
        }
        $in = ':'.implode(', :', array_keys($named));

        $sql = 'select '.self::COLUMNS.' from atual.estabelecimentos e left join atual.empresas em on em.cnpj_basico = e.cnpj_basico'
            ." where (e.telefone1 in ({$in}) or e.telefone2 in ({$in}))".($uf !== null ? ' and e.uf = :uf' : '').' limit 20';

        return collect($this->select($sql, ['nome1' => $nome, 'nome2' => $nome, 'uf' => $uf, ...$named]))->unique('cnpj')->values();
    }

    /**
     * One company with the phone: it, unless it is registered in another city under another name
     * (an accountant's phone). Several (an accountant, or professionals renting chairs at a salon
     * under the salon's phone): only the one whose name clearly matches.
     */
    private static function phoneWinner(Collection $hits, ?string $municipio, Endereco $endereco): ?object
    {
        if ($hits->count() === 1) {
            $hit = $hits->first();

            // A unique registry phone can still be an accountant's. City alone is not identity evidence.
            $evidence = self::candidate($hit, $endereco, true)['evidencias'];
            $sameDoor = count(array_intersect($evidence, ['rua', 'numero'])) === 2;
            $compatibleCity = $municipio === null || $hit->municipio === $municipio;

            return $compatibleCity && ($hit->sim_nome >= 0.5 || $sameDoor) ? $hit : null;
        }

        $ranked = $hits->filter(fn ($hit) => $municipio === null || $hit->municipio === $municipio)->sortByDesc('sim_nome')->values();
        if ($ranked->isNotEmpty() && $ranked[0]->sim_nome >= 0.5 && $ranked[0]->sim_nome - ($ranked[1]->sim_nome ?? 0) >= 0.2) {
            return $ranked[0];
        }

        return null;
    }

    /**
     * The site's CNPJ, if it is an establishment in the lead's city: that one, or another branch of
     * the same company there. Not in our copy (another state, or closed): the public API decides,
     * so CnpjStep can still discard a closed company.
     */
    private function bySite(string $cnpj, ?string $uf, ?string $municipio, string $nome): ?CnpjMatchResult
    {
        $local = $this->covers(null) ? $this->local(fn () => $this->rowsWhere('e.cnpj = :cnpj', ['cnpj' => $cnpj], $nome)->first(), null) : null;

        if ($local !== null) {
            if ($municipio === null || $local->municipio === $municipio) {
                return CnpjMatchResult::found($cnpj, 'site', 100);
            }

            $branch = $this->local(fn () => $this->rowsWhere('e.cnpj_basico = :basico and e.uf = :uf and e.municipio = :municipio',
                ['basico' => $local->cnpj_basico, 'uf' => $uf ?? $local->uf, 'municipio' => $municipio], $nome)->first(), null);

            return $branch !== null ? CnpjMatchResult::found($branch->cnpj, 'site', 90) : null;
        }

        $data = $this->lookup->find($cnpj);
        if ($data === null) {
            return null;
        }

        $sameCity = $municipio === null || $data['municipio'] === null || NomeNormalizer::lugar($data['municipio']) === $municipio;

        return $sameCity ? CnpjMatchResult::found($cnpj, 'site', 100) : null;
    }

    /**
     * The best name matches among the companies of the city. The plain similarity picks a short
     * list over the whole city; word similarity, dearer, then ranks only that list: it scores a
     * name contained in the other ("Dragons Land" in "Centro de Treinamento Dragons Land") as
     * equal. The registry name inside the lead's name only counts with two words or more
     * ("ACADEMIA" is inside many names).
     *
     * @return list<object>
     */
    private function byName(string $nome, string $uf, string $municipio): array
    {
        $sql = 'select c.*, greatest(c.sim, word_similarity(:n4, c.nome_busca), word_similarity(:n5, c.razao_busca),'
            .' case when c.nome_busca like \'% %\' and length(c.nome_busca) >= 8 then word_similarity(c.nome_busca, :n6) else 0 end,'
            .' case when c.razao_busca like \'% %\' and length(c.razao_busca) >= 8 then word_similarity(c.razao_busca, :n7) else 0 end) as sim_nome'
            .' from (select e.cnpj, e.cnpj_basico, e.nome_fantasia, e.nome_busca, em.razao_social, em.razao_busca,'
            .' e.logradouro, e.numero, e.bairro, e.cep, e.municipio, e.uf,'
            .' greatest(similarity(e.nome_busca, :n1), similarity(em.razao_busca, :n2)) as sim'
            .' from atual.estabelecimentos e'
            .' join lateral (select x.razao_social, coalesce(x.razao_busca, \'\') as razao_busca from atual.empresas x where x.cnpj_basico = e.cnpj_basico) em on true'
            .' where e.uf = :uf and e.municipio = :municipio and greatest(similarity(e.nome_busca, :n3), similarity(em.razao_busca, :n8)) > 0.2'
            .' order by sim desc limit '.self::SHORT_LIST.') c'
            .' order by sim_nome desc limit '.self::CANDIDATES;

        $names = array_fill_keys(['n1', 'n2', 'n3', 'n4', 'n5', 'n6', 'n7', 'n8'], $nome);

        return $this->select($sql, [...$names, 'uf' => $uf, 'municipio' => $municipio]);
    }

    private function rowsWhere(string $where, array $bindings, string $nome): Collection
    {
        $sql = 'select '.self::COLUMNS.' from atual.estabelecimentos e left join atual.empresas em on em.cnpj_basico = e.cnpj_basico where '.$where.' limit 1';

        return collect($this->select($sql, ['nome1' => $nome, 'nome2' => $nome, ...$bindings]));
    }

    /**
     * The registry's spelling of the lead's city: the same normalized name, or the closest one in
     * the state (Google and the registry disagree on a few names). Null when nothing is close.
     */
    private function resolveCity(string $uf, string $municipio): ?string
    {
        if ($this->db()->table('atual.estabelecimentos')->where('uf', $uf)->where('municipio', $municipio)->exists()) {
            return $municipio;
        }

        $mes = $this->importer->current()?->mes ?? 'none';
        $cities = Cache::remember("receita:municipios:{$mes}:{$uf}", now()->addDay(), fn () => $this->db()
            ->table('atual.estabelecimentos')->where('uf', $uf)->distinct()->pluck('municipio')->all());

        $best = collect($cities)->map(fn (string $city) => [$city, Trigram::similarity($city, $municipio)])->sortByDesc(1)->first();

        return $best !== null && $best[1] >= 0.6 ? $best[0] : null;
    }

    /**
     * Whether the copy holds $uf (any state when null). An unreachable copy holds nothing: the site
     * strategy still works through the public API.
     */
    private function covers(?string $uf): bool
    {
        if ($this->covered === null) {
            try {
                $this->covered = explode(',', (string) $this->importer->current()?->ufs);
            } catch (\Throwable $e) {
                $this->unavailable = true;
                Log::warning('Receita copy unavailable for CNPJ matching', ['error' => $e->getMessage()]);
                $this->covered = [];
            }
            $this->covered = array_values(array_filter($this->covered));
        }

        return $uf === null ? $this->covered !== [] : in_array($uf, $this->covered, true);
    }

    /**
     * A query on the copy; when it fails (database down, a load half-dropped) the copy counts as
     * absent for the rest of this match, which still tries the site's CNPJ through the public API.
     */
    private function local(\Closure $query, mixed $default): mixed
    {
        try {
            return $query();
        } catch (QueryException $e) {
            $this->unavailable = true;
            Log::warning('Receita copy query failed during CNPJ matching', ['error' => $e->getMessage()]);
            $this->covered = [];

            return $default;
        }
    }

    /**
     * @return array{cnpj: string, nome_fantasia: ?string, razao_social: ?string, endereco: ?string, municipio: ?string, uf: ?string, score: int, evidencias: list<string>}
     */
    private static function candidate(object $row, Endereco $lead, bool $telefone): array
    {
        $evidencias = [];
        $score = (float) $row->sim_nome * self::PESO_NOME;

        if ($lead->cep !== null && $row->cep === $lead->cep) {
            $score += self::PESO_CEP;
            $evidencias[] = 'cep';
        }

        if ($lead->logradouro !== null && $row->logradouro !== null) {
            $rua = Trigram::similarity(NomeNormalizer::rua($lead->logradouro), NomeNormalizer::rua($row->logradouro));
            $score += $rua * self::PESO_RUA;
            if ($rua >= 0.5) {
                $evidencias[] = 'rua';
            }
        }

        if ($lead->numero !== null && self::numero($row->numero) === $lead->numero) {
            $score += self::PESO_NUMERO;
            $evidencias[] = 'numero';
        }

        if ($telefone) {
            $score += self::PESO_TELEFONE;
            $evidencias[] = 'telefone';
        }

        return [
            'pontos' => $score,   // uncapped, to rank
            'telefone' => $telefone,
            'cnpj' => $row->cnpj,
            'nome_fantasia' => RegistryName::clean($row->nome_fantasia),
            'razao_social' => RegistryName::clean($row->razao_social),
            'endereco' => trim(implode(', ', array_filter([$row->logradouro, $row->numero])).($row->bairro ? " - {$row->bairro}" : '')) ?: null,
            'municipio' => $row->municipio,
            'uf' => $row->uf,
            'score' => (int) min(100, round($score)),
            'evidencias' => $evidencias,
        ];
    }

    /**
     * The lead's name as compared: normalized, without its city and state, which Google names
     * often carry ("Dreams Studio Hair | Salão de Beleza Brusque -SC").
     */
    private static function leadName(string $name, ?string $municipio, ?string $uf): string
    {
        $nome = NomeNormalizer::nome($name);
        $without = trim(preg_replace('/\s+/', ' ', preg_replace(array_filter([
            $municipio !== null ? '/\b'.preg_quote($municipio, '/').'\b/' : null,
            $uf !== null ? '/\b'.strtolower($uf).'\b/' : null,
        ]), ' ', $nome)));

        return $without !== '' ? $without : $nome;
    }

    /**
     * National forms of the Brazilian numbers, as the registry stores them (DDD + number), with
     * and without a mobile's ninth digit.
     *
     * @return list<string>
     */
    private static function phoneForms(array $phones): array
    {
        $forms = [];
        foreach ($phones as $phone) {
            if (! is_string($phone) || ! preg_match('/^\+55(\d{10,11})$/', $phone, $m)) {
                continue;
            }
            $national = $m[1];
            $forms[] = $national;

            if (strlen($national) === 11 && $national[2] === '9') {
                $forms[] = substr($national, 0, 2).substr($national, 3);
            } elseif (strlen($national) === 10 && in_array($national[2], ['6', '7', '8', '9'], true)) {
                $forms[] = substr($national, 0, 2).'9'.substr($national, 2);
            }
        }

        return array_values(array_unique($forms));
    }

    /** "0190", "190 " → "190"; "S/N" → null */
    private static function numero(?string $numero): ?string
    {
        $numero = strtolower(trim((string) $numero));

        return preg_match('/^\d/', $numero) ? (ltrim($numero, '0') ?: '0') : null;
    }

    /**
     * A raw select with named bindings (":name", usable more than once): turned into positional
     * ones, which PDO's native prepares need when a name repeats.
     *
     * @return list<object>
     */
    private function select(string $sql, array $named): array
    {
        $values = [];
        $sql = preg_replace_callback('/:(\w+)/', function (array $m) use ($named, &$values) {
            $values[] = $named[$m[1]];

            return '?';
        }, $sql);

        return $this->db()->select($sql, $values);
    }

    private function db(): Connection
    {
        return DB::connection('receita');
    }
}

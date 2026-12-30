<?php

namespace App\Services\Receita;

use App\Support\NomeNormalizer;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * What the registry copy says around a lead's company: its size beyond the dossier (capital,
 * branches), which phones are really an accountant's, and the other companies of its owners.
 *
 * The copy has no CPF, so "the same person" is only a name. Another company counts when something
 * else ties it to the lead's (phone, e-mail or address: "confirmada"), or when the name is rare
 * and the city is the same ("provavel"). Anything else is a namesake and is only counted.
 */
class OwnerCompanies
{
    private const MAX_PEOPLE = 4;
    private const MAX_PER_NAME = 60;
    private const MAX_COMPANIES = 8;

    /** A name in more companies than this says nothing about who the person is. */
    private const RARE_NAME_COMPANIES = 4;

    /** "Empresário (Individual)": its razão social is the owner's name, and so is a MEI's. */
    private const INDIVIDUAL = '2135';

    private const ACCOUNTANT_EMAIL = '/contab|contador|escritorio|assessoria/i';

    private const COLUMNS = ['e.cnpj', 'e.cnpj_basico', 'e.nome_fantasia', 'e.cnae', 'e.data_inicio', 'e.logradouro', 'e.numero', 'e.cep', 'e.municipio', 'e.uf',
        'e.telefone1', 'e.telefone2', 'e.email', 'em.razao_social', 'em.natureza_juridica', 's.opcao_mei'];

    /** @return array{capital_social: ?float, filiais: int}|null null when the copy doesn't hold the company */
    public function profile(string $cnpj): ?array
    {
        $basico = substr($cnpj, 0, 8);
        $establishments = $this->db()->table('atual.estabelecimentos')->where('cnpj_basico', $basico)->count();
        if ($establishments === 0) {
            return null;
        }

        $capital = $this->db()->table('atual.empresas')->where('cnpj_basico', $basico)->value('capital_social');

        return ['capital_social' => $capital !== null ? (float) $capital : null, 'filiais' => $establishments - 1];
    }

    /**
     * Phones registered by many unrelated companies: the accountant who filed them. Companies that
     * share a partner with this one are the owner's own and don't count.
     *
     * @param  list<string>  $phones  national form, as the registry stores them (DDD + number)
     * @return list<string>
     */
    public function sharedPhones(string $cnpj, array $phones): array
    {
        $basico = substr($cnpj, 0, 8);
        $max = (int) config('services.receita.shared_phone_max', 3);
        $partners = $this->db()->table('atual.socios')->where('cnpj_basico', $basico)->pluck('nome')->all();
        $shared = [];

        foreach (array_unique(array_filter($phones)) as $phone) {
            $others = $this->db()->table('atual.estabelecimentos')
                ->where(fn ($q) => $q->where('telefone1', $phone)->orWhere('telefone2', $phone))
                ->where('cnpj_basico', '!=', $basico)
                ->distinct()->limit(200)->pluck('cnpj_basico')->all();

            if ($others !== [] && $partners !== []) {
                $own = $this->db()->table('atual.socios')->whereIn('cnpj_basico', $others)->whereIn('nome', $partners)->distinct()->pluck('cnpj_basico')->all();
                $others = array_diff($others, $own);
            }

            // The company itself is one of the $max.
            if (count($others) >= $max) {
                $shared[] = $phone;
            }
        }

        return $shared;
    }

    /**
     * Other active companies of the lead company's owners: those where they are partners, and their
     * individual companies (MEI), whose phone is usually the person's own.
     *
     * @return array{empresas: list<array>, homonimos: int} empresas: confirmed ones first; homonimos:
     *         companies with an owner's name that nothing else ties to them
     */
    public function related(string $cnpj): array
    {
        $own = $this->establishments([substr($cnpj, 0, 8)]);
        $lead = collect($own)->firstWhere('cnpj', $cnpj) ?? ($own[0] ?? null);
        if ($lead === null) {
            return ['empresas' => [], 'homonimos' => 0];
        }

        $found = [];
        $namesakes = [];

        foreach ($this->people($lead) as $person) {
            $basicos = $this->companiesOf($person['nome'], $lead->cnpj_basico);
            if ($basicos === []) {
                continue;
            }

            $companies = collect($this->establishments(array_keys($basicos)))->groupBy('cnpj_basico');
            $total = $companies->count();

            foreach ($companies as $basico => $rows) {
                $link = $basicos[$basico];

                // A different age range: certainly someone else.
                if ($person['faixa_etaria'] && $link['faixa_etaria'] && $person['faixa_etaria'] !== $link['faixa_etaria']) {
                    continue;
                }

                $evidence = self::evidence($own, $rows->all());
                $confidence = match (true) {
                    $evidence !== []                                                              => 'confirmada',
                    $this->rare($person['nome'], $total) && $rows->contains('municipio', $lead->municipio) => 'provavel',
                    default                                                                       => null,
                };

                if ($confidence === null) {
                    $namesakes[$basico] = true;
                    continue;
                }

                $found[$basico] ??= $this->company($rows->all(), $person['nome'], $link['vinculo'], $confidence, $evidence);
            }
        }

        $companies = collect($found)
            ->sortBy(fn (array $c) => [$c['confianca'] === 'confirmada' ? 0 : 1, $c['mei'] ? 0 : 1])
            ->take(self::MAX_COMPANIES)->values()->all();

        // Phones of an accountant that filed one of these companies aren't the owner's either.
        $shared = $this->sharedPhones($cnpj, array_merge(...array_column($companies, 'telefones') ?: [[]]));
        foreach ($companies as &$company) {
            $company['telefones'] = array_values(array_diff($company['telefones'], $shared));
        }

        return ['empresas' => $companies, 'homonimos' => count(array_diff_key($namesakes, $found))];
    }

    /**
     * The people who own the lead's company: its partners and, for an individual company, the name
     * in its razão social.
     *
     * @return list<array{nome: string, faixa_etaria: ?int}> names as the registry writes them
     */
    private function people(object $lead): array
    {
        $people = $this->db()->table('atual.socios')->where('cnpj_basico', $lead->cnpj_basico)
            ->where(fn ($q) => $q->whereNull('identificador')->orWhere('identificador', '!=', 1))
            ->orderBy('data_entrada')->limit(self::MAX_PEOPLE)->get(['nome', 'faixa_etaria'])
            ->map(fn (object $s) => ['nome' => $s->nome, 'faixa_etaria' => $s->faixa_etaria ? (int) $s->faixa_etaria : null])
            ->all();

        if ($people === [] && ($lead->natureza_juridica === self::INDIVIDUAL || $lead->opcao_mei)) {
            $name = trim((string) preg_replace('/^[\d.\/\s-]+|[\d.\/\s-]+$/', '', (string) $lead->razao_social));
            if ($name !== '') {
                $people[] = ['nome' => $name, 'faixa_etaria' => null];
            }
        }

        // A single word is nobody in particular.
        return array_values(array_filter($people, fn (array $p) => str_contains(trim($p['nome']), ' ')));
    }

    /** @return array<string, array{vinculo: string, faixa_etaria: ?int}> by cnpj_basico */
    private function companiesOf(string $name, string $except): array
    {
        $companies = [];

        $partnerOf = $this->db()->table('atual.socios')->where('nome', $name)->where('cnpj_basico', '!=', $except)
            ->limit(self::MAX_PER_NAME)->get(['cnpj_basico', 'faixa_etaria']);
        foreach ($partnerOf as $row) {
            $companies[$row->cnpj_basico] = ['vinculo' => 'socio', 'faixa_etaria' => $row->faixa_etaria ? (int) $row->faixa_etaria : null];
        }

        $normalized = NomeNormalizer::nome($name);
        if ($normalized !== '') {
            // LIKE without wildcards: an exact match that uses the trigram index (the name is letters and spaces).
            $individual = $this->db()->table('atual.empresas')->where('razao_busca', 'like', $normalized)
                ->where('natureza_juridica', self::INDIVIDUAL)->where('cnpj_basico', '!=', $except)
                ->limit(self::MAX_PER_NAME)->pluck('cnpj_basico');
            foreach ($individual as $basico) {
                $companies[$basico] = ['vinculo' => 'titular', 'faixa_etaria' => null];
            }
        }

        return $companies;
    }

    /** @return list<object> active establishments of these companies, head office first */
    private function establishments(array $basicos): array
    {
        if ($basicos === []) {
            return [];
        }

        return $this->db()->table('atual.estabelecimentos as e')
            ->leftJoin('atual.empresas as em', 'em.cnpj_basico', '=', 'e.cnpj_basico')
            ->leftJoin('atual.simples as s', 's.cnpj_basico', '=', 'e.cnpj_basico')
            ->whereIn('e.cnpj_basico', array_map('strval', $basicos))
            ->orderBy('e.cnpj')->limit(200)->get(self::COLUMNS)->all();
    }

    /** Enough words and few companies with it: probably one person. */
    private function rare(string $name, int $companies): bool
    {
        return $companies <= self::RARE_NAME_COMPANIES && count(explode(' ', NomeNormalizer::pessoa($name))) >= 3;
    }

    /** @return list<string> what ties the two companies besides the name: telefone | email | endereco */
    private static function evidence(array $own, array $other): array
    {
        $phones = fn (array $rows) => array_filter(array_merge(array_column($rows, 'telefone1'), array_column($rows, 'telefone2')));
        $emails = fn (array $rows) => array_filter(array_column($rows, 'email'), fn (?string $e) => $e && !preg_match(self::ACCOUNTANT_EMAIL, $e));
        $doors = fn (array $rows) => array_filter(array_map(
            fn (object $r) => $r->cep && $r->numero && preg_match('/^\d/', $r->numero) ? $r->cep . '|' . ltrim($r->numero, '0') : null, $rows));

        return array_keys(array_filter([
            'telefone' => array_intersect($phones($own), $phones($other)) !== [],
            'email'    => array_intersect($emails($own), $emails($other)) !== [],
            'endereco' => array_intersect($doors($own), $doors($other)) !== [],
        ]));
    }

    private function company(array $rows, string $person, string $link, string $confidence, array $evidence): array
    {
        $main = $rows[0];
        $accountant = $main->email !== null && preg_match(self::ACCOUNTANT_EMAIL, $main->email);

        return [
            'cnpj'         => $main->cnpj,
            'nome'         => RegistryName::clean($main->nome_fantasia ?: $main->razao_social),
            'razao_social' => RegistryName::clean($main->razao_social),
            'cnae'         => $main->cnae,
            'municipio'    => $main->municipio,
            'uf'           => $main->uf,
            'mei'          => (bool) $main->opcao_mei,
            'aberta_em'    => $main->data_inicio,
            'pessoa'       => $person,
            'vinculo'      => $link,
            'confianca'    => $confidence,
            'evidencias'   => $evidence,
            // An accountant's e-mail means the whole registration was filled in by them.
            'telefones'    => $accountant ? [] : array_values(array_unique(array_filter([$main->telefone1, $main->telefone2]))),
        ];
    }

    private function db(): Connection
    {
        return DB::connection('receita');
    }
}

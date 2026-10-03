<?php

namespace App\Services\Enrichment\Steps;

use App\Models\Lead;
use App\Services\Enrichment\Cnpj\CnpjLookup;
use App\Services\Enrichment\EnrichmentContext;
use App\Services\Enrichment\EnrichmentStep;
use App\Support\Phone;
use Illuminate\Support\Str;

/**
 * Federal Revenue data for Brazilian leads with a CNPJ (CnpjMatchStep finds it): size, status and
 * who runs the company (the managing partner, or the single partner). Registry phones are often
 * the accountant's, so they count little.
 */
class CnpjStep implements EnrichmentStep
{
    /** Sócio-Administrador, Administrador, Titular (single-owner companies). */
    private const MANAGING_QUALIFICATIONS = [49, 5, 65];

    private const NAME_PARTICLES = ['da', 'das', 'de', 'do', 'dos', 'e'];

    /** Registry "identificador de sócio". */
    private const TIPOS_SOCIO = [1 => 'pj', 2 => 'pf', 3 => 'estrangeiro'];

    /** A big company lists dozens of directors; the first ones are enough. */
    private const MAX_SOCIOS = 30;

    /** An accountant's address in the registry ("contabilidade@...", "escritorio.contabil@..."). */
    private const ACCOUNTANT_EMAIL = '/contab|contador|escritorio|assessoria/i';

    public function __construct(
        private readonly CnpjLookup $lookup,
    ) {}

    public function run(Lead $lead, EnrichmentContext $ctx): void
    {
        if ($ctx->region !== 'BR' || !$lead->cnpj) {
            return;
        }

        $data = $this->lookup->find($lead->cnpj);
        if ($data === null) {
            return;
        }

        $lead->fill([
            'razao_social'       => $data['razao_social'],
            'porte'              => $data['porte'],
            'data_abertura'      => $data['data_abertura'],
            'situacao_cadastral' => $data['situacao'],
            'is_mei'             => $data['porte'] !== null ? $data['porte'] === 'MEI' : null,
            'natureza_juridica'  => $data['natureza_juridica'] ?? null,
            'dossie'             => array_merge($lead->dossie ?? [], array_filter([
                'cnae'          => $data['cnae'],
                'nome_fantasia' => $data['nome_fantasia'],
            ])),
        ]);

        if ($data['situacao'] !== null && $data['situacao'] !== 'ATIVA') {
            $ctx->discard('cnpj_' . Str::slug($data['situacao'], '_'));
            return;
        }

        if ($decisor = self::decisor($data)) {
            $lead->decisor_nome = $decisor['nome'];
            $lead->decisor_cargo = $decisor['cargo'];
        }

        $this->saveSocios($lead, $data['socios']);

        $this->addRegistryContacts($lead, $ctx, $data);
    }

    /**
     * The registry's phones and e-mail. Whoever filed the company wrote them, often its accountant:
     * an accountant's e-mail, or (outside a MEI) a phone from another area code than the lead's,
     * means they aren't the lead's and they are left out (with a note in the dossier).
     */
    private function addRegistryContacts(Lead $lead, EnrichmentContext $ctx, array $data): void
    {
        $email = $data['email'] ? strtolower(trim($data['email'])) : null;
        $evidencia = "Receita Federal (CNPJ {$lead->cnpj})";
        $accountant = $email !== null && preg_match(self::ACCOUNTANT_EMAIL, $email);
        $leadAreas = self::areaCodes([$lead->telefone_e164, ...$ctx->phones()]);
        $skipped = $accountant ? 'contador' : null;

        // In MEI/ME the registry phone is usually the owner's own; in a MEI the company is the person.
        $ownersPhone = in_array($data['porte'], ['MEI', 'ME'], true);
        $origem = $data['porte'] === 'MEI' ? 'cnpj_receita_mei' : 'cnpj_receita';

        foreach ($data['telefones'] as $phone) {
            $area = self::areaCodes([Phone::canonical($phone, $ctx->region)]);
            if ($accountant || ($data['porte'] !== 'MEI' && $leadAreas !== [] && $area !== [] && array_intersect($area, $leadAreas) === [])) {
                $skipped ??= 'outra_regiao';
                continue;
            }
            $ctx->addPhone($phone, $origem, decisor: $ownersPhone, evidencia: $evidencia);
        }

        if ($email !== null && !$accountant) {
            $ctx->add('email', $email, 'cnpj_receita', $evidencia);
        }

        $dossie = $lead->dossie ?? [];
        unset($dossie['contato_receita_ignorado']);
        if ($skipped !== null) {
            $dossie['contato_receita_ignorado'] = $skipped;
            $this->forgetRegistryContacts($lead, $accountant ? $email : null);
        }
        $lead->dossie = $dossie;
    }

    /** Registry contacts kept from an earlier run that only the registry had found. */
    private function forgetRegistryContacts(Lead $lead, ?string $email): void
    {
        $lead->contacts()->get()
            ->filter(fn ($contact) => array_diff($contact->origens ?: [$contact->origem], ['cnpj_receita', 'cnpj_receita_mei']) === [])
            ->each->delete();

        if ($email !== null && $lead->email === $email) {
            $lead->email = null;
        }
    }

    /** @return list<string> the Brazilian area codes (DDD) of these E.164 numbers */
    private static function areaCodes(array $phones): array
    {
        $areas = [];
        foreach ($phones as $phone) {
            if (is_string($phone) && preg_match('/^\+55(\d{2})\d{8,9}$/', $phone, $m)) {
                $areas[] = $m[1];
            }
        }

        return array_values(array_unique($areas));
    }


    /**
     * The registry's partners, replacing those of an earlier run. Name, role and age range only:
     * the registry masks the CPF and it is never stored.
     */
    private function saveSocios(Lead $lead, array $socios): void
    {
        $lead->socios()->delete();

        foreach (array_slice($socios, 0, self::MAX_SOCIOS) as $socio) {
            $lead->socios()->create([
                'empresa_id'          => $lead->empresa_id,
                'nome'                => mb_substr($socio['nome'], 0, 255),
                'tipo'                => self::TIPOS_SOCIO[$socio['identificador'] ?? 0] ?? null,
                'qualificacao_codigo' => $socio['qualificacao_codigo'] ?: null,
                'qualificacao'        => $socio['qualificacao'] ?: null,
                'faixa_etaria'        => $socio['faixa_etaria'] ?? null,
                'data_entrada'        => $socio['data_entrada'] ?? null,
                'origem'              => 'cnpj_receita',
            ]);
        }
    }

    /**
     * The managing partner, or the single partner, among people (a holding company that owns the
     * business decides nothing on WhatsApp).
     *
     * @return array{nome: string, cargo: string}|null
     */
    private static function decisor(array $data): ?array
    {
        $socios = array_values(array_filter($data['socios'], fn (array $s) => ($s['identificador'] ?? null) !== 1));
        $managing = collect($socios)->first(fn (array $s) => in_array($s['qualificacao_codigo'], self::MANAGING_QUALIFICATIONS, true));
        $socio = $managing ?? (count($socios) === 1 ? $socios[0] : null);

        if ($socio !== null) {
            return ['nome' => self::personName($socio['nome']), 'cargo' => $socio['qualificacao'] ?: 'Sócio'];
        }

        // A MEI has no partners listed: the owner's name is the company name, with the CNPJ or CPF digits.
        if ($data['porte'] === 'MEI' && $data['razao_social']) {
            $name = trim(preg_replace('/^[\d.\/\s-]+|[\d.\/\s-]+$/', '', $data['razao_social']));
            if ($name !== '') {
                return ['nome' => self::personName($name), 'cargo' => 'Titular (MEI)'];
            }
        }

        return null;
    }

    /** "MARIA DA SILVA" → "Maria da Silva" */
    private static function personName(string $name): string
    {
        $words = explode(' ', Str::title(mb_strtolower(preg_replace('/\s+/', ' ', trim($name)))));

        foreach ($words as $i => $word) {
            if ($i > 0 && in_array(mb_strtolower($word), self::NAME_PARTICLES, true)) {
                $words[$i] = mb_strtolower($word);
            }
        }

        return implode(' ', $words);
    }
}

<?php

namespace App\Services\Prospecting;

use App\Models\ContactPermission;
use App\Models\Empresa;
use App\Support\Phone;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Permissions by purpose: prospecting a number needs a recorded "prospecting" permission, a
 * campaign needs "marketing". A contact who wrote first only allows being answered ("support").
 */
class ContactPermissionService
{
    /** Outside local development and tests, prospecting always needs a recorded permission. */
    public static function required(): bool
    {
        return (bool) config('prospecting.require_permission') || !app()->environment(['local', 'testing']);
    }

    public function allows(int $empresaId, ?string $phone, string $purpose = ContactPermission::PURPOSE_PROSPECTING): bool
    {
        return $phone !== null && ContactPermission::where('empresa_id', $empresaId)
            ->where('telefone_e164', $phone)->where('purpose', $purpose)
            ->where('granted_at', '<=', now())->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->exists();
    }

    /**
     * A revoked permission always blocks. A missing one blocks marketing always, prospecting when
     * the rule is on (always outside local/tests), and never support or contract messages.
     */
    public function blocks(int $empresaId, ?string $phone, string $purpose = ContactPermission::PURPOSE_PROSPECTING): bool
    {
        if ($this->allows($empresaId, $phone, $purpose)) {
            return false;
        }

        $mustHave = match ($purpose) {
            ContactPermission::PURPOSE_PROSPECTING => self::required(),
            ContactPermission::PURPOSE_MARKETING => true,
            default => false,
        };

        return $mustHave || ContactPermission::where('empresa_id', $empresaId)
            ->where('telefone_e164', $phone)->where('purpose', $purpose)->whereNotNull('revoked_at')->exists();
    }

    /**
     * @param list<string> $purposes
     * @param array{base_legal?: ?string, texto_aceito?: ?string, versao_texto?: ?string, lead_contact_id?: ?int} $terms
     * @return ContactPermission the first purpose's permission
     */
    public function grant(
        Empresa $empresa,
        string $phone,
        string $source,
        string $evidence,
        ?int $actorId = null,
        ?CarbonInterface $expiresAt = null,
        array $purposes = [ContactPermission::PURPOSE_PROSPECTING],
        array $terms = [],
    ): ContactPermission {
        $phone = Phone::canonical($phone, $empresa->country ?: 'BR');
        $purposes = array_values(array_unique($purposes));
        $text = trim((string) ($terms['texto_aceito'] ?? ''));
        $version = trim((string) ($terms['versao_texto'] ?? ''));
        $base = $terms['base_legal'] ?? self::defaultBase($source);

        if (!$phone || !in_array($source, ContactPermission::SOURCES, true)
            || mb_strlen(trim($evidence)) < 10 || mb_strlen($evidence) > 2000
            || ($actorId !== null && (int) $empresa->user_id !== $actorId)
            || ($expiresAt !== null && $expiresAt->lte(now()))
            || $purposes === [] || array_diff($purposes, ContactPermission::PURPOSES) !== []
            || array_diff($purposes, ContactPermission::SOURCE_LIMITS[$source] ?? ContactPermission::PURPOSES) !== []
            || !in_array($base, ContactPermission::BASES, true)
            || (in_array($source, ContactPermission::SOURCES_WITH_TEXT, true) && ($text === '' || $version === ''))
            || mb_strlen($text) > 4000 || mb_strlen($version) > 30) {
            throw ValidationException::withMessages(['permissionEvidence' => __('prospecting.permission_invalid')]);
        }

        return DB::transaction(function () use ($empresa, $phone, $source, $evidence, $actorId, $expiresAt, $purposes, $base, $text, $version, $terms) {
            Empresa::whereKey($empresa->id)->lockForUpdate()->firstOrFail();
            $this->revoke($empresa->id, $phone, $purposes);

            $granted = array_map(fn (string $purpose) => ContactPermission::create([
                'empresa_id' => $empresa->id, 'telefone_e164' => $phone, 'purpose' => $purpose,
                'base_legal' => $base, 'source' => $source, 'evidence' => trim($evidence),
                'texto_aceito' => $text ?: null, 'versao_texto' => $version ?: null,
                'lead_contact_id' => $terms['lead_contact_id'] ?? null, 'recorded_by' => $actorId,
                'granted_at' => now(), 'expires_at' => $expiresAt,
            ]), $purposes);

            return $granted[0];
        });
    }

    /**
     * Records, once, that the contact wrote to the empresa first: it allows answering them and
     * nothing commercial.
     */
    public function recordInitiatedConversation(Empresa $empresa, string $phone, string $channelName): void
    {
        if ($this->allows($empresa->id, $phone, ContactPermission::PURPOSE_SUPPORT)) {
            return;
        }

        $this->grant($empresa, $phone, 'conversa_iniciada',
            __('autonomy.initiated_evidence', ['canal' => $channelName, 'data' => now()->toDateTimeString()], $empresa->locale ?: 'pt_BR'),
            purposes: [ContactPermission::PURPOSE_SUPPORT]);
    }

    /** @param list<string>|null $purposes null: every purpose */
    public function revoke(int $empresaId, string $phone, ?array $purposes = null): void
    {
        ContactPermission::where('empresa_id', $empresaId)->where('telefone_e164', $phone)
            ->when($purposes !== null, fn ($q) => $q->whereIn('purpose', $purposes))
            ->whereNull('revoked_at')->update(['revoked_at' => now()]);
    }

    /** @return array<string, ContactPermission> the latest permission of each purpose */
    public function summary(int $empresaId, ?string $phone): array
    {
        if ($phone === null) {
            return [];
        }

        return ContactPermission::where('empresa_id', $empresaId)->where('telefone_e164', $phone)
            ->orderBy('id')->get()->keyBy('purpose')->all();
    }

    private static function defaultBase(string $source): string
    {
        return $source === 'conversa_iniciada' ? 'legitimo_interesse' : 'consentimento';
    }
}

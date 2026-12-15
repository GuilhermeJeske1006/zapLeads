<?php

namespace App\Services\Prospecting;

use App\Models\Conversation;
use App\Models\Lead;
use App\Models\LeadContact;
use App\Models\LeadContactOutcome;
use App\Services\Scoring\LeadScoringService;
use App\Support\NomeNormalizer;

/**
 * Who is answering a prospect's conversation, from what we know of the lead:
 *
 * - dono: the profile name is the decision maker or a partner from the registry (ReferralService
 *   confirmed it), or the contact said so.
 * - funcionario: the contact said they work there and don't decide.
 * - empresa: the profile carries the company's name (or the Business account's verified name). It may be
 *   the front desk or an owner who uses the business name: never assumed to be either.
 * - desconhecido: a personal name that is not in the registry.
 * - sem_nome: no profile name.
 *
 * Only what the contact said ("papel_declarado") overrides the profile; the profile name is never
 * used to address the person.
 */
final class ContactRoleReader
{
    public const DONO = 'dono';
    public const FUNCIONARIO = 'funcionario';
    public const EMPRESA = 'empresa';
    public const DESCONHECIDO = 'desconhecido';
    public const SEM_NOME = 'sem_nome';

    /** What a contact may declare about themselves. */
    public const DECLARED = [self::DONO, self::FUNCIONARIO];

    /** The prospect of the empresa this conversation is with (null for catalog contacts). */
    public static function leadOf(Conversation $conversation): ?Lead
    {
        return $conversation->lead ?? ($conversation->telefone_e164
            ? Lead::where('empresa_id', $conversation->empresa_id)->where('telefone_e164', $conversation->telefone_e164)->first()
            : null);
    }

    /** Names that make someone the owner: the decision maker and the partners who are people. @return list<string> */
    public static function ownerNames(Lead $lead): array
    {
        return array_values(array_filter([
            $lead->decisor_nome,
            ...$lead->socios()->where(fn ($q) => $q->whereNull('tipo')->orWhere('tipo', '!=', 'pj'))->pluck('nome')->all(),
        ]));
    }

    public static function read(Conversation $conversation, Lead $lead): string
    {
        if (in_array($conversation->papel_declarado, self::DECLARED, true)) {
            return $conversation->papel_declarado;
        }

        $contact = self::contactOf($conversation, $lead);
        if ($contact?->dono_confirmado_em) {
            return self::DONO;
        }

        $perfil = trim((string) $conversation->perfil_nome);
        if ($perfil === '') {
            return self::SEM_NOME;
        }

        if (collect(self::ownerNames($lead))->contains(fn (string $nome) => NomeNormalizer::mesmaPessoa($perfil, $nome))) {
            return self::DONO;
        }

        return self::sameCompany($perfil, array_filter([$lead->nome, $lead->razao_social, $contact?->business_name]))
            ? self::EMPRESA
            : self::DESCONHECIDO;
    }

    /** Reads the role and keeps it on the conversation. Null for a contact who isn't a prospect. */
    public static function refresh(Conversation $conversation, ?Lead $lead = null): ?string
    {
        $lead ??= self::leadOf($conversation);
        if ($lead === null || !in_array($lead->source, LeadScoringService::SOURCES, true)) {
            return null;
        }

        $role = self::read($conversation, $lead);
        if ($conversation->papel_contato !== $role) {
            $conversation->update(['papel_contato' => $role]);
        }

        return $role;
    }

    /** What the contact said about themselves in the conversation (AI reading of their own words). */
    public static function declare(Conversation $conversation, Lead $lead, ?string $declared): void
    {
        if (!in_array($declared, self::DECLARED, true) || $conversation->papel_declarado === $declared) {
            return;
        }

        $conversation->update(['papel_declarado' => $declared]);
        self::refresh($conversation, $lead);

        // An employee's number is the company's: recorded by source, to tune config/enrichment.php.
        if ($declared === self::FUNCIONARIO && ($contact = self::contactOf($conversation, $lead)) && !in_array('indicacao', $contact->origens ?? [], true)) {
            LeadContactOutcome::record($contact, LeadContactOutcome::EMPRESA);
        }
    }

    /** The lead's contact the conversation is with. */
    private static function contactOf(Conversation $conversation, Lead $lead): ?LeadContact
    {
        return $conversation->telefone_e164
            ? $lead->contacts()->where('valor_e164', $conversation->telefone_e164)->first()
            : null;
    }

    /**
     * Whether the profile name is one of the company's names: the same words, or one contained in
     * the other when that one is not a single short word ("Studio Bella Atendimento", "Studio Bella").
     *
     * @param  iterable<string>  $names
     */
    private static function sameCompany(string $perfil, iterable $names): bool
    {
        $profile = NomeNormalizer::nome($perfil);
        if ($profile === '') {
            return false;
        }

        $specific = fn (string $words) => str_contains($words, ' ') || strlen($words) >= 6;

        foreach ($names as $name) {
            $company = NomeNormalizer::nome($name);
            if ($company === '') {
                continue;
            }
            if ($profile === $company
                || ($specific($company) && str_contains(" {$profile} ", " {$company} "))
                || ($specific($profile) && str_contains(" {$company} ", " {$profile} "))) {
                return true;
            }
        }

        return false;
    }
}

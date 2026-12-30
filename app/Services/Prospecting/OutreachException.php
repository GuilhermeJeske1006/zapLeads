<?php

namespace App\Services\Prospecting;

use RuntimeException;

/** Why a lead can't be approached right now; messageKey() is the text for the user. */
class OutreachException extends RuntimeException
{
    private const MESSAGES = [
        'operation_paused' => 'operations.paused',
        'project_operation_blocked' => 'operations.project_operation_blocked',
        'delivery_unknown' => 'operations.incident_delivery',
        'permission_required' => 'prospecting.permission_required',
        'human_takeover' => 'prospecting.human_takeover',
        'contact_stale' => 'prospecting.contact_stale',
        'identity_ambiguous' => 'prospecting.identity_ambiguous',
        'recipient_mismatch' => 'prospecting.recipient_mismatch',
        'no_phone'            => 'messages.lead_no_phone',
        'invalid_phone'       => 'messages.lead_invalid_phone',
        'opted_out'           => 'messages.lead_opted_out',
        'no_channel'          => 'messages.whatsapp_channel_required',
        'generation_failed'   => 'messages.message_generation_failed',
        'empty_message'       => 'messages.outreach_empty_message',
        'session_closed'      => 'messages.outreach_session_closed',
        'template_incomplete' => 'messages.outreach_template_incomplete',
        'not_pending'         => 'messages.outreach_not_pending',
        'no_whatsapp'         => 'messages.lead_no_whatsapp',
        'channel_paused'      => 'messages.outreach_channel_paused',
        'channel_disconnected' => 'messages.outreach_channel_disconnected',
        'lead_moved'          => 'messages.outreach_lead_moved',
        'send_failed'         => 'messages.outreach_send_failed',
        'duplicate_phone'     => 'messages.outreach_duplicate_phone',
        'stale_approval'      => 'messages.outreach_stale_approval',
        'official_channel'    => 'autonomy.official_channel',
        'channel_unavailable' => 'autonomy.channel_unavailable',
    ];

    /** The responsible number is down for now: the draft waits for it, it is not a decision on the lead. */
    public const TRANSIENT = ['channel_unavailable', 'channel_disconnected'];

    public function __construct(public readonly string $reason)
    {
        parent::__construct("Outreach blocked: {$reason}");
    }

    public function isTransient(): bool
    {
        return in_array($this->reason, self::TRANSIENT, true);
    }

    public function messageKey(): string
    {
        return self::messageKeyFor($this->reason);
    }

    /** Also for reasons stored on a failed draft (outreach_drafts.erro). */
    public static function messageKeyFor(string $reason): string
    {
        return self::MESSAGES[$reason] ?? 'messages.outreach_failed';
    }
}

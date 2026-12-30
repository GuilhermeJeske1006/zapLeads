<?php

namespace Tests\Feature\Audit\Outbound;

use App\Models\OutreachDraft;
use App\Models\SequenceEnrollment;
use App\Services\Autopilot\OperationControl;
use App\Services\Prospecting\FollowUpCadence;
use App\Services\Prospecting\OutreachMessageValidator;
use PHPUnit\Framework\Attributes\DataProvider;

class QueueAndCadenceTest extends OutboundTestCase
{
    public function test_an_empty_message_cannot_be_recorded_as_sent_from_own_whatsapp(): void
    {
        $draft = $this->draftFor($lead = $this->lead($this->company));

        $reason = $this->refusal(fn () => $this->outreach()->markAssisted($draft, "  \n "));

        $this->assertSame('empty_message', $reason);
        $this->assertSame('novo', $lead->fresh()->status);
    }

    public function test_a_follow_up_is_not_sent_to_a_number_that_never_got_the_first_message(): void
    {
        $lead = $this->lead($this->company);
        $first = $this->sent($this->draftFor($lead));
        $this->assertSame('sent', $first->status);

        // The lead's number is corrected (edit, "escolher empresa", enrichment run again).
        $lead->fresh()->update(['telefone' => '+55 47 99111-2222']);
        $this->permit($lead->fresh());

        $this->travel(49)->hours();
        $enrollment = SequenceEnrollment::where('lead_id', $lead->id)->firstOrFail();
        $followUp = app(FollowUpCadence::class)->due($enrollment, 1);
        if ($followUp) {
            // As GenerateOutreachDraftJob would leave it.
            $followUp->update(['status' => 'draft', 'texto_final' => 'Passando de novo: conseguiu ver minha mensagem?']);
            $this->refusal(function () use ($followUp) {
                $this->outreach()->approve($followUp->fresh());
                $this->runSlot($followUp);
            });
        }

        $this->assertSame(0, $this->messagesTo('+5547991112222'), 'a cold "as I said" reached a stranger to the thread');
    }

    public function test_one_number_gets_one_first_message_when_a_queued_lead_changes_number(): void
    {
        $a = $this->lead($this->company);
        $b = $this->lead($this->company);
        $draftA = $this->outreach()->approve($this->draftFor($a));
        $draftB = $this->outreach()->approve($this->draftFor($b));

        // Enrichment or a referral finds that both branches answer on the same number.
        $b->fresh()->update(['telefone' => $a->telefone]);

        $this->runSlot($draftA);
        $this->runSlot($draftB);

        $this->assertSame(1, $this->messagesTo($a->telefone_e164));
    }

    public function test_pausing_and_resuming_the_operation_keeps_the_follow_up_cadence(): void
    {
        $lead = $this->lead($this->company);
        $this->sent($this->draftFor($lead));

        app(OperationControl::class)->pause($this->company->fresh());
        $this->company->fresh()->update(['operacao_pausada_at' => null]); // what "ativar" does

        $this->assertSame('active', SequenceEnrollment::where('lead_id', $lead->id)->value('status'),
            'D2 and D5 of everyone already approached are lost for good');
        $this->assertSame(1, OutreachDraft::where('lead_id', $lead->id)->count());
    }

    #[DataProvider('links')]
    public function test_a_first_message_with_a_link_is_refused(string $link): void
    {
        $violations = OutreachMessageValidator::violations("Oi! Veja em {$link} como funciona, faz sentido?", '');

        $this->assertContains('link', $violations);
    }

    public static function links(): array
    {
        return [['bit.ly/demo'], ['veddi.co'], ['veddi.info'], ['minhaloja.store']];
    }

    #[DataProvider('singleEmojis')]
    public function test_one_composed_emoji_counts_as_one(string $emoji): void
    {
        $violations = OutreachMessageValidator::violations("Oi {$emoji}, como vocês anotam os pedidos?", '');

        $this->assertNotContains('emojis', $violations);
    }

    public static function singleEmojis(): array
    {
        return ['skin tone' => ["\u{1F44B}\u{1F3FD}"], 'profession' => ["\u{1F469}\u{200D}\u{1F373}"], 'flag' => ["\u{1F1E7}\u{1F1F7}"]];
    }
}

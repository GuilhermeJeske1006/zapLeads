<?php

namespace Tests\Feature;

use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Message;
use App\Notifications\ContactWentSilent;
use App\Services\Prospecting\OutboundMessagePolicy;
use App\Services\Prospecting\SilenceFollowUp;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

class SilenceFollowUpTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    private Empresa $empresa;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00', 'America/Sao_Paulo')->utc());
        Queue::fake();
        Notification::fake();
        app()->setLocale('pt_BR');
        // The general rule; prospect conversations have their own (tests at the end).
        config(['prospecting.silence_commercial' => true]);
        $this->empresa = $this->empresa(['bot_ativo' => true, 'timezone' => 'America/Sao_Paulo']);
        $channel = $this->channel($this->empresa);
        $lead = $this->lead($this->empresa);
        $this->conversation = Conversation::create([
            'empresa_id' => $this->empresa->id, 'lead_id' => $lead->id,
            'telefone' => $lead->telefone_e164, 'status' => 'active',
            'whatsapp_channel_id' => $channel->id, 'last_inbound_at' => now(),
        ]);
    }

    public function test_nudges_once_then_alerts_the_owner_and_sellers(): void
    {
        $this->empresa->sellers()->create(['nome' => 'Ana', 'email' => 'ana@example.com']);
        $this->botSays('Faz sentido para vocês?');

        $this->after(14);
        Queue::assertNotPushed(SendWhatsAppMessageJob::class);

        $this->after(2);
        $this->after(1);
        Queue::assertPushed(SendWhatsAppMessageJob::class, 1);
        $this->assertSame(__('silence.nudge'), Message::latest('id')->first()->message);
        Notification::assertNothingSent();

        $this->after(45);
        $this->after(60);
        Notification::assertSentToTimes($this->empresa->user, ContactWentSilent::class, 1);
        Notification::assertSentTo(new AnonymousNotifiable, ContactWentSilent::class,
            fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === 'ana@example.com');
        Queue::assertPushed(SendWhatsAppMessageJob::class, 1);
        $this->assertNull($this->conversation->refresh()->silencio_message_id);
    }

    public function test_an_answer_ends_the_watch_and_holds_a_queued_nudge(): void
    {
        $this->botSays('Podemos conversar?');
        $this->after(16);
        $nudge = Message::latest('id')->first();

        $this->say('lead', 'Sim, um momento');

        $this->assertSame('contact_replied', app(OutboundMessagePolicy::class)
            ->reason($nudge, $this->empresa->id, $this->conversation->telefone_e164));
        $this->after(60);
        Notification::assertNothingSent();
    }

    public function test_a_statement_is_not_watched(): void
    {
        $this->botSays('Combinado, até mais!');
        $this->after(90);

        Queue::assertNotPushed(SendWhatsAppMessageJob::class);
        Notification::assertNothingSent();
    }

    public function test_no_nudge_at_night_but_the_team_is_still_told(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 23:00', 'America/Sao_Paulo')->utc());
        $this->botSays('Tudo certo?');
        $this->after(61);

        Queue::assertNotPushed(SendWhatsAppMessageJob::class);
        Notification::assertSentToTimes($this->empresa->user, ContactWentSilent::class, 1);
    }

    public function test_a_person_taking_over_or_zeroed_settings_stop_it(): void
    {
        $this->botSays('Tudo certo?');
        $this->conversation->takeOver();
        $this->after(61);

        $this->conversation->returnToBot();
        $this->empresa->update(['silencio_cutucar_min' => 0, 'silencio_avisar_min' => 0]);
        $this->botSays('Tudo certo?');
        $this->after(61);

        Queue::assertNotPushed(SendWhatsAppMessageJob::class);
        Notification::assertNothingSent();
    }

    public function test_the_mail_renders_for_owner_and_seller(): void
    {
        $this->say('lead', 'Quanto custa?');
        $notification = new ContactWentSilent($this->conversation->id, 60);

        $this->assertNotNull($notification->toMail($this->empresa->user)->actionUrl);
        $this->assertNull($notification->toMail(new AnonymousNotifiable)->actionUrl);
    }

    public function test_a_quiet_prospect_is_neither_chased_nor_reported(): void
    {
        config(['prospecting.silence_commercial' => false]);
        $this->botSays('Faz sentido para vocês?');

        $this->after(16);
        $this->after(60);

        Queue::assertNotPushed(SendWhatsAppMessageJob::class);
        Notification::assertNothingSent();
        $this->assertNull($this->conversation->fresh()->silencio_message_id);
    }

    public function test_a_prospect_choosing_a_time_gets_one_take_up_and_no_mail(): void
    {
        config(['prospecting.silence_commercial' => false, 'prospecting.silence_choosing_time_hours' => 4]);
        $this->empresa->update(['agenda_ativa' => true]);
        $this->conversation->update(['etapa_bot' => 'convite']);
        $this->botSays('Tenho terça às 10h ou quarta às 15h. Qual fica melhor?');

        $this->after(16);
        $this->after(60);
        Queue::assertNotPushed(SendWhatsAppMessageJob::class);

        $this->after(4 * 60 - 76);
        Queue::assertPushed(SendWhatsAppMessageJob::class, 1);
        $this->after(24 * 60);
        Queue::assertPushed(SendWhatsAppMessageJob::class, 1);
        Notification::assertNothingSent();
    }

    private function say(string $sender, string $text): Message
    {
        return Message::create([
            'conversation_id' => $this->conversation->id, 'sender' => $sender,
            'message' => $text, 'type' => 'text', 'status' => 'sent',
        ]);
    }

    private function botSays(string $text): void
    {
        app(SilenceFollowUp::class)->watch($this->conversation, $this->say('user', $text));
    }

    private function after(int $minutes): void
    {
        $this->travel($minutes)->minutes();
        $this->artisan('conversations:silence')->assertSuccessful();
    }
}

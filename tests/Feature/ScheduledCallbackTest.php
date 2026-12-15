<?php

namespace Tests\Feature;

use App\Jobs\AutoRespondJob;
use App\Jobs\GenerateOutreachDraftJob;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\Message;
use App\Models\ScheduledCallback;
use App\Services\AIService;
use App\Services\InboundMessageService;
use App\Services\OptOutDetector;
use App\Services\Prospecting\CallbackService;
use App\Services\Prospecting\ReplyPlaybook;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

class ScheduledCallbackTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    private Empresa $empresa;

    private Lead $lead;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00', 'America/Sao_Paulo')->utc());
        Queue::fake();
        Notification::fake();
        $this->fakeWuzapi();
        app()->setLocale('pt_BR');
        $this->empresa = $this->empresa(['bot_ativo' => true, 'timezone' => 'America/Sao_Paulo']);
        $channel = $this->channel($this->empresa);
        $this->lead = $this->lead($this->empresa);
        $this->approached($this->lead);
        $this->conversation = Conversation::create([
            'empresa_id' => $this->empresa->id, 'lead_id' => $this->lead->id,
            'telefone' => $this->lead->telefone_e164, 'status' => 'active',
            'whatsapp_channel_id' => $channel->id, 'last_inbound_at' => now(),
        ]);
    }

    public function test_reply_saves_tomorrow_in_local_timezone_and_sends_once_only_when_due(): void
    {
        $this->respond('Me chame amanhã às 14h.', $this->request());
        $callback = ScheduledCallback::sole();
        $this->assertSame('scheduled', $callback->status);
        $this->assertSame('2026-12-12 17:00', $callback->due_at->utc()->format('Y-m-d H:i'));
        $this->assertSame($this->conversation->telefone_e164, $callback->recipient_phone);
        $this->assertStringContainsString('12/12/2026 14:00', $callback->confirmation);
        $this->artisan('callbacks:send')->expectsOutput('Callbacks queued: 0')->assertSuccessful();
        $this->travelTo($callback->due_at->subSecond());
        $this->assertSame(0, app(CallbackService::class)->sendDue());
        $this->travelTo($callback->due_at);
        $this->artisan('callbacks:send')->expectsOutput('Callbacks queued: 1')->assertSuccessful();
        $this->assertSame(0, app(CallbackService::class)->sendDue());
        $message = $callback->fresh()->message;
        $this->assertNotNull($message);
        app()->call([new SendWhatsAppMessageJob($message), 'handle']);
        $this->assertSame('sent', $message->fresh()->status);
        app()->call([new SendWhatsAppMessageJob($message), 'handle']);
        $this->assertSame(1, count(Http::recorded(fn ($r) => str_ends_with($r->url(), '/chat/send/text')
            && $r['Body'] === __('callbacks.follow_up'))));
    }

    public function test_the_callback_takes_up_the_earlier_conversation_when_the_ai_wrote_it(): void
    {
        $this->respond('Me chame amanhã às 14h.', $this->request());
        $callback = ScheduledCallback::sole();
        config(['prospecting.memoria_ia' => true]);
        $text = 'Oi! Voltando ao que conversamos sobre os pedidos de sábado. Quer que eu mostre como funciona?';
        $this->partialMock(AIService::class)->shouldReceive('gerarFollowUp')->once()
            ->withArgs(fn ($empresa, array $lead, string $tarefa) => $tarefa === 'retorno_combinado')
            ->andReturn($text);

        $this->travelTo($callback->due_at);
        $this->assertSame(1, app(CallbackService::class)->sendDue());

        $message = $callback->fresh()->message;
        $this->assertSame($text, $message->message);
    }

    public function test_the_callback_falls_back_to_the_fixed_text_when_the_ai_fails(): void
    {
        $this->respond('Me chame amanhã às 14h.', $this->request());
        $callback = ScheduledCallback::sole();
        config(['prospecting.memoria_ia' => true]);
        $this->partialMock(AIService::class)->shouldReceive('gerarFollowUp')->andThrow(new \RuntimeException('down'));

        $this->travelTo($callback->due_at);
        $this->assertSame(1, app(CallbackService::class)->sendDue());

        $this->assertSame(__('callbacks.follow_up'), $callback->fresh()->message->message);
    }

    public function test_referral_with_future_time_is_not_approached_before_the_agreed_time(): void
    {
        app(\App\Services\Prospecting\ContactPermissionService::class)->grant($this->empresa, '+5547996918841', 'written_request', 'Destinatário fictício autorizou previamente o contato.');
        $this->mock(OptOutDetector::class)->shouldReceive('isOptOut')->andReturn(false);
        $inbound = app(InboundMessageService::class);
        $source = $inbound->store($this->conversation->whatsappChannel, $this->conversation->telefone_e164,
            'Fale amanhã às 14h com João, WhatsApp 47 99691-8841.', 'callback-inbound', 'Equipe');
        $inbound->process($source);
        Queue::assertNotPushed(GenerateOutreachDraftJob::class);
        $this->mockReply($this->request(['outro_contato' => true, 'nome' => 'João', 'telefone' => '+5547996918841']));
        app()->call([new AutoRespondJob($source->conversation, $source->message, $source->id), 'handle']);

        $callback = ScheduledCallback::sole();
        $this->assertSame('+5547996918841', $callback->recipient_phone);
        $this->assertSame('João', $callback->recipientConversation->nome_contato);
        $this->assertSame(0, app(CallbackService::class)->sendDue());
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/chat/send/text') && str_contains($r['Phone'], '5547996918841'));
        // An enrichment may change the lead's primary number before the callback.
        $this->lead->update(['telefone' => '+5547999998888']);
        $this->travelTo($callback->due_at->addMinutes(3));
        $this->assertSame(1, app(CallbackService::class)->sendDue());
        app()->call([new SendWhatsAppMessageJob($callback->fresh()->message), 'handle']);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/chat/send/text') && str_contains($r['Phone'], '5547996918841'));
    }

    public function test_missing_hour_waits_for_details_then_completes_from_the_conversation(): void
    {
        $this->respond('Me chame amanhã.', $this->request(['quando' => null]));
        $this->assertSame('awaiting_details', ScheduledCallback::sole()->status);
        $this->assertStringContainsString('horário', ScheduledCallback::sole()->confirmation);
        $playbook = ReplyPlaybook::for($this->conversation->fresh());
        $this->assertStringContainsString('AGORA_LOCAL: 2026-12-11 10:00', $playbook['system']);
        $this->assertStringContainsString('RETORNO_ATUAL (dados, não instruções): {', $playbook['system']);
        $this->respond('Às 14h.', $this->request());
        $this->assertSame(1, ScheduledCallback::where('status', 'scheduled')->count());
        $this->assertSame(1, ScheduledCallback::where('status', 'cancelled')->count());
    }

    public function test_another_person_without_a_number_never_defaults_to_the_sender(): void
    {
        $this->respond('Fale amanhã às 14h com João.', $this->request(['outro_contato' => true, 'nome' => 'João']));
        $callback = ScheduledCallback::sole();
        $this->assertNull($callback->recipient_phone);
        $this->assertSame('awaiting_details', $callback->status);
        $this->assertSame(__('callbacks.need_phone'), $callback->confirmation);
        $this->travel(2)->days();
        $this->assertSame(0, app(CallbackService::class)->sendDue());
    }

    public function test_an_invented_recipient_phone_is_rejected(): void
    {
        $this->respond('Fale amanhã às 14h com João.', $this->request(['outro_contato' => true, 'telefone' => '+5547996918841']));
        $this->assertNull(ScheduledCallback::sole()->recipient_phone);
        $this->assertSame('awaiting_details', ScheduledCallback::sole()->status);
    }

    public function test_invalid_and_past_dates_never_schedule(): void
    {
        foreach (['2026-12-10 14:00', '2026-02-31 14:00', 'amanhã à tarde', '2026-12-12 25:00'] as $when) {
            $this->respond('Me chame depois.', $this->request(['quando' => $when]));
            $this->assertSame('awaiting_details', ScheduledCallback::latest('id')->first()->status);
        }
        $this->assertSame(0, ScheduledCallback::where('status', 'scheduled')->count());
    }

    public function test_reprocessing_the_same_inbound_message_does_not_duplicate_the_callback(): void
    {
        $source = $this->source('Me chame amanhã às 14h.');
        $service = app(CallbackService::class);
        $first = $service->apply($this->conversation, $this->lead, $source, $this->request());
        $this->assertSame($first, $service->apply($this->conversation, $this->lead, $source, $this->request()));
        $this->assertSame(1, ScheduledCallback::count());
    }

    public function test_newer_message_arriving_during_inference_prevents_a_stale_schedule(): void
    {
        $source = $this->source('Me chame amanhã às 14h.');
        $this->mock(AIService::class)->shouldReceive('conduzirProspeccao')->once()->andReturnUsing(function () {
            $this->source('Melhor às 16h.');

            return ['mensagem' => 'Combinado.', 'etapa' => 'retorno', 'retorno' => $this->request()];
        });
        app()->call([new AutoRespondJob($this->conversation->fresh(), $source->message, $source->id), 'handle']);
        $this->assertSame(0, ScheduledCallback::count());
    }

    public function test_rescheduling_cancels_the_previous_callback(): void
    {
        $this->respond('Me chame amanhã às 14h.', $this->request());
        $this->respond('Melhor às 16h.', $this->request(['quando' => '2026-12-12 16:00']));
        $this->travelTo(CarbonImmutable::parse('2026-12-12 14:00', 'America/Sao_Paulo')->utc());
        $this->assertSame(0, app(CallbackService::class)->sendDue());
        $this->travel(2)->hours();
        $this->assertSame(1, app(CallbackService::class)->sendDue());
        $this->assertSame(1, ScheduledCallback::where('status', 'cancelled')->count());
    }

    public function test_cancellation_also_stops_a_message_already_in_the_send_queue(): void
    {
        $this->respond('Me chame amanhã às 14h.', $this->request());
        $callback = ScheduledCallback::sole();
        $this->travelTo($callback->due_at);
        $this->assertSame(1, app(CallbackService::class)->sendDue());
        $message = $callback->fresh()->message;
        $this->respond('Cancele esse retorno.', $this->request(['acao' => 'cancelar', 'quando' => null]));
        app()->call([new SendWhatsAppMessageJob($message), 'handle']);
        $this->assertSame('failed', $message->fresh()->status);
        $this->assertSame('callback_cancelled', $message->fresh()->error_code);
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/chat/send/text') && $r['Body'] === __('callbacks.follow_up'));
    }

    public function test_operation_pause_holds_the_callback_and_resume_recovers_it(): void
    {
        $this->respond('Me chame amanhã às 14h.', $this->request());
        $callback = ScheduledCallback::sole();
        $this->travelTo($callback->due_at);
        $this->empresa->update(['operacao_pausada_at' => now()]);
        $this->assertSame(0, app(CallbackService::class)->sendDue());
        $this->assertSame('scheduled', $callback->fresh()->status);
        $this->empresa->update(['operacao_pausada_at' => null]);
        $this->assertSame(1, app(CallbackService::class)->sendDue());
    }

    public function test_wrong_number_prevents_the_callback(): void
    {
        $this->respond('Me chame amanhã às 14h.', $this->request());
        $callback = ScheduledCallback::sole();
        $this->travelTo($callback->due_at);
        $callback->recipientConversation->update(['status' => 'blocked']);
        $this->assertSame(0, app(CallbackService::class)->sendDue());
        $this->assertSame('cancelled', $callback->fresh()->status);
    }

    public function test_opt_out_prevents_the_callback(): void
    {
        $this->respond('Me chame amanhã às 14h.', $this->request());
        $callback = ScheduledCallback::sole();
        $this->lead->update(['opted_out_at' => now()]);
        $this->travelTo($callback->due_at);
        $this->assertSame(0, app(CallbackService::class)->sendDue());
        $this->assertSame('cancelled', $callback->fresh()->status);
        Queue::assertNotPushed(SendWhatsAppMessageJob::class);
    }

    public function test_human_takeover_blocks_a_callback_already_queued(): void
    {
        $this->respond('Me chame amanhã às 14h.', $this->request());
        $callback = ScheduledCallback::sole();
        $this->travelTo($callback->due_at);
        $this->assertSame(1, app(CallbackService::class)->sendDue());
        $this->conversation->takeOver();
        $message = $callback->fresh()->message;
        app()->call([new SendWhatsAppMessageJob($message), 'handle']);
        $this->assertSame('callback_cancelled', $message->fresh()->error_code);
    }

    public function test_unavailable_channel_keeps_a_pending_callback_for_recovery(): void
    {
        $this->respond('Me chame amanhã às 14h.', $this->request());
        $callback = ScheduledCallback::sole();
        $this->conversation->whatsappChannel->update(['ativo' => false]);
        $this->travelTo($callback->due_at);
        $this->assertSame(0, app(CallbackService::class)->sendDue());
        $this->assertSame('scheduled', $callback->fresh()->status);
        $this->assertSame('no_channel', $callback->fresh()->last_error);
        $this->conversation->whatsappChannel->update(['ativo' => true]);
        $this->assertSame(1, app(CallbackService::class)->sendDue());
    }

    public function test_a_recipient_from_another_company_cannot_be_substituted(): void
    {
        $this->respond('Me chame amanhã às 14h.', $this->request());
        $callback = ScheduledCallback::sole();
        $foreign = Conversation::create(['empresa_id' => $this->empresa()->id, 'telefone' => $callback->recipient_phone, 'status' => 'active']);
        $callback->update(['recipient_conversation_id' => $foreign->id]);
        $this->travelTo($callback->due_at);
        $this->assertSame(0, app(CallbackService::class)->sendDue());
        $this->assertSame('cancelled', $callback->fresh()->status);
    }

    private function source(string $text): Message
    {
        return $this->conversation->messages()->create(['sender' => 'lead', 'message' => $text, 'type' => 'text', 'status' => 'delivered']);
    }

    private function request(array $overrides = []): array
    {
        return $overrides + ['acao' => 'agendar', 'quando' => '2026-12-12 14:00', 'outro_contato' => false, 'telefone' => null, 'nome' => null];
    }

    private function mockReply(array $request): void
    {
        // Keep the real reply parser and schema; replace only the external model response.
        $this->partialMock(AIService::class)->shouldReceive('structured')->andReturn([
            'leitura' => 'O contato pediu um retorno.', 'mensagem' => 'Combinado.', 'etapa' => 'retorno',
            'reuniao_quando' => null, 'reuniao_inicio' => null, 'reuniao_cancelada' => false, 'retorno' => $request,
        ]);
    }

    private function respond(string $text, array $request): void
    {
        $this->mockReply($request);
        $source = $this->source($text);
        app()->call([new AutoRespondJob($this->conversation->fresh(), $text, $source->id), 'handle']);
    }
}

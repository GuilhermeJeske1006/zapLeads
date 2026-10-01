<?php

namespace Tests\Feature;

use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SendWhatsAppMessageJobTest extends TestCase
{
    use RefreshDatabase;

    private Message $message;

    protected function setUp(): void
    {
        parent::setUp();

        $empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Agenda Fácil']);
        $channel = WhatsAppChannel::create(['empresa_id' => $empresa->id, 'wuapi_account_id' => 'acc_1', 'nome' => 'Vendas', 'is_default' => true, 'ativo' => true]);
        Lead::create(['empresa_id' => $empresa->id, 'nome' => 'Studio Bella', 'telefone' => '(47) 99280-1006']);
        $conversation = Conversation::create(['empresa_id' => $empresa->id, 'telefone' => '(47) 99280-1006', 'whatsapp_channel_id' => $channel->id, 'status' => 'active']);
        $this->message = Message::create(['conversation_id' => $conversation->id, 'sender' => 'user', 'message' => 'Oi!', 'type' => 'text', 'status' => 'sending']);
    }

    public function test_queued_send_keeps_sending_with_the_provider_id_and_marks_the_lead(): void
    {
        $this->fakeWuapi();

        $this->job()->handle(app(WhatsAppService::class));

        $this->assertSame(['sending', 'wmsg_1', null], [$this->message->fresh()->status, $this->message->fresh()->provider_message_id, $this->message->fresh()->error_code]);
        $this->assertSame('abordado', Lead::sole()->status);
    }

    public function test_rate_limit_releases_the_job_for_retry_after_seconds(): void
    {
        $this->fakeWuapi(['api.wuapi.dev/v1/messages' => Http::response(['code' => 'rate_limited', 'message' => 'Slow down.'], 429, ['Retry-After' => '30'])]);

        $job = $this->job()->withFakeQueueInteractions();
        $job->handle(app(WhatsAppService::class));

        $job->assertReleased(delay: 30);
        $job->assertNotFailed();
        $this->assertSame('sending', $this->message->fresh()->status);
    }

    public function test_provider_outage_is_retried_later(): void
    {
        $this->fakeWuapi(['api.wuapi.dev/v1/messages' => Http::response(['code' => 'engine_unavailable', 'message' => 'Try again.'], 503)]);

        $job = $this->job()->withFakeQueueInteractions();
        $job->handle(app(WhatsAppService::class));

        $job->assertReleased(delay: WhatsAppService::RETRY_AFTER_DEFAULT);
    }

    public function test_refusal_fails_the_message_with_its_code(): void
    {
        $this->fakeWuapi(['api.wuapi.dev/v1/messages' => Http::response(['code' => 'account_not_ready', 'message' => 'The account is not ready.'], 409)]);

        $job = $this->job()->withFakeQueueInteractions();
        $job->handle(app(WhatsAppService::class));

        $job->assertFailed();
        $job->assertNotReleased();
        $this->assertSame(['failed', 'account_not_ready'], [$this->message->fresh()->status, $this->message->fresh()->error_code]);
    }

    public function test_out_of_attempts_marks_the_message_failed(): void
    {
        $this->job()->failed(new \RuntimeException('max attempts'));

        $this->assertSame('failed', $this->message->fresh()->status);
    }

    public function test_status_only_moves_forward(): void
    {
        $message = $this->message;

        $this->assertTrue($message->advanceStatus('read'));
        $this->assertFalse($message->advanceStatus('delivered'));
        $this->assertFalse($message->advanceStatus('failed', 'send_failed'));
        $this->assertSame(['read', null], [$message->fresh()->status, $message->fresh()->error_code]);

        $message->update(['status' => 'failed']);
        $this->assertTrue($message->advanceStatus('sent')); // a late "sent" means it did go
    }

    private function job(): SendWhatsAppMessageJob
    {
        return new SendWhatsAppMessageJob($this->message);
    }
}

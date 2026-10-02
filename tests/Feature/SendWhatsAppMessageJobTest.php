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
        $channel = WhatsAppChannel::create(['empresa_id' => $empresa->id, 'provider_account_id' => 'acc_1', 'provider_token' => 'test-token', 'nome' => 'Vendas', 'is_default' => true, 'ativo' => true]);
        Lead::create(['empresa_id' => $empresa->id, 'nome' => 'Studio Bella', 'telefone' => '(47) 99280-1006']);
        $conversation = Conversation::create(['empresa_id' => $empresa->id, 'telefone' => '(47) 99280-1006', 'whatsapp_channel_id' => $channel->id, 'status' => 'active']);
        $this->message = Message::create(['conversation_id' => $conversation->id, 'sender' => 'user', 'message' => 'Oi!', 'type' => 'text', 'status' => 'sending']);
    }

    public function test_sent_message_keeps_its_whatsapp_id_and_marks_the_lead(): void
    {
        $this->fakeWuzapi();

        $this->job()->handle(app(WhatsAppService::class));

        $this->assertSame(['sent', WhatsAppService::messageIdFor($this->message), null], [$this->message->fresh()->status, $this->message->fresh()->provider_message_id, $this->message->fresh()->error_code]);
        $this->assertSame('abordado', Lead::sole()->status);
    }

    public function test_server_down_releases_the_job_and_keeps_the_message_sending(): void
    {
        $this->fakeWuzapi(['wuzapi.test/chat/send/text' => Http::response('Service Unavailable', 503)]);

        $job = $this->job()->withFakeQueueInteractions();
        $job->handle(app(WhatsAppService::class));

        $job->assertReleased(delay: WhatsAppService::RETRY_AFTER_DEFAULT);
        $job->assertNotFailed();
        $this->assertSame('sending', $this->message->fresh()->status);
    }

    public function test_unreachable_server_is_retried_later(): void
    {
        $this->fakeWuzapi(['wuzapi.test/*' => Http::failedConnection()]);

        $job = $this->job()->withFakeQueueInteractions();
        $job->handle(app(WhatsAppService::class));

        $job->assertReleased(delay: WhatsAppService::RETRY_AFTER_DEFAULT);
    }

    public function test_refusal_fails_the_message_with_its_code(): void
    {
        $this->fakeWuzapi(['wuzapi.test/chat/send/text' => Http::response(['code' => 500, 'error' => 'no session', 'success' => false], 500)]);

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

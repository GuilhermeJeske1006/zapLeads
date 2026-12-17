<?php

namespace Tests\Feature;

use App\Jobs\SendWhatsAppMessageJob;
use App\Models\AutomationIncident;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Validation item 5: a send that may have gone out is never repeated on its own. */
class AmbiguousSendTest extends TestCase
{
    use RefreshDatabase;

    private Message $message;

    protected function setUp(): void
    {
        parent::setUp();
        $empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Veddi']);
        $channel = WhatsAppChannel::create(['empresa_id' => $empresa->id, 'provider_account_id' => 'acc', 'provider_token' => 'tok',
            'nome' => 'Lia', 'is_default' => true, 'ativo' => true]);
        $conversation = Conversation::create(['empresa_id' => $empresa->id, 'telefone' => '5547992801006', 'whatsapp_channel_id' => $channel->id, 'status' => 'active']);
        $this->message = Message::create(['conversation_id' => $conversation->id, 'sender' => 'user', 'message' => 'Oi', 'type' => 'text', 'status' => 'sending']);
    }

    public function test_a_timeout_after_sending_becomes_unknown_and_is_not_repeated(): void
    {
        $this->fakeWuzapi(['wuzapi.test/chat/send/text' => Http::failedConnection('cURL error 28: Operation timed out after 20001 milliseconds with 0 bytes received')]);

        (new SendWhatsAppMessageJob($this->message))->handle(app(WhatsAppService::class));

        $this->assertSame('unknown', $this->message->fresh()->status);
        Http::assertSentCount(1);

        // A second run of the job (a worker retry) sends nothing.
        (new SendWhatsAppMessageJob($this->message))->handle(app(WhatsAppService::class));
        Http::assertSentCount(1);
    }

    public function test_a_status_webhook_settles_it(): void
    {
        $this->message->update(['status' => 'unknown']);

        $this->assertTrue($this->message->advanceStatus('delivered'));
        $this->assertSame('delivered', $this->message->fresh()->status);
        $this->assertFalse($this->message->advanceStatus('unknown'));
    }

    public function test_without_a_status_a_person_reviews_it_once(): void
    {
        $this->message->update(['status' => 'unknown']);
        $this->travel(31)->minutes();

        $this->artisan('messages:reconcile-unknown')->assertSuccessful();
        $this->artisan('messages:reconcile-unknown')->assertSuccessful();

        $this->assertSame(['unknown', 'delivery_unknown'], [$this->message->fresh()->status, $this->message->fresh()->error_code]);
        $this->assertSame(1, AutomationIncident::where('key', "delivery:{$this->message->id}")->count());
    }

    public function test_a_refused_connection_is_safe_to_repeat(): void
    {
        $this->fakeWuzapi(['wuzapi.test/chat/send/text' => Http::failedConnection()]);

        $result = app(WhatsAppService::class)->sendTextMessage('5547992801006', 'Oi', $this->message->conversation->empresa_id,
            $this->message->conversation->whatsappChannel, $this->message);

        $this->assertFalse($result['ambiguous']);
        $this->assertSame(WhatsAppService::RETRY_AFTER_DEFAULT, $result['retry_after']);
    }
}

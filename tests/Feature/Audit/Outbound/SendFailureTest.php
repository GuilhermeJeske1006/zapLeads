<?php

namespace Tests\Feature\Audit\Outbound;

use App\Models\Message;
use App\Models\WhatsAppChannel;
use App\Services\Autopilot\AutopilotSupervisor;
use App\Services\WhatsAppService;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;

class SendFailureTest extends OutboundTestCase
{
    public function test_a_failed_send_tried_again_is_delivered(): void
    {
        $this->fakeWuzapi(['wuzapi.test/chat/send/text' => Http::response(['code' => 500, 'success' => false, 'error' => 'no session'], 500)]);
        $draft = $this->sent($this->draftFor($lead = $this->lead($this->company)));
        $this->assertSame(['failed', 'send_failed'], [$draft->status, $draft->erro], 'precondition: WuzAPI refused the send');

        // The number is linked again; the user presses "tentar de novo" and sends it.
        $this->fakeWuzapi();
        $this->outreach()->retry($draft, manual: true);
        $this->outreach()->approve($draft->fresh(), manual: true);
        $draft = $this->runSlot($draft);

        $this->assertSame(['sent', null], [$draft->status, $draft->erro]);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/chat/send/text'));
    }

    public function test_the_autopilot_recovery_of_a_failed_send_delivers_it(): void
    {
        $this->company->update(['piloto_ativo' => true, 'piloto_ativado_at' => now(), 'prospeccao_envio_automatico' => true]);
        $this->fakeWuzapi(['wuzapi.test/chat/send/text' => Http::response(['code' => 500, 'success' => false, 'error' => 'no session'], 500)]);
        $draft = $this->sent($this->draftFor($this->lead($this->company)));
        $this->assertSame('failed', $draft->status);

        $this->fakeWuzapi();
        app(AutopilotSupervisor::class)->supervise($this->company->fresh());
        $this->assertSame('approved', $draft->fresh()->status, 'precondition: the supervisor queued it again');
        $draft = $this->runSlot($draft);

        $this->assertSame(['sent', null], [$draft->status, $draft->erro]);
    }

    public function test_a_rate_limited_send_is_tried_again_instead_of_failing(): void
    {
        $this->fakeWuzapi(['wuzapi.test/chat/send/text' => Http::response(['code' => 429, 'success' => false, 'error' => 'rate limit'], 429)]);

        $draft = $this->sent($this->draftFor($this->lead($this->company)));

        $this->assertNotSame('failed', $draft->status);
        $this->assertNotSame('failed', Message::where('outreach_draft_id', $draft->id)->value('status'));
    }

    public function test_a_cloud_api_server_error_is_an_unknown_outcome_not_a_refusal(): void
    {
        $cloud = WhatsAppChannel::create([
            'empresa_id' => $this->company->id, 'provider' => WhatsAppChannel::PROVIDER_CLOUD,
            'provider_account_id' => '1234567890', 'provider_token' => 'token', 'nome' => 'Cloud',
            'numero' => '+5547999990001', 'ativo' => true,
        ]);
        Http::swap(new HttpFactory($this->app['events']));
        Http::fake(['*' => Http::response(['error' => ['code' => 131000, 'message' => 'Something went wrong']], 500)]);

        $result = app(WhatsAppService::class)->sendTextMessage('+5547992800001', 'Oi!', $this->company->id, $cloud);

        Http::assertSentCount(1);
        $this->assertFalse($result['success']);
        $this->assertTrue($result['ambiguous'] ?? false, 'Meta may have accepted it: resending must not be offered');
    }
}

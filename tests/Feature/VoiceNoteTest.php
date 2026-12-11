<?php

namespace Tests\Feature;

use App\Events\MessageStatusUpdated;
use App\Events\NewMessageReceived;
use App\Jobs\AutoRespondJob;
use App\Models\ApiUsage;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Services\AIService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
use Tests\TestCase;

/** Voice notes: transcribed before the opt-out check and the bot, and never guessed at. */
class VoiceNoteTest extends TestCase
{
    use RefreshDatabase;

    private const HMAC_KEY = 'hmac-key-of-instance-7-at-least-32-characters';

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake([AutoRespondJob::class]);
        Event::fake([NewMessageReceived::class, MessageStatusUpdated::class]);
        config(['transcription.provider' => 'openai', 'transcription.providers.openai.key' => 'sk-test']);

        $this->empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Agenda Fácil', 'bot_ativo' => true]);
        WhatsAppChannel::create([
            'empresa_id' => $this->empresa->id, 'provider_account_id' => '7', 'provider_token' => 'token-7',
            'webhook_hmac_key' => self::HMAC_KEY, 'nome' => 'Vendas', 'numero' => '+5547900000001', 'is_default' => true, 'ativo' => true,
        ]);
    }

    public function test_a_voice_note_is_transcribed_priced_and_answered(): void
    {
        $this->transcriptionAnswers('Quanto custa por mês?');

        $this->postVoiceNote()->assertNoContent();

        $message = Message::sole();
        $this->assertSame('audio', $message->type);
        $this->assertSame('Quanto custa por mês?', $message->message);
        $this->assertNotNull($message->transcribed_at);
        $this->assertSame('(áudio transcrito) Quanto custa por mês?', $message->textForAi());
        $this->assertSame('Quanto custa por mês?', Conversation::sole()->last_message);
        $this->assertEqualsWithDelta(30 / 60 * 0.003, ApiUsage::where('servico', 'openai')->sole()->custo_usd, 0.000001);
        Queue::assertPushed(AutoRespondJob::class);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.openai.com/v1/audio/transcriptions');
    }

    public function test_an_opt_out_said_out_loud_blocks_the_contact(): void
    {
        $this->transcriptionAnswers('Pare.');

        $this->postVoiceNote()->assertNoContent();

        $this->assertSame('blocked', Conversation::sole()->status);
        Queue::assertNotPushed(AutoRespondJob::class);
    }

    public function test_a_failed_transcription_keeps_the_note_unheard(): void
    {
        $this->fakeWuzapi(['api.openai.com/*' => Http::response('boom', 500)]);

        $this->postVoiceNote()->assertNoContent();

        $message = Message::sole();
        $this->assertTrue($message->isUnheardAudio());
        $this->assertSame('[áudio]', $message->message);
        Queue::assertPushed(AutoRespondJob::class);
    }

    public function test_without_a_key_or_with_a_long_note_nothing_is_sent_out(): void
    {
        $this->transcriptionAnswers('não deveria');
        $this->postVoiceNote(seconds: 3600)->assertNoContent();

        config(['transcription.providers.openai.key' => null]);
        $this->postVoiceNote()->assertNoContent();

        $this->assertSame(2, Message::all()->filter->isUnheardAudio()->count());
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'openai'));
    }

    public function test_the_bot_asks_once_to_write_and_never_calls_the_ai_for_an_unheard_note(): void
    {
        $this->fakeWuzapi(['api.openai.com/*' => Http::response('boom', 500)]);
        $ai = Mockery::mock(AIService::class);
        $ai->shouldNotReceive('gerarMensagem');
        $ai->shouldNotReceive('conduzirProspeccao');
        $this->app->instance(AIService::class, $ai);
        config(['services.bot.typing_max_seconds' => 0]);

        foreach ([1, 2] as $attempt) {
            $this->postVoiceNote()->assertNoContent();
            $message = Message::where('sender', 'lead')->latest('id')->first();
            app()->call([new AutoRespondJob(Conversation::sole(), $message->message, $message->id), 'handle']);
        }

        $replies = Message::where('sender', 'user')->get();
        $this->assertCount(1, $replies);
        $this->assertSame(__('messages.audio_not_heard', [], 'pt_BR'), $replies->first()->message);
    }

    private function transcriptionAnswers(string $text): void
    {
        $this->fakeWuzapi(['api.openai.com/*' => Http::response(['text' => $text])]);
    }

    private function postVoiceNote(int $seconds = 30): TestResponse
    {
        $raw = json_encode([
            'type'   => 'Message',
            'userID' => '7',
            'base64' => base64_encode('OggS-voice'),
            'mimeType' => 'audio/ogg; codecs=opus',
            'event'  => [
                'Info' => [
                    'ID' => (string) Str::uuid(), 'Chat' => '5547988887777@s.whatsapp.net',
                    'Sender' => '5547988887777@s.whatsapp.net', 'IsFromMe' => false, 'IsGroup' => false, 'PushName' => 'Carla',
                ],
                'Message' => ['audioMessage' => ['PTT' => true, 'seconds' => $seconds, 'mimetype' => 'audio/ogg; codecs=opus']],
            ],
        ]);

        return $this->call('POST', route('webhook.wuzapi'), [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HMAC_SIGNATURE' => hash_hmac('sha256', $raw, self::HMAC_KEY),
        ], $raw);
    }
}

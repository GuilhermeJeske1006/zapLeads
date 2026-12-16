<?php

namespace Tests\Feature;

use App\Jobs\AutoRespondJob;
use App\Livewire\SalesMaterials;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\Message;
use App\Models\OutreachDraft;
use App\Models\SalesMaterial;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Services\AIService;
use App\Services\Prospecting\ReplyPlaybook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

/** Screenshots for the bot: uploaded by the empresa, offered to the AI and checked by the code. */
class SalesMaterialTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private Conversation $conversation;

    private SalesMaterial $material;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        config(['services.bot.typing_max_seconds' => 0]);

        $this->empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Agenda Fácil', 'bot_ativo' => true]);
        $channel = WhatsAppChannel::create([
            'empresa_id' => $this->empresa->id, 'provider_account_id' => '7', 'provider_token' => 'token-7',
            'webhook_hmac_key' => str_repeat('k', 32), 'nome' => 'Vendas', 'numero' => '+5547900000001', 'is_default' => true, 'ativo' => true,
        ]);
        $lead = Lead::create(['empresa_id' => $this->empresa->id, 'nome' => 'Barbearia Zé', 'telefone' => '+5547988887777', 'source' => 'internet', 'status' => 'respondeu']);
        OutreachDraft::create(['empresa_id' => $this->empresa->id, 'lead_id' => $lead->id, 'etapa' => 0, 'status' => 'sent', 'texto_final' => 'Oi, como vocês marcam horário?']);
        $this->conversation = Conversation::create([
            'empresa_id' => $this->empresa->id, 'lead_id' => $lead->id, 'telefone' => '+5547988887777',
            'whatsapp_channel_id' => $channel->id, 'status' => 'open', 'last_inbound_at' => now(),
        ]);

        Storage::disk('public')->put('sales-materials/agenda.png', 'PNG-bytes');
        $this->material = SalesMaterial::create([
            'empresa_id' => $this->empresa->id, 'titulo' => 'Agenda', 'descricao' => 'Horários confirmados do dia.', 'path' => 'sales-materials/agenda.png',
        ]);
    }

    public function test_the_playbook_offers_only_what_this_conversation_may_receive(): void
    {
        $playbook = ReplyPlaybook::for($this->conversation);
        $this->assertSame([$this->material->id], $playbook['materials']->keys()->all());
        $this->assertStringContainsString('IMAGENS', $playbook['system']);

        $this->sent($this->material->id);

        $this->assertTrue(ReplyPlaybook::for($this->conversation)['materials']->isEmpty());
    }

    public function test_the_image_goes_with_the_reply_as_its_caption(): void
    {
        $this->fakeWuzapi();
        $this->aiAnswers($this->material->id);

        $this->respond();

        $reply = Message::where('sender', 'user')->sole();
        $this->assertSame('image', $reply->type);
        $this->assertSame($this->material->id, $reply->sales_material_id);
        $this->assertStringStartsWith('[imagem enviada: Agenda]', $reply->textForAi());
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/chat/send/image')
            && str_starts_with($request['Image'], 'data:image/') && $request['Caption'] === $reply->message);
    }

    public function test_the_words_still_go_when_the_provider_rejects_the_image(): void
    {
        $this->fakeWuzapi(['*/chat/send/image' => Http::response(['code' => 400, 'error' => 'invalid image', 'success' => false], 400)]);
        $this->aiAnswers($this->material->id);

        $this->respond();

        $reply = Message::where('sender', 'user')->sole();
        $this->assertSame('text', $reply->type);
        $this->assertNull($reply->sales_material_id);
        $this->assertNotSame('failed', $reply->status);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/chat/send/text'));
    }

    public function test_an_uncertain_image_delivery_goes_to_review_without_sending_text(): void
    {
        $this->fakeWuzapi(['*/chat/send/image' => Http::response(['code' => 504, 'error' => 'timeout', 'success' => false], 504)]);
        $this->aiAnswers($this->material->id);

        $this->respond();

        $reply = Message::where('sender', 'user')->sole();
        $this->assertSame('delivery_ambiguous', $reply->automation_reply_state);
        $this->assertDatabaseHas('automation_incidents', ['empresa_id' => $this->empresa->id, 'key' => "reply_delivery:{$reply->id}"]);
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/chat/send/text'));
    }

    public function test_an_image_is_uploaded_and_removed_by_its_own_empresa(): void
    {
        $component = Livewire::test(SalesMaterials::class, ['empresa' => $this->empresa])
            ->set('titulo', 'Cobrança')->set('descricao', 'Quem pagou e quem deve.')
            ->set('arquivo', UploadedFile::fake()->image('cobranca.png'))
            ->call('adicionar')->assertHasNoErrors();

        $added = SalesMaterial::where('titulo', 'Cobrança')->sole();
        Storage::disk('public')->assertExists($added->path);

        $component->call('remover', $added->id);
        Storage::disk('public')->assertMissing($added->path);
        $this->assertNull(SalesMaterial::find($added->id));
    }

    private function sent(int $materialId): void
    {
        Message::create(['conversation_id' => $this->conversation->id, 'sender' => 'user', 'message' => 'olha', 'type' => 'image', 'status' => 'sent', 'sales_material_id' => $materialId]);
    }

    private function aiAnswers(?int $materialId): void
    {
        $ai = Mockery::mock(AIService::class);
        $ai->shouldReceive('conduzirProspeccao')->once()->andReturn([
            'leitura' => '', 'mensagem' => 'Olha como fica a agenda do dia. Faz sentido para vocês?', 'etapa' => 'convite',
            'reuniao_quando' => null, 'reuniao_inicio' => null, 'reuniao_cancelada' => false, 'material_id' => $materialId,
        ]);
        $this->app->instance(AIService::class, $ai);
    }

    private function respond(): void
    {
        $inbound = Message::create(['conversation_id' => $this->conversation->id, 'sender' => 'lead', 'message' => 'Como funciona?', 'type' => 'text', 'status' => 'delivered']);

        app()->call([new AutoRespondJob($this->conversation, $inbound->message, $inbound->id), 'handle']);
    }
}

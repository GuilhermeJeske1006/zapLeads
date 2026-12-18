<?php

namespace Tests\Feature;

use App\Events\ConversationActivity;
use App\Livewire\Chat\ChatPanel;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Message;
use App\Models\WhatsAppChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

/** The chat follows every number of the empresa: who said what, unread per number, a person takes over. */
class ChatControlTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    private Empresa $empresa;
    private WhatsAppChannel $caio;
    private WhatsAppChannel $lia;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->setLocale('pt_BR');

        $this->empresa = $this->empresa();
        $this->actingAs($this->empresa->user);

        $this->caio = $this->channel('Prospecção', 'Caio', ['status' => 'connected']);
        $this->lia = $this->channel('Atendimento', 'Lia', ['ativo' => false]);
    }

    public function test_every_number_is_a_filter_with_its_state_and_unread_count(): void
    {
        $this->conversation($this->caio, 'Restaurante Sabor', unread: 3);
        $this->conversation($this->lia, 'Pizzaria Bella', unread: 2);

        $panel = Livewire::test(ChatPanel::class);
        $this->assertInOrder($panel->html(), ['Todos os canais', '>5<', 'Lia', '(Desativado)', '>2<', 'Caio', '(Conectado)', '>3<']);
        $panel->assertSee('Restaurante Sabor')
            ->assertSee('Pizzaria Bella')
            ->set('channelFilterId', (string) $this->lia->id)
            ->assertSee('Pizzaria Bella')
            ->assertDontSee('Restaurante Sabor');
    }

    public function test_each_message_says_who_wrote_it(): void
    {
        $conversation = $this->conversation($this->caio, 'Restaurante Sabor');
        $this->say($conversation, 'lead', 'Oi, quanto custa?');
        $this->say($conversation, 'user', 'Oi! Aqui é o Caio.', ['ai_generated' => true]);
        $this->say($conversation, 'user', 'Pode deixar que eu cuido.', ['origem' => Message::ORIGEM_CELULAR]);
        $this->say($conversation, 'user', 'Segue a proposta.', ['origem' => Message::ORIGEM_PAINEL]);

        $html = Livewire::test(ChatPanel::class)->call('selectConversation', $conversation->id)->html();

        $this->assertInOrder($html, ['Oi! Aqui é o Caio.', 'Automático ·', 'Pode deixar que eu cuido.', 'Pelo celular ·', 'Segue a proposta.', 'Equipe ·']);
        $this->assertSame(3, substr_count($html, ' ·</span>')); // the contact's message has no author
    }

    public function test_a_person_takes_a_conversation_from_the_bot_without_writing(): void
    {
        $conversation = $this->conversation($this->caio, 'Restaurante Sabor');

        Livewire::test(ChatPanel::class)
            ->call('selectConversation', $conversation->id)
            ->assertSee('Assumir conversa')
            ->call('takeOverConversation')
            ->assertDontSee('Assumir conversa');

        $this->assertSame('human', $conversation->fresh()->automation_mode);
        $this->assertSame(0, Message::count());
    }

    public function test_a_conversation_on_an_inactive_number_warns_and_offers_another(): void
    {
        $conversation = $this->conversation($this->lia, 'Pizzaria Bella');

        Livewire::test(ChatPanel::class)
            ->call('selectConversation', $conversation->id)
            ->assertSee('Este número está desativado')
            ->assertSee('Escolha o número')
            ->call('changeChannel', $this->caio->id);

        $this->assertSame($this->caio->id, $conversation->fresh()->whatsapp_channel_id);
    }

    public function test_messages_to_the_contact_refresh_every_open_chat_and_the_contacts_do_not_twice(): void
    {
        Event::fake([ConversationActivity::class]);
        $conversation = $this->conversation($this->caio, 'Restaurante Sabor');

        $this->say($conversation, 'lead', 'Oi');
        Event::assertNotDispatched(ConversationActivity::class);

        $this->say($conversation, 'user', 'Oi! Aqui é o Caio.', ['ai_generated' => true]);
        Event::assertDispatched(ConversationActivity::class, fn ($e) => $e->conversationId === $conversation->id
            && $e->broadcastOn()[0]->name === "private-empresa.{$this->empresa->id}.chat");

        $panel = Livewire::test(ChatPanel::class)->call('selectConversation', $conversation->id);
        $this->say($conversation, 'user', 'Posso te ligar amanhã?', ['ai_generated' => true]);
        $panel->call('onConversationActivity', ['conversation_id' => $conversation->id])
            ->assertSee('Posso te ligar amanhã?');
    }

    private function assertInOrder(string $html, array $needles): void
    {
        $at = 0;
        foreach ($needles as $needle) {
            $found = strpos($html, $needle, $at);
            $this->assertNotFalse($found, "\"{$needle}\" missing or out of order");
            $at = $found + strlen($needle);
        }
    }

    private function channel(string $nome, string $assistente, array $attributes = []): WhatsAppChannel
    {
        static $n = 0;
        $n++;

        return WhatsAppChannel::create([
            'empresa_id' => $this->empresa->id, 'nome' => $nome, 'assistente_nome' => $assistente, 'numero' => "+554790000000{$n}",
            'provider' => WhatsAppChannel::PROVIDER_WUZAPI, 'provider_account_id' => "acc-{$n}", 'provider_token' => "token-{$n}",
            'ativo' => true, ...$attributes,
        ]);
    }

    private function conversation(WhatsAppChannel $channel, string $nome, int $unread = 0): Conversation
    {
        static $n = 0;
        $n++;

        return Conversation::create([
            'empresa_id' => $this->empresa->id, 'whatsapp_channel_id' => $channel->id, 'telefone' => "+55479911100{$n}0",
            'nome_contato' => $nome, 'status' => 'active', 'automation_mode' => 'bot', 'unread_count' => $unread,
            'last_message_at' => now()->subMinutes($n),
        ]);
    }

    private function say(Conversation $conversation, string $sender, string $text, array $attributes = []): Message
    {
        return Message::create([
            'conversation_id' => $conversation->id, 'sender' => $sender, 'message' => $text, 'type' => 'text',
            'status' => $sender === 'lead' ? 'delivered' : 'sent', ...$attributes,
        ]);
    }
}

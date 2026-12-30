<?php

namespace Tests\Feature\Qa;

use App\Jobs\AutoRespondJob;
use App\Models\Empresa;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsAppChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Replies that are not plain text (a restaurant's automated menu, a round video) are still replies. */
class InboundMessageTypesTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'hmac-key-of-instance-9-at-least-32-characters';

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake([AutoRespondJob::class]);
        $this->fakeWuzapi();

        $empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Veddi']);
        WhatsAppChannel::create([
            'empresa_id' => $empresa->id, 'provider_account_id' => '9', 'provider_token' => 'token-9',
            'webhook_hmac_key' => self::KEY, 'nome' => 'Vendas', 'numero' => '+5544900000001', 'is_default' => true, 'ativo' => true,
        ]);
    }

    /** @param array<string, mixed> $message */
    #[DataProvider('replies')]
    public function test_a_reply_that_is_not_plain_text_is_recorded(array $message, string $expected): void
    {
        $this->post9($message)->assertNoContent();

        $this->assertSame($expected, Message::sole()->message);
    }

    public static function replies(): array
    {
        return [
            'resposta de botão' => [['buttonsResponseMessage' => ['Response' => ['SelectedDisplayText' => 'Fazer pedido']]], 'Fazer pedido'],
            'resposta de lista' => [['listResponseMessage' => ['title' => 'Falar com atendente']], 'Falar com atendente'],
            'resposta de template' => [['templateButtonReplyMessage' => ['selectedDisplayText' => 'Sim, quero']], 'Sim, quero'],
            'saudação com botões' => [['buttonsMessage' => ['contentText' => 'Olá! Como podemos ajudar?']], 'Olá! Como podemos ajudar?'],
            'saudação em template' => [['templateMessage' => ['hydratedTemplate' => ['hydratedContentText' => 'Bem-vindo à Cantina']]], 'Bem-vindo à Cantina'],
            'menu em lista' => [['listMessage' => ['description' => 'Escolha uma opção']], 'Escolha uma opção'],
            'mensagem interativa' => [['interactiveMessage' => ['body' => ['text' => 'Veja nosso cardápio']]], 'Veja nosso cardápio'],
            'vídeo redondo' => [['ptvMessage' => ['seconds' => 5]], '[vídeo]'],
        ];
    }

    /** WhatsApp allows longer business names than the column holds on Postgres. */
    public function test_an_oversized_profile_name_is_cut_to_the_column(): void
    {
        $empresaChannel = WhatsAppChannel::sole();

        app(\App\Services\InboundMessageService::class)->store(
            $empresaChannel, '+5544999998888', 'oi', 'wamid-long', str_repeat('Á', 300), dispatchAutoReply: false,
        );

        $conversation = \App\Models\Conversation::sole();
        $this->assertSame(255, mb_strlen($conversation->nome_contato));
        $this->assertSame(255, mb_strlen($conversation->perfil_nome));
    }

    /** @param array<string, mixed> $message */
    private function post9(array $message)
    {
        $raw = json_encode(['type' => 'Message', 'userID' => '9', 'event' => [
            'Info' => [
                'ID' => '3EB0' . strtoupper(Str::random(10)), 'Chat' => '554499998888@s.whatsapp.net',
                'Sender' => '554499998888@s.whatsapp.net', 'IsFromMe' => false, 'IsGroup' => false, 'PushName' => 'Cantina',
            ],
            'Message' => $message,
        ]]);

        return $this->call('POST', route('webhook.wuzapi'), [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HMAC_SIGNATURE' => hash_hmac('sha256', $raw, self::KEY),
        ], $raw);
    }
}

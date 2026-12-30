<?php

namespace Tests\Feature\Audit\Inbound;

use App\Models\Conversation;
use App\Services\ContactIdentityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

class WrongRecipientTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    #[DataProvider('wrongNumber')]
    public function test_wrong_number_stops_automation(string $text): void
    {
        $this->assertSame('blocked', $this->say($text)->status, "Bot goes on pitching after: {$text}");
    }

    public static function wrongNumber(): array
    {
        return self::cases([
            'é engano', 'foi engano', 'você ligou errado', 'pessoa errada', 'mandou pra pessoa errada', 'errou de número',
            'vc errou o número', 'o número tá errado', 'aqui não é pizzaria', 'esse número não é de pizzaria',
            'não conheço essa pizzaria', 'wrong number', 'se equivocó de número',
        ]);
    }

    #[DataProvider('talkAboutOrders')]
    public function test_talk_about_a_wrong_number_in_the_operation_does_not_block(string $text): void
    {
        $this->assertNotSame('blocked', $this->say($text)->status, "Prospect blocked for good by: {$text}");
    }

    public static function talkAboutOrders(): array
    {
        return self::cases([
            'o cliente às vezes digita o número errado no pedido, o sistema avisa?',
            'às vezes o motoboy vai no número errado da rua',
            'o sistema atual manda pro número errado, o de vocês também?',
        ]);
    }

    private function say(string $text): Conversation
    {
        $empresa = $this->empresa();
        $channel = $this->channel($empresa);
        $lead = $this->lead($empresa);
        $this->approached($lead);
        $conversation = Conversation::create([
            'empresa_id' => $empresa->id, 'lead_id' => $lead->id, 'telefone' => $lead->telefone_e164,
            'telefone_e164' => $lead->telefone_e164, 'status' => 'active', 'whatsapp_channel_id' => $channel->id,
        ]);
        $message = $conversation->messages()->create(['sender' => 'lead', 'message' => $text, 'type' => 'text', 'status' => 'delivered']);
        app(ContactIdentityService::class)->rejectWrongRecipient($message);

        return $conversation->fresh();
    }

    private static function cases(array $texts): array
    {
        return array_combine($texts, array_map(fn ($t) => [$t], $texts));
    }
}

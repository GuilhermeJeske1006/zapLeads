<?php

namespace Tests\Feature\Audit\Inbound;

use App\Services\Prospecting\ConversationActions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PurchaseIntentTest extends TestCase
{
    #[DataProvider('messages')]
    public function test_purchase_intent(string $text, bool $buying): void
    {
        $this->assertSame($buying, ConversationActions::wantsToBuy($text), $text);
    }

    public static function messages(): array
    {
        $cases = [
            'quero contratar um motoboy' => false, 'vou contratar mais um funcionário' => false,
            'preciso contratar garçom, quero contratar um garçom pro fim de semana' => false,
            'quero sim contratar' => true, 'quero fechar com vocês' => true, 'vamos fechar' => true, 'quiero contratar' => true,
        ];

        return array_combine(array_keys($cases), array_map(fn ($t, $b) => [$t, $b], array_keys($cases), $cases));
    }
}

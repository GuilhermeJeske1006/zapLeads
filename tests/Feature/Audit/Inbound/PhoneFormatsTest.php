<?php

namespace Tests\Feature\Audit\Inbound;

use App\Support\Phone;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PhoneFormatsTest extends TestCase
{
    #[DataProvider('formats')]
    public function test_number_is_found(string $text, array $expected): void
    {
        $this->assertSame($expected, array_values(Phone::findIn($text, 'BR')));
    }

    public static function formats(): array
    {
        return [
            'WhatsApp copied (bidi marks, U+2011)' => ["\u{202A}+55 47 99691\u{2011}8841\u{202C}", ['+5547996918841']],
            'en dash' => ["47 99691\u{2013}8841", ['+5547996918841']],
            'two numbers separated by a space' => ['47 99691-8841 47 98888-1234', ['+5547996918841', '+5547988881234']],
        ];
    }
}

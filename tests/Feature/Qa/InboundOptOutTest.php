<?php

namespace Tests\Feature\Qa;

use App\Services\AIService;
use App\Services\OptOutDetector;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Restaurant staff talk about orders going out; and they ask to stop in their own words. */
class InboundOptOutTest extends TestCase
{
    /** Two words with a term that are not a command: the classifier decides, not the word list. */
    #[DataProvider('kitchenTalk')]
    public function test_two_word_talk_is_not_blocked_without_the_classifier(string $text): void
    {
        $this->mock(AIService::class, fn (MockInterface $ai) => $ai
            ->shouldReceive('classificarRespostaProspeccao')->once()->andReturn('other'));

        $this->assertNull(app(OptOutDetector::class)->kind($text));
    }

    public static function kitchenTalk(): array
    {
        return [['vou sair'], ['já sair'], ['vai sair'], ['vai parar'], ['sem parar']];
    }

    #[DataProvider('commands')]
    public function test_a_bare_command_still_needs_no_classifier(string $text): void
    {
        $this->mock(AIService::class, fn (MockInterface $ai) => $ai->shouldNotReceive('classificarRespostaProspeccao'));

        $this->assertNotNull(app(OptOutDetector::class)->kind($text));
    }

    public static function commands(): array
    {
        return [
            ['sair'], ['SAIR!'], ['pode parar'], ['quero sair'], ['pare agora'], ['pode cancelar'], ['cancelar tudo'],
            ['me remove'], ['não quero'], ['me exclui'],
        ];
    }

    /** The product owner's call: a plain "not interested" is thanked and closed, the number is not blocked. */
    #[DataProvider('politeNo')]
    public function test_not_interested_does_not_block_the_number(string $text): void
    {
        $this->mock(AIService::class, fn (MockInterface $ai) => $ai->shouldNotReceive('classificarRespostaProspeccao'));

        $this->assertNull(app(OptOutDetector::class)->kind($text));
    }

    public static function politeNo(): array
    {
        return [['sem interesse'], ['não temos interesse'], ['obrigado mas sem interesse']];
    }

    #[DataProvider('ownWords')]
    public function test_requests_in_their_own_words_reach_the_classifier(string $text, string $kind): void
    {
        $this->mock(AIService::class, fn (MockInterface $ai) => $ai
            ->shouldReceive('classificarRespostaProspeccao')->once()->andReturn('opt_out'));

        $this->assertSame($kind, app(OptOutDetector::class)->kind($text));
    }

    public static function ownWords(): array
    {
        return [
            ['não manda mais mensagem', OptOutDetector::STOP_ALL],
            ['nao me manda mais nada', OptOutDetector::STOP_ALL],
            ['não me chama mais nesse número', OptOutDetector::STOP_ALL],
            ['tira meu número daí', OptOutDetector::STOP_ALL],
            ['apaga meu numero por favor', OptOutDetector::STOP_ALL],
        ];
    }
}

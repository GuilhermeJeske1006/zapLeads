<?php

namespace Tests\Feature\Qa;

use App\Services\AIService;
use App\Services\ContactIdentityService;
use App\Services\OptOutDetector;
use App\Services\Prospecting\ProspectingHandoff;
use App\Services\Prospecting\ReplyCleanup;
use App\Support\AutomaticReply;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClassConstant;
use ReflectionMethod;
use Tests\TestCase;

/** Real prospects the first version of the sales-flow fixes would have blocked or ignored. */
class ReviewRegressionTest extends TestCase
{
    #[DataProvider('notStops')]
    public function test_talk_about_their_own_operation_is_left_to_the_model(string $text): void
    {
        $ai = Mockery::mock(AIService::class);
        $ai->shouldReceive('classificarRespostaProspeccao')->andReturn('outro');

        $this->assertNull((new OptOutDetector($ai))->kind($text));
        $this->assertFalse(OptOutDetector::asksErasure($text));
    }

    public static function notStops(): array
    {
        return [['Quero excluir meu cadastro do iFood'], ['tenho que excluir meus dados do sistema antigo'],
            ['vocês conseguem remover meus dados do outro sistema'], ['chega'], ['para aí']];
    }

    #[DataProvider('stops')]
    public function test_plain_stops_still_block_without_the_model(string $text): void
    {
        $ai = Mockery::mock(AIService::class);
        $ai->shouldNotReceive('classificarRespostaProspeccao');

        $this->assertSame(OptOutDetector::STOP_ALL, (new OptOutDetector($ai))->kind($text));
    }

    public static function stops(): array
    {
        return [['Para!'], ['Chega!'], ['apaga meus dados'], ['quero que apaguem meus dados do sistema de vocês']];
    }

    #[DataProvider('numbers')]
    public function test_who_denies_the_number(string $text, bool $denies): void
    {
        $method = new ReflectionMethod(ContactIdentityService::class, 'deniesTheNumber');
        $normalize = new ReflectionMethod(ContactIdentityService::class, 'normalize');

        $this->assertSame($denies, $method->invoke(null, $normalize->invoke(null, $text)));
    }

    public static function numbers(): array
    {
        return [
            ['foi um engano e a pizza voltou', false],
            ['Aqui não é restaurante, é delivery de marmita', false],
            ['aqui não é empresa não, sou MEI', false],
            ['esse número não é do restaurante, é o meu pessoal, pode falar', false],
            ['número errado, não sou cliente de vocês', true],
            ['ligou errado, não trabalho com sistema', true],
            ['aqui não é pizzaria, é residência', true],
            ['é engano', true],
        ];
    }

    public function test_a_person_speaking_to_us_is_not_an_automatic_message(): void
    {
        foreach (['Obrigado pelo contato, em instantes falo com você', 'no momento estamos fechados, amanhã te respondo', 'Não sou atendente virtual, sou o dono'] as $text) {
            $this->assertFalse(AutomaticReply::is($text), $text);
        }
    }

    #[DataProvider('waitingTalk')]
    public function test_refusing_one_item_while_waiting_is_not_giving_up(string $text, bool $refusal): void
    {
        $const = fn (string $name) => (new ReflectionClassConstant(ProspectingHandoff::class, $name))->getValue();

        $this->assertSame($refusal, preg_match($const('REFUSAL'), $text) && !preg_match($const('STILL_BUYING'), $text));
    }

    public static function waitingTalk(): array
    {
        return [
            ['sem interesse em totem, so quero saber do pdv', false],
            ['nao tenho interesse no fiscal, quanto fica so o pdv', false],
            ['deixa pra la o totem, fecha so o basico', false],
            ['nao precisa mais de maquininha, so o sistema', false],
            ['nao quero isso de pagar comissao', false],
            ['nao tenho interesse, obrigado', true],
            ['nao tenho mais interesse no sistema de voces', true],
            ['deixa quieto', true],
            ['nao quero mais', true],
            ['desisti', true],
        ];
    }

    public function test_answers_about_the_products_data_are_kept(): void
    {
        foreach (['Sim, o backup dos dados é automático.', 'Cuidamos dos dados dos seus clientes conforme a LGPD.'] as $text) {
            $this->assertSame($text, ReplyCleanup::withoutDataTalk($text));
        }
        $this->assertTrue(ReplyCleanup::talksOfData('Isso não consta nos dados que tenho.'));
    }
}

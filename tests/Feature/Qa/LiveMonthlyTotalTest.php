<?php

namespace Tests\Feature\Qa;

use App\Services\Prospecting\OutreachMessageValidator;
use Tests\TestCase;

/** Real Claude: "plano R$99 + PDV R$99 + Garçom R$99, total R$297" was refused twice and ended in a handover. */
class LiveMonthlyTotalTest extends TestCase
{
    private const SOURCES = 'Plano: R$99/mês. PDV: R$99/mês. Fiscal: R$149/mês.';

    private function violations(string $message): array
    {
        return OutreachMessageValidator::violations($message, self::SOURCES, false);
    }

    public function test_a_total_that_adds_up_from_listed_prices_is_accepted(): void
    {
        $this->assertSame([], $this->violations('Plano R$99 + PDV R$99 + Fiscal R$149: total de R$347/mês.'));
    }

    public function test_a_wrong_or_unexplained_total_is_still_refused(): void
    {
        $this->assertContains('number:397', $this->violations('Plano R$99 + PDV R$99: total de R$397/mês.'));
        $this->assertContains('number:297', $this->violations('Com 3 lojas o plano fica R$297/mês.'));
    }
}

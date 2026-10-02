<?php

namespace Tests\Unit;

use App\Support\Trigram;
use PHPUnit\Framework\TestCase;

class TrigramTest extends TestCase
{
    /** Expected values are what Postgres' pg_trgm similarity() returns. */
    public function test_matches_pg_trgm(): void
    {
        $this->assertEqualsWithDelta(0.777778, Trigram::similarity('padaria sao jose', 'padaria s jose'), 0.000001);
        $this->assertEqualsWithDelta(0.56, Trigram::similarity('acougue sao jose', 'jose da silva acougue'), 0.000001);
        $this->assertEqualsWithDelta(0.647059, Trigram::similarity('joao bauer', 'joao bauer filho'), 0.000001);
        $this->assertEqualsWithDelta(0.363636, Trigram::similarity('word', 'two words'), 0.000001);
    }

    public function test_identical_and_unrelated(): void
    {
        $this->assertSame(1.0, Trigram::similarity('joao bauer', 'joao bauer'));
        $this->assertSame(0.0, Trigram::similarity('a', 'b'));
        $this->assertSame(0.0, Trigram::similarity('', 'joao'));
    }
}

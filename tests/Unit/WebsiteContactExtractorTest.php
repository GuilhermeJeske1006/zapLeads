<?php

namespace Tests\Unit;

use App\Services\Enrichment\WebsiteContactExtractor;
use PHPUnit\Framework\TestCase;

class WebsiteContactExtractorTest extends TestCase
{
    public function test_whatsapp_links_written_inside_json_or_url_encoded(): void
    {
        $html = '<script>{"a":"https:\/\/wa.me\/5547996918841","b":"https://api.whatsapp.com/send?phone=5547988887777"}</script>'
            . '<a href="https://l.instagram.com/?u=https%3A%2F%2Fwa.me%2F5547977776666&e=x">Zap</a>';

        $found = WebsiteContactExtractor::extract($html, 'https://beacons.ai/studiobella', 'BR');

        $this->assertEqualsCanonicalizing(['+5547996918841', '+5547988887777', '+5547977776666'], $found['whatsapp']);
    }

    public function test_links_to_bio_pages_and_whatsapp_shorteners(): void
    {
        $html = '<a href="https://linktr.ee/studiobella/">Links</a> <a href="https://www.lnk.bio/bella?utm=1">Bio</a>'
            . ' <a href="https://wa.link/agende">Agende</a> <a href="https://linktr.ee/">Linktree</a>';

        $found = WebsiteContactExtractor::extract($html, 'https://studiobella.com.br', 'BR');

        $this->assertSame(['https://linktr.ee/studiobella', 'https://www.lnk.bio/bella'], $found['bio']);
        $this->assertSame(['https://wa.link/agende'], $found['wa_short']);
    }

    public function test_bio_page_addresses(): void
    {
        $this->assertTrue(WebsiteContactExtractor::isBioPage('https://linktr.ee/studiobella'));
        $this->assertTrue(WebsiteContactExtractor::isBioPage('https://www.beacons.ai/studiobella'));
        $this->assertFalse(WebsiteContactExtractor::isBioPage('https://linktr.ee/'));
        $this->assertFalse(WebsiteContactExtractor::isBioPage('https://studiobella.com.br/links'));
    }
}

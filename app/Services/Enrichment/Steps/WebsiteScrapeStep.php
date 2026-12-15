<?php

namespace App\Services\Enrichment\Steps;

use App\Models\Lead;
use App\Services\Enrichment\EnrichmentContext;
use App\Services\Enrichment\EnrichmentStep;
use App\Services\Enrichment\WebsiteContactExtractor;
use App\Support\Net\RobotsTxt;
use App\Support\Net\SafeHttp;
use Illuminate\Support\Facades\Log;

/**
 * Reads up to 4 pages of the lead's own site (home + contact/about pages), respecting robots.txt.
 * A wa.me link there is the strongest WhatsApp evidence there is: the business published it.
 * A link-in-bio page (given as the site or linked from it) is read once, and up to 2 WhatsApp
 * shorteners (wa.link) are resolved. Pages behind a login (Instagram, Facebook) are never read.
 */
class WebsiteScrapeStep implements EnrichmentStep
{
    private const MAX_PAGES = 4;

    private const MAX_SHORTENERS = 2;

    private const BIO = 'linktree';

    private const PAGE_HINTS = '#/(contato|contact|fale-conosco|faleconosco|sobre|quem-somos|about)#i';

    private const GUESSED_PATHS = ['/contato', '/fale-conosco', '/sobre', '/quem-somos', '/contact'];

    private const ABOUT_PAGES = '#/(sobre|quem-somos|about)#i';

    /** @var array<string, RobotsTxt> by origin */
    private array $robots = [];

    public function __construct(
        private readonly SafeHttp $http,
    ) {}

    public function run(Lead $lead, EnrichmentContext $ctx): void
    {
        $site = trim((string) $lead->website);
        if ($site === '') {
            $ctx->recordStep('skipped', 'no_website');

            return;
        }
        // "studiobella.com.br" typed without a scheme; other schemes are refused by SafeHttp.
        if (! str_contains($site, '://')) {
            $site = 'https://'.$site;
        }

        // Google listings often give the WhatsApp link or a social profile as the "site".
        $sitePlatforms = WebsiteContactExtractor::detectPlatforms($site);
        if ($sitePlatforms !== []) {
            $this->recordPlatforms($lead, $sitePlatforms);
        }
        if ($this->collectFromAddress($lead, $ctx, $site)) {
            return;
        }

        // A link-in-bio page has no contact pages to look for: just that page.
        if (WebsiteContactExtractor::isBioPage($site)) {
            $found = $this->readBioPage($lead, $ctx, $site);
            if ($found === null) {
                $ctx->recordStep('unavailable', 'website_unreachable', 'website');
            }
            $this->setCnpj($lead, $found ?? []);

            return;
        }

        $signalsBefore = count($ctx->signals);
        $home = $this->fetch($site, $ctx);
        if ($home === null) {
            if (count($ctx->signals) === $signalsBefore) {
                $ctx->recordStep('unavailable', 'website_unreachable', 'website');
            }

            return;
        }

        $homeFound = WebsiteContactExtractor::extract($home['body'], $home['url'], $ctx->region);
        $pages = [[$home['url'], $homeFound]];

        foreach ($this->candidatePages($home['url'], $homeFound['links']) as $url) {
            if (count($pages) >= self::MAX_PAGES) {
                break;
            }
            if ($page = $this->fetch($url, $ctx)) {
                $pages[] = [$page['url'], WebsiteContactExtractor::extract($page['body'], $page['url'], $ctx->region)];
            }
        }

        $about = null;
        $cnpjs = $bio = $shorteners = $platforms = [];
        foreach ($pages as [$pageUrl, $found]) {
            $this->collect($ctx, $found, $pageUrl);
            array_push($cnpjs, ...$found['cnpjs']);
            array_push($bio, ...$found['bio']);
            array_push($shorteners, ...$found['wa_short']);
            array_push($platforms, ...($found['platforms'] ?? []));

            if ($about === null && preg_match(self::ABOUT_PAGES, (string) parse_url($pageUrl, PHP_URL_PATH)) && $found['text'] !== '') {
                $about = mb_substr($found['text'], 0, 1500);
            }
        }

        if ($about !== null) {
            $lead->dossie = [...($lead->dossie ?? []), 'sobre' => $about];
        }
        if ($platforms !== []) {
            $this->recordPlatforms($lead, $platforms);
        }

        // The first bio page that can be read (linktr.ee shuts bots out; another may not).
        foreach (array_slice(array_unique($bio), 0, 2) as $url) {
            if (($found = $this->readBioPage($lead, $ctx, $url)) !== null) {
                array_push($cnpjs, ...$found);
                break;
            }
        }
        foreach (array_slice(array_unique($shorteners), 0, self::MAX_SHORTENERS) as $url) {
            $this->fetch($url, $ctx);   // only its redirect matters: fetch() records a WhatsApp target
        }

        $this->setCnpj($lead, $cnpjs);
    }

    /** Only what the site says; CnpjMatchStep confirms it in the registry. */
    private function setCnpj(Lead $lead, array $cnpjs): void
    {
        if ($cnpjs !== []) {
            $lead->cnpj_site = $cnpjs[0];
        }
    }

    /** @param list<string> $platforms */
    private function recordPlatforms(Lead $lead, array $platforms): void
    {
        $existing = is_array($lead->dossie['canais_detectados'] ?? null) ? $lead->dossie['canais_detectados'] : [];
        $merged = array_values(array_unique(array_merge($existing, $platforms)));
        if ($merged !== []) {
            $lead->dossie = [...($lead->dossie ?? []), 'canais_detectados' => $merged];
        }
    }

    /**
     * A link-in-bio page: its WhatsApp links and phones count as the business's own (origem
     * "linktree"), and its wa.link shorteners are resolved.
     *
     * @return list<string>|null the CNPJs on it; null when the page couldn't be read
     */
    private function readBioPage(Lead $lead, EnrichmentContext $ctx, string $url): ?array
    {
        $page = $this->fetch($url, $ctx, self::BIO);
        if ($page === null) {
            return null;
        }

        $found = WebsiteContactExtractor::extract($page['body'], $page['url'], $ctx->region);
        $this->collect($ctx, $found, $page['url'], bio: true);
        if (($found['platforms'] ?? []) !== []) {
            $this->recordPlatforms($lead, $found['platforms']);
        }

        foreach (array_slice($found['wa_short'], 0, self::MAX_SHORTENERS) as $short) {
            $this->fetch($short, $ctx, self::BIO);
        }

        return $found['cnpjs'];
    }

    /**
     * True when the address is itself a WhatsApp link or a social profile: nothing to read there,
     * and Instagram/Facebook pages are never scraped (their terms forbid it).
     */
    private function collectFromAddress(Lead $lead, EnrichmentContext $ctx, string $site): bool
    {
        $host = strtolower((string) parse_url($site, PHP_URL_HOST));
        $where = mb_substr($site, 0, 200);

        if ($numbers = WebsiteContactExtractor::whatsappLinks($site, $ctx->region)) {
            foreach ($numbers as $e164) {
                $ctx->addPhone($e164, 'website_wa_link', whatsapp: true, evidencia: "link de WhatsApp informado como site ({$where})");
            }

            return true;
        }

        if (preg_match('/(^|\.)instagram\.com$/', $host)) {
            if ($handle = WebsiteContactExtractor::instagramHandle($site)) {
                $ctx->add('instagram', $handle, $lead->external_source ?: 'google_places', "perfil informado como site ({$where})");
            }

            return true;
        }

        if (preg_match('/(^|\.)(facebook\.com|fb\.com)$/', $host)) {
            $ctx->add('facebook', strtok($site, '?'), $lead->external_source ?: 'google_places', 'perfil informado como site');

            return true;
        }

        return false;
    }

    /** $bio: a link-in-bio page, whose phones all get the origem "linktree". */
    private function collect(EnrichmentContext $ctx, array $found, string $url, bool $bio = false): void
    {
        $where = ($bio ? 'página de links ' : '').mb_substr($url, 0, 200);

        foreach ($found['whatsapp'] as $e164) {
            $ctx->addPhone($e164, $bio ? self::BIO : 'website_wa_link', whatsapp: true, evidencia: "link de WhatsApp em {$where}");
        }
        foreach ($found['whatsapp_text'] as $raw) {
            $ctx->addPhone($raw, $bio ? self::BIO : 'website_wa_text', whatsapp: true, evidencia: "\"WhatsApp\" no texto de {$where}");
        }
        foreach ($found['tel'] as $raw) {
            $ctx->addPhone($raw, $bio ? self::BIO : 'website_tel', evidencia: "link tel: em {$where}");
        }
        foreach ($found['emails'] as $email) {
            $ctx->add('email', $email, 'website', $where);
        }
        foreach ($found['instagram'] as $handle) {
            $ctx->add('instagram', $handle, 'website', $where);
        }
        foreach ($found['facebook'] as $profile) {
            $ctx->add('facebook', $profile, 'website', $where);
        }
    }

    /** Contact/about pages linked from the home page first, then the usual paths. */
    private function candidatePages(string $homeUrl, array $links): array
    {
        $origin = self::origin($homeUrl);
        $linked = array_filter($links, fn (string $link) => preg_match(self::PAGE_HINTS, (string) parse_url($link, PHP_URL_PATH)));
        $guessed = array_map(fn (string $path) => $origin.$path, self::GUESSED_PATHS);

        $urls = [];
        foreach ([...$linked, ...$guessed] as $url) {
            $key = rtrim(strtok($url, '?'), '/');
            if ($key !== rtrim($homeUrl, '/')) {
                $urls[$key] = $url;
            }
        }

        return array_values($urls);
    }

    /**
     * An HTML page robots.txt lets us read. Every redirect hop is checked against its own host's
     * robots.txt before it is followed; one that leads to a WhatsApp link (wa.link and other
     * shorteners) is recorded and not followed.
     *
     * @return array{url: string, status: int, body: string, content_type: string}|null
     */
    private function fetch(string $url, EnrichmentContext $ctx, string $origem = 'website_wa_link'): ?array
    {
        if (! $this->allowed($url)) {
            Log::info('Page not read: robots.txt disallows it', ['lead_id' => $ctx->lead->id, 'url' => $url]);

            return null;
        }

        $page = $this->http->get($url, follow: function (string $next) use ($ctx, $url, $origem): bool {
            if ($numbers = WebsiteContactExtractor::whatsappLinks($next, $ctx->region)) {
                foreach ($numbers as $e164) {
                    $ctx->addPhone($e164, $origem, whatsapp: true, evidencia: mb_substr("{$url} redireciona para o WhatsApp", 0, 255));
                }

                return false;
            }

            return $this->allowed($next);
        });

        if ($page !== null && in_array($page['status'], [403, 429], true)) {
            // A bot block (Cloudflare and the like): never worked around.
            Log::info('Page not read: the server refuses bots', ['lead_id' => $ctx->lead->id, 'url' => $url, 'status' => $page['status']]);
        }
        if ($page === null || $page['status'] >= 400 || $page['body'] === '') {
            return null;
        }

        return $page['content_type'] === '' || str_contains(strtolower($page['content_type']), 'html') ? $page : null;
    }

    private function allowed(string $url): bool
    {
        return $this->robotsFor(self::origin($url))->allows((string) (parse_url($url, PHP_URL_PATH) ?: '/'));
    }

    private function robotsFor(string $origin): RobotsTxt
    {
        if (! isset($this->robots[$origin])) {
            $file = $this->http->get($origin.'/robots.txt', 5);
            $content = $file !== null && $file['status'] === 200 ? $file['body'] : '';
            $this->robots[$origin] = RobotsTxt::parse($content, SafeHttp::AGENT);
        }

        return $this->robots[$origin];
    }

    private static function origin(string $url): string
    {
        $parts = parse_url($url);

        return strtolower($parts['scheme'] ?? 'https').'://'.strtolower($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');
    }
}

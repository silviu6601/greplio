<?php

namespace App\Services\ProfileAudit;

use Closure;
use DOMDocument;
use DOMXPath;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Symfony\Component\HttpFoundation\IpUtils;
use Throwable;

/**
 * Reads a business website, which is an address a stranger controls. Every request, redirects
 * included, goes only to an address that was checked and is pinned for that connection.
 */
class ControlledWebsiteCollector
{
    /** Ranges PHP's filters accept that still must not be contacted: multicast, translation and tunnel prefixes. */
    private const BLOCKED_RANGES = [
        '0.0.0.0/8', '100.64.0.0/10', '192.0.0.0/24', '198.18.0.0/15', '224.0.0.0/4',
        '::/96', '::ffff:0:0/96', '64:ff9b::/96', '64:ff9b:1::/48', '2001::/32', '2002::/16', 'ff00::/8',
        '3fff::/20', '192.88.99.0/24', '168.63.129.16/32',
    ];

    private ?int $maxBytes = null;

    private ?int $textLimit = null;

    /**
     * One page, for research on an approved source. The same address, redirect and robots rules apply.
     *
     * @return array<string, mixed>|null
     */
    public function readPage(string $url, int $maxBytes, int $textLimit): ?array
    {
        if (app()->runningUnitTests() && ! config('profile_audit.website.allow_in_tests', false)) {
            return null;
        }

        $validated = $this->validateUrl($url);

        if (! $validated['valid']) {
            return null;
        }

        [$this->maxBytes, $this->textLimit] = [$maxBytes, $textLimit];
        try {
            $page = $this->validatedUrl($validated);
            $robots = $this->robotsRules($page);

            return $this->disallowedByRobots($page, $robots) ? null : $this->fetchPage($page, $page, $robots);
        } finally {
            [$this->maxBytes, $this->textLimit] = [null, null];
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function collect(?string $website): array
    {
        if (! config('profile_audit.website.enabled', true)) {
            return $this->unavailable('disabled', 'Website evidence collection is disabled.');
        }

        if (app()->runningUnitTests() && ! config('profile_audit.website.allow_in_tests', false)) {
            return $this->unavailable('disabled_for_test', 'Website evidence collection requires an explicit test fake.');
        }

        if (blank($website)) {
            return $this->unavailable('not_configured', 'No business website was available.');
        }

        $validated = $this->validateUrl($website);

        if (! $validated['valid']) {
            return $this->unavailable((string) $validated['state'], (string) $validated['reason']);
        }

        $homepage = $this->validatedUrl($validated);
        $robots = $this->robotsRules($homepage);
        $queue = [$homepage];
        $visited = [];
        $pages = [];
        $maxPages = max(1, min(8, (int) config('profile_audit.website.max_pages', 5)));

        while ($queue !== [] && count($pages) < $maxPages) {
            $url = array_shift($queue);

            if (! is_string($url) || isset($visited[$url]) || $this->disallowedByRobots($url, $robots)) {
                continue;
            }

            $visited[$url] = true;
            $page = $this->fetchPage($url, $homepage, $robots);

            if ($page === null) {
                continue;
            }

            $pages[] = $page;

            if ($url === $homepage) {
                foreach ($this->candidateLinks($page, $homepage, $maxPages * 2) as $link) {
                    if (! isset($visited[$link])) {
                        $queue[] = $link;
                    }
                }
            }
        }

        if ($pages === []) {
            return $this->unavailable('unavailable', 'The business website could not be read safely.');
        }

        return [
            'status' => 'available',
            'url' => $homepage,
            'pages' => $pages,
            'page_count' => count($pages),
            'observed_at' => now()->toIso8601String(),
            'fresh_until' => now()->addDays(7)->toIso8601String(),
            'limitations' => [
                'Website text is public marketing evidence, not proof that a service is currently available.',
                'Only a small set of same-site pages is collected.',
            ],
        ];
    }

    /**
     * @return array{valid: bool, url?: string, host?: string, port?: int, addresses?: array<int, string>, state?: string, reason?: string}
     */
    public function validateUrl(string $url): array
    {
        $parts = parse_url(trim($url));

        if (! is_array($parts)
            || ! in_array(mb_strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || blank($parts['host'] ?? null)
            || isset($parts['user'])
            || isset($parts['pass'])) {
            return ['valid' => false, 'state' => 'rejected', 'reason' => 'The website URL is not a supported public HTTP(S) URL.'];
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : null;

        if ($port !== null && ! in_array($port, [80, 443], true)) {
            return ['valid' => false, 'state' => 'rejected', 'reason' => 'The website uses an unsupported port.'];
        }

        $host = mb_strtolower(rtrim((string) $parts['host'], '.'));

        if ($host === 'localhost'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')
            || str_ends_with($host, '.test')
            || str_ends_with($host, '.example')
            || str_ends_with($host, '.invalid')) {
            return ['valid' => false, 'state' => 'not_fetchable', 'reason' => 'The website host is reserved or internal.'];
        }

        $scheme = mb_strtolower((string) $parts['scheme']);
        $literal = trim($host, '[]');
        $isAddress = filter_var($literal, FILTER_VALIDATE_IP) !== false;
        $name = $isAddress || ! function_exists('idn_to_ascii') ? $host : (idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $host);
        $addresses = $isAddress ? [$literal] : $this->resolve($name);

        if ($addresses === []) {
            return ['valid' => false, 'state' => 'not_fetchable', 'reason' => 'The website address could not be found.'];
        }

        foreach ($addresses as $address) {
            if (! $this->isPublicAddress($address)) {
                return ['valid' => false, 'state' => 'rejected', 'reason' => 'The website resolves to a private or reserved address.'];
            }
        }

        $path = (string) ($parts['path'] ?? '/');
        $query = isset($parts['query']) ? '?'.$parts['query'] : '';

        return [
            'valid' => true,
            'url' => $scheme.'://'.$name.($port ? ':'.$port : '').($path ?: '/').$query,
            'host' => $name,
            'port' => $port ?? ($scheme === 'https' ? 443 : 80),
            'addresses' => $addresses,
        ];
    }

    private function isPublicAddress(string $address): bool
    {
        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE) !== false
            && ! IpUtils::checkIp($address, self::BLOCKED_RANGES)
            // Public IPv6 addresses are all in one block; anything else is special use.
            && (! str_contains($address, ':') || IpUtils::checkIp($address, '2000::/3'));
    }

    /**
     * @return array<int, string>
     */
    protected function resolve(string $host): array
    {
        if (preg_match('/^[a-z0-9_-]+(\.[a-z0-9_-]+)+$/', $host) !== 1) {
            return [];
        }

        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
        $addresses = collect($records)
            ->flatMap(fn (array $record): array => array_values(array_filter([
                $record['ip'] ?? null,
                $record['ipv6'] ?? null,
            ])))
            ->unique()
            ->values()
            ->all();

        // Some CNAME answers only come through the system resolver. A numeric shorthand is not a name.
        return $addresses !== [] || preg_match('/\.[a-z]/', $host) !== 1 ? $addresses : (@gethostbynamel($host) ?: []);
    }

    /**
     * @return array<int, string>
     */
    private function robotsRules(string $homepage): array
    {
        $parts = parse_url($homepage);
        $robotsUrl = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '').'/robots.txt';
        $response = $this->request($robotsUrl);

        if (! $response instanceof Response || ! $response->successful()) {
            return [];
        }

        $body = mb_substr($response->body(), 0, 50000);
        // Rules belong to the group of user-agent lines above them; our own group wins over "*".
        $groups = [];
        $agents = [];
        $named = false;

        foreach (preg_split('/\R/', $body) ?: [] as $line) {
            $line = trim((string) preg_replace('/#.*$/', '', $line));

            if ($line === '' || ! str_contains($line, ':')) {
                continue;
            }

            [$key, $value] = array_map('trim', explode(':', $line, 2));
            $key = mb_strtolower($key);

            if ($key === 'user-agent') {
                $agents = $named ? $agents : [];
                $agents[] = mb_strtolower($value);
                $named = true;

                continue;
            }
            $named = false;

            foreach ($agents as $agent) {
                $groups[$agent] ??= [];
                if ($key === 'disallow' && $value !== '') {
                    $groups[$agent][] = $value;
                }
            }
        }

        return $groups['greplioprofileaudit'] ?? $groups['*'] ?? [];
    }

    /**
     * @param  array<int, string>  $rules
     */
    private function disallowedByRobots(string $url, array $rules): bool
    {
        $path = (string) (parse_url($url, PHP_URL_PATH) ?: '/');

        return collect($rules)->contains(function (string $rule) use ($path): bool {
            if ($rule === '/') {
                return true;
            }

            $rule = rtrim($rule, '*');

            return $rule !== '' && str_starts_with($path, $rule);
        });
    }

    /**
     * @param  array<int, string>  $robots
     * @return array<string, mixed>|null
     */
    private function fetchPage(string $url, string $homepage, array $robots): ?array
    {
        $site = fn (string $address): string => (string) preg_replace('/^www\./', '', mb_strtolower((string) parse_url($address, PHP_URL_HOST)));
        // A redirect may not leave the business's site or enter a part it closed to readers.
        $response = $this->request($url, fn (string $next): bool => $site($next) === $site($homepage) && ! $this->disallowedByRobots($next, $robots));

        if (! $response instanceof Response || ! $response->successful()) {
            return null;
        }

        if (($this->maxBytes ?? (int) config('profile_audit.website.max_response_bytes', 200000)) < strlen($response->body())) {
            return null;
        }

        $contentType = mb_strtolower((string) $response->header('Content-Type'));

        if ($contentType !== '' && ! str_contains($contentType, 'text/html') && ! str_contains($contentType, 'application/xhtml')) {
            return null;
        }

        $extracted = $this->extract($response->body());

        if ($extracted['text'] === '') {
            return null;
        }

        $evidenceKey = 'website.'.substr(hash('sha256', $url), 0, 16);

        return [
            ...$extracted,
            'url' => $url,
            'evidence_key' => $evidenceKey,
            'content_hash' => hash('sha256', $response->body()),
            'observed_at' => now()->toIso8601String(),
            'fresh_until' => now()->addDays(7)->toIso8601String(),
            'source_class' => 'business_website',
        ];
    }

    private function request(string $url, ?Closure $allowed = null): ?Response
    {
        $current = $url;

        for ($redirects = 0; $redirects <= max(0, (int) config('profile_audit.website.max_redirects', 2)); $redirects++) {
            $validation = $this->validateUrl($current);

            if (! $validation['valid']) {
                return null;
            }

            try {
                $response = $this->send($validation);
            } catch (Throwable) {
                return null;
            }

            if (! $response->redirect()) {
                return $response;
            }

            $location = trim((string) $response->header('Location'));

            if ($location === '') {
                return null;
            }

            $current = $this->absoluteUrl($current, $location);
            $validated = $this->validateUrl($current);

            if (! $validated['valid'] || ($allowed !== null && ! $allowed($current))) {
                return null;
            }
        }

        return null;
    }

    /**
     * @param  array{url: string, host: string, port: int, addresses: array<int, string>}  $target
     */
    private function send(array $target): Response
    {
        $limit = $this->maxBytes ?? (int) config('profile_audit.website.max_response_bytes', 200000);
        // The connection uses the checked addresses, so a second DNS answer cannot move it elsewhere.
        $pinned = array_map(fn (string $address): string => str_contains($address, ':') ? '['.$address.']' : $address, $target['addresses']);
        $curl = [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            // A non-zero answer stops the download itself; an exception from a callback only surfaces afterwards.
            CURLOPT_NOPROGRESS => false,
            CURLOPT_XFERINFOFUNCTION => fn ($handle, $total, $downloaded): int => $downloaded > $limit ? 1 : 0,
        ];

        if (filter_var(trim($target['host'], '[]'), FILTER_VALIDATE_IP) === false) {
            $curl[CURLOPT_RESOLVE] = [$target['host'].':'.$target['port'].':'.implode(',', $pinned)];
        }

        $response = Http::withHeaders([
            'Accept' => 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.1',
            'Accept-Encoding' => 'identity',
            'User-Agent' => 'GreplioProfileAudit/1.0',
        ])
            ->timeout(max(1, (int) config('profile_audit.website.timeout', 12)))
            ->connectTimeout(max(1, (int) config('profile_audit.website.connect_timeout', 4)))
            ->withoutRedirecting()
            ->withOptions([
                // A proxy would resolve the name itself.
                'proxy' => '',
                'curl' => $curl,
                'decode_content' => false,
            ])
            ->get($target['url']);

        $contacted = (string) ($response->handlerStats()['primary_ip'] ?? '');

        if ($contacted !== '' && ! $this->isPublicAddress($contacted)) {
            throw new RuntimeException('The website connection reached a private address.');
        }

        return $response;
    }

    /**
     * @return array{title: string, headings: array<int, string>, text: string, links: array<int, string>}
     */
    private function extract(string $html): array
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new DOMXPath($document);

        foreach ($xpath->query('//script|//style|//noscript|//svg|//template') ?: [] as $node) {
            $node->parentNode?->removeChild($node);
        }

        $title = trim((string) ($xpath->evaluate('string(//title[1])') ?: ''));
        $headings = [];

        foreach ($xpath->query('//h1|//h2|//h3') ?: [] as $heading) {
            $value = trim((string) preg_replace('/\s+/u', ' ', $heading->textContent));

            if ($value !== '') {
                $headings[] = mb_substr($value, 0, 240);
            }
        }

        $links = [];

        foreach ($xpath->query('//a[@href]') ?: [] as $anchor) {
            $links[] = trim((string) $anchor->getAttribute('href'));
        }

        $text = trim((string) preg_replace('/\s+/u', ' ', $document->textContent));

        return [
            'title' => mb_substr($title, 0, 240),
            'headings' => array_values(array_unique(array_slice($headings, 0, 30))),
            'text' => mb_substr($text, 0, max(500, $this->textLimit ?? (int) config('profile_audit.website.text_limit', 3500))),
            'links' => array_values(array_unique(array_slice($links, 0, 200))),
        ];
    }

    /**
     * @param  array<string, mixed>  $page
     * @return array<int, string>
     */
    private function candidateLinks(array $page, string $homepage, int $limit): array
    {
        $keywords = ['service', 'product', 'menu', 'about', 'contact', 'hour', 'location', 'book', 'appointment', 'faq', 'team'];
        $homeParts = parse_url($homepage);
        $homeHost = mb_strtolower((string) ($homeParts['host'] ?? ''));
        $links = [];

        foreach ((array) ($page['links'] ?? []) as $href) {
            $absolute = $this->absoluteUrl($homepage, (string) $href);
            $parts = parse_url($absolute);

            if (! is_array($parts)
                || mb_strtolower((string) ($parts['host'] ?? '')) !== $homeHost
                || ! in_array(mb_strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
                continue;
            }

            $path = mb_strtolower((string) ($parts['path'] ?? '/'));

            if ($path === '/' || ! collect($keywords)->contains(fn (string $keyword): bool => str_contains($path, $keyword))) {
                continue;
            }

            $links[] = $this->validatedUrl($this->validateUrl($absolute));
        }

        return array_values(array_unique(array_slice($links, 0, $limit)));
    }

    private function absoluteUrl(string $base, string $relative): string
    {
        if (preg_match('#^https?://#i', $relative) === 1) {
            return $relative;
        }

        $parts = parse_url($base);
        $root = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '')
            .(isset($parts['port']) ? ':'.$parts['port'] : '');

        if (str_starts_with($relative, '//')) {
            return ($parts['scheme'] ?? 'https').':'.$relative;
        }

        if (str_starts_with($relative, '/')) {
            return $root.$relative;
        }

        $basePath = (string) ($parts['path'] ?? '/');
        $directory = str_ends_with($basePath, '/') ? $basePath : dirname($basePath).'/';

        return $root.rtrim($directory, '/').'/'.ltrim($relative, '/');
    }

    /**
     * @param  array{valid: bool, url?: string, state?: string, reason?: string}  $validation
     */
    private function validatedUrl(array $validation): string
    {
        return (string) ($validation['url'] ?? '');
    }

    /**
     * @return array<string, mixed>
     */
    private function unavailable(string $state, string $reason): array
    {
        return [
            'status' => $state,
            'url' => null,
            'pages' => [],
            'page_count' => 0,
            'observed_at' => now()->toIso8601String(),
            'fresh_until' => now()->addDay()->toIso8601String(),
            'limitations' => [$reason],
        ];
    }
}

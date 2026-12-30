<?php

namespace Tests\Feature;

use App\Services\ProfileAudit\ControlledWebsiteCollector;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WebsiteCollectorSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('profile_audit.website.allow_in_tests', true);
        config()->set('profile_audit.website.enabled', true);
    }

    #[DataProvider('unsafeUrls')]
    public function test_unsafe_destinations_are_never_contacted(string $url): void
    {
        Http::fake();

        $result = $this->collector([])->collect($url);

        $this->assertContains($result['status'], ['rejected', 'not_fetchable']);
        Http::assertNothingSent();
    }

    public static function unsafeUrls(): array
    {
        return array_map(fn (string $url): array => [$url], [
            'loopback' => 'http://127.0.0.1/',
            'ipv6 loopback' => 'http://[::1]/',
            'mapped metadata' => 'http://[::ffff:169.254.169.254]/',
            'cloud metadata' => 'http://169.254.169.254/latest/meta-data/',
            'private' => 'http://10.0.0.5/',
            'carrier nat' => 'http://100.64.0.1/',
            'multicast' => 'http://224.0.0.1/',
            'nat64' => 'http://[64:ff9b::a9fe:a9fe]/',
            'decimal' => 'http://2130706433/',
            'hexadecimal' => 'http://0x7f000001/',
            'shorthand' => 'http://127.1/',
            'unresolvable' => 'https://nowhere-at-all.com/',
            'file scheme' => 'file:///etc/passwd',
            'gopher scheme' => 'gopher://shop.com/',
            'odd port' => 'http://shop.com:6379/',
            'credentials' => 'http://user:secret@shop.com/',
        ]);
    }

    public function test_one_private_answer_rejects_the_whole_host(): void
    {
        Http::fake();

        $result = $this->collector(['shop.com' => ['93.184.216.34', '127.0.0.1']])->collect('https://shop.com/');

        $this->assertSame('rejected', $result['status']);
        Http::assertNothingSent();
    }

    public function test_the_connection_is_pinned_to_the_checked_address(): void
    {
        $seen = [];
        Http::fake(function ($request, array $options) use (&$seen) {
            $seen[$request->url()] = $options;

            return str_ends_with($request->url(), 'robots.txt') ? Http::response('', 404) : $this->page('Dental implants');
        });
        $collector = $this->collector(['shop.com' => ['93.184.216.34']]);

        $this->assertSame('available', $collector->collect('https://shop.com/')['status']);
        // The name is resolved again for each request, but never by the connection itself.
        foreach ($seen as $options) {
            $this->assertSame(['shop.com:443:93.184.216.34'], $options['curl'][CURLOPT_RESOLVE]);
            $this->assertSame('', $options['proxy']);
            $this->assertFalse($options['allow_redirects']);
        }
    }

    public function test_a_rebinding_answer_stops_before_the_next_request(): void
    {
        Http::fake(['*' => $this->page('Teeth whitening', '<a href="/services">Services</a>')]);
        $collector = new class extends ControlledWebsiteCollector
        {
            public int $lookups = 0;

            protected function resolve(string $host): array
            {
                return ++$this->lookups === 1 ? ['93.184.216.34'] : ['169.254.169.254'];
            }
        };

        $this->assertSame('unavailable', $collector->collect('https://shop.com/')['status']);
        Http::assertNothingSent();
    }

    public function test_a_redirect_to_a_private_destination_is_not_followed(): void
    {
        Http::fake(['*' => Http::response('', 302, ['Location' => 'http://internal.shop.com/admin'])]);

        $result = $this->collector(['shop.com' => ['93.184.216.34'], 'internal.shop.com' => ['10.0.0.7']])->collect('https://shop.com/');

        $this->assertSame('unavailable', $result['status']);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'internal.shop.com'));
    }

    public function test_redirect_loops_end_and_bad_responses_are_not_read(): void
    {
        Http::fake([
            'https://loop.com/*' => Http::response('', 302, ['Location' => 'https://loop.com/again']),
            'https://big.com/*' => Http::response(str_repeat('a', 300000), 200, ['Content-Type' => 'text/html']),
            'https://pdf.com/*' => Http::response('%PDF-1.7', 200, ['Content-Type' => 'application/pdf']),
            'https://down.com/*' => Http::response('', 503),
        ]);
        $collector = $this->collector(array_fill_keys(['loop.com', 'big.com', 'pdf.com', 'down.com'], ['93.184.216.34']));

        foreach (['loop.com', 'big.com', 'pdf.com', 'down.com'] as $host) {
            $this->assertSame('unavailable', $collector->collect('https://'.$host.'/')['status'], $host);
        }
        // Three tries at most for the page and for robots.txt: the loop is bounded.
        $this->assertLessThanOrEqual(6, Http::recorded(fn ($request): bool => str_contains($request->url(), 'loop.com'))->count());
    }

    /** @param  array<string, array<int, string>>  $dns */
    private function collector(array $dns): ControlledWebsiteCollector
    {
        return new class($dns) extends ControlledWebsiteCollector
        {
            public function __construct(private readonly array $dns) {}

            protected function resolve(string $host): array
            {
                return $this->dns[$host] ?? [];
            }
        };
    }

    private function page(string $heading, string $extra = ''): mixed
    {
        return Http::response('<html><title>Shop</title><body><h1>'.$heading.'</h1>'.$extra.'</body></html>', 200, ['Content-Type' => 'text/html']);
    }

    public function test_redirects_stay_on_the_site_and_respect_our_robots_group(): void
    {
        config()->set('profile_audit.website.allow_in_tests', true);
        $html = fn (string $text) => Http::response("<title>T</title><p>{$text}</p>", 200, ['Content-Type' => 'text/html']);
        $collect = function (array $fakes): string {
            Http::swap(new Factory);
            Http::fake($fakes);

            return app(ControlledWebsiteCollector::class)->collect('https://93.184.216.34/')['status'];
        };
        $robots = fn (string $body) => Http::response($body, 200);

        $this->assertSame('unavailable', $collect(['https://93.184.216.34/robots.txt' => $robots("User-agent: *\nUser-agent: Googlebot\nDisallow: /"), 'https://93.184.216.34/' => $html('x')]));
        $this->assertSame('unavailable', $collect(['https://93.184.216.34/robots.txt' => $robots("User-agent: GreplioProfileAudit\nDisallow: /"), 'https://93.184.216.34/' => $html('x')]));
        $this->assertSame('unavailable', $collect(['https://93.184.216.34/robots.txt' => $robots("User-agent: *\nDisallow: /private"),
            'https://93.184.216.34/' => Http::response('', 301, ['Location' => '/private/x']), 'https://93.184.216.34/private/x' => $html('secret')]));
        $this->assertSame('unavailable', $collect(['https://93.184.216.34/robots.txt' => $robots(''),
            'https://93.184.216.34/' => Http::response('', 301, ['Location' => 'https://93.184.216.35/']), 'https://93.184.216.35/*' => $html('another business')]));
    }
}

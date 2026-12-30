<?php

namespace App\Services\BusinessTwin;

use App\Models\BusinessFact;
use App\Models\Location;
use App\Services\BusinessManager\BusinessContextService;
use App\Services\ProfileAudit\ControlledWebsiteCollector;

/**
 * What the business's own website says, read with the existing safe collector. It is
 * supporting evidence: a service seen there is a candidate, never a confirmed offering.
 */
class WebsiteEvidenceService
{
    public const FACT = 'public_website_evidence';

    private const SERVICE_PAGES = '/service|treatment|menu|product|offer|servici|tratament/i';

    public function __construct(
        private readonly ControlledWebsiteCollector $collector,
        private readonly BusinessContextService $facts,
        private readonly BusinessIntelligenceContext $context,
    ) {}

    /** Whether the weekly reading is missing, old or of another address. */
    public function due(Location $location): bool
    {
        $website = data_get($this->context->build($location), 'contact.website');
        $current = BusinessFact::query()->whereBelongsTo($location)->where('key', self::FACT)->current()->first();

        return filled($website) && ($current === null || data_get($current->value, 'website') !== $website || $current->fresh_until?->isPast() !== false);
    }

    /** @return string the collector's status */
    public function refresh(Location $location): string
    {
        $view = $this->context->build($location);
        $website = (string) data_get($view, 'contact.website');
        $result = $this->collector->collect($website);

        if (($result['status'] ?? null) !== 'available') {
            // The last reading is kept until it expires.
            return (string) ($result['status'] ?? 'unavailable');
        }
        $pages = collect($result['pages']);
        $text = mb_strtolower($pages->map(fn (array $page): string => $page['title'].' '.implode(' ', $page['headings']).' '.$page['text'])->implode(' '));
        $candidates = [
            ...(array) $view['services']['category_suggestions'], ...(array) $view['services']['publicly_observed'],
            ...(array) $view['services']['configured'], ...(array) $view['services']['owner_confirmed'],
        ];
        $links = $pages->flatMap(fn (array $page): array => $page['links']);
        $path = fn (array $page): string => (string) parse_url($page['url'], PHP_URL_PATH);
        $value = [
            'website' => $website,
            'url' => $result['url'],
            'observed_at' => $result['observed_at'],
            'pages' => $pages->map(fn (array $page): array => ['url' => $page['url'], 'title' => $page['title'], 'observed_at' => $page['observed_at']])->all(),
            'services_mentioned' => array_values(array_unique(array_filter($candidates, fn (string $name): bool => preg_match('/(?<![\p{L}\p{N}])'.preg_quote(mb_strtolower($name), '/').'(?![\p{L}\p{N}])/u', $text) === 1))),
            'service_page_headings' => $pages->filter(fn (array $page): bool => preg_match(self::SERVICE_PAGES, $path($page)) === 1)
                ->flatMap(fn (array $page): array => $page['headings'])->map(fn (string $heading): string => mb_substr($heading, 0, 80))->unique()->take(20)->values()->all(),
            'emails' => $links->filter(fn (string $link): bool => str_starts_with($link, 'mailto:'))->map(fn (string $link): string => explode('?', substr($link, 7))[0])->filter()->unique()->take(3)->values()->all(),
            'phones' => $links->filter(fn (string $link): bool => str_starts_with($link, 'tel:'))->map(fn (string $link): string => substr($link, 4))->unique()->take(3)->values()->all(),
            'booking_links' => $links->filter(fn (string $link): bool => preg_match('#^https?://#i', $link) === 1 && preg_match('/book|appointment|reserv|order|programare/i', $link) === 1)->unique()->take(3)->values()->all(),
            'languages' => [],
        ];
        $this->facts->putFact($location, self::FACT, $value, 'website', BusinessFact::PUBLIC_OBSERVATION, (string) $result['url'], 'Business website', now(), freshUntil: now()->addDays(7));

        return 'available';
    }
}

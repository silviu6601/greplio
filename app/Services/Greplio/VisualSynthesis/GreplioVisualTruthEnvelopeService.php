<?php

namespace App\Services\Greplio\VisualSynthesis;

use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\GoogleContentManagerVisualServices;

/**
 * Step 20D — truth envelope.
 *
 * Decides what can factually be depicted for one post. AI generation may
 * depict category/topic-level generic reality only. Every business-specific
 * visual detail (premises, staff, view, product, signage...) is classified
 * UNSUPPORTED unless it comes from an explicitly approved reference/media
 * workflow, which V1 does not expose for AI images.
 */
final class GreplioVisualTruthEnvelopeService
{
    /**
     * Universal business details that AI generation must never invent.
     *
     * @var array<int, string>
     */
    private const UNIVERSAL_UNSUPPORTED = [
        'actual premises, interior or exterior',
        'actual furniture, layout or venue geometry',
        'actual view or skyline from the business',
        'actual staff, owner, customers, patients or guests',
        'actual dish, drink, product or service appearance',
        'actual treatment room, vehicle inventory, hotel room or property listing',
        'actual signage, branding, logo or readable text',
        'actual seasonal decoration or any identifiable business scene',
    ];

    public function __construct(
        private readonly GoogleContentManagerVisualServices $visualServices,
    ) {}

    public function envelopeFor(
        LocationSeoSuggestion $post,
        ?string $categoryGroup = null,
    ): GreplioVisualTruthEnvelope {
        $resolved = $this->resolveCategory($post, $categoryGroup);
        $group = $resolved['group'];
        $policy = $this->visualServices->verticalPolicy($resolved['primaryCategory']);
        $label = (string) ($policy['label'] ?? $resolved['label']);

        $unsupported = array_values(array_unique(array_merge(
            self::UNIVERSAL_UNSUPPORTED,
            array_map('strval', (array) ($policy['avoid'] ?? [])),
            array_map('strval', (array) ($policy['misrepresentation_risks'] ?? [])),
        )));

        $safeFacts = array_values(array_filter(array_map('strval', (array) ($policy['preferred'] ?? []))));
        if ($safeFacts === []) {
            $safeFacts = ['generic professional lifestyle imagery', 'clean category-appropriate atmosphere'];
        }

        $verified = array_values(array_filter([
            filled($label) ? 'business category: '.$label : null,
            'category-level generic facts only; no approved documentary visual references exist for this run',
        ]));

        $forbidden = array_values(array_unique(array_merge(
            [
                'the image could be reasonably believed to depict the actual business, its premises, staff, menu, product, customer, view or other business-specific reality',
                'documentary photography of the real business or location',
                'before/after or guaranteed-result claims',
                'service/experience claims about exact venues, hours, offers or prices',
            ],
            array_map(fn (string $detail): string => 'depiction of '.$detail, array_map('strval', (array) ($policy['misrepresentation_risks'] ?? []))),
        )));

        return new GreplioVisualTruthEnvelope(
            categoryGroup: $group,
            categoryLabel: $label,
            verifiedBusinessFacts: $verified,
            safeGenericFacts: $safeFacts,
            unsupportedBusinessDetails: $unsupported,
            forbiddenRealityClaims: $forbidden,
            allowedSpecificityLevels: VisualSpecificityLevel::aiAllowedValues(),
            businessRealitySpecificAllowed: false,
            evidenceNote: 'No approved reference/media workflow was active; business-reality-specific AI depiction remains forbidden in V1.',
        );
    }

    /**
     * @return array{primaryCategory: string, group: string, label: string}
     */
    public function resolveCategory(LocationSeoSuggestion $post, ?string $categoryGroup = null): array
    {
        /** @var Location|null $location */
        $location = $post->location;
        $snapshot = $location !== null
            ? BusinessProfileSnapshot::query()
                ->where('tenant_id', $post->tenant_id)
                ->where('location_id', $location->id)
                ->latest('synced_at')
                ->first()
            : null;
        $primary = (string) ($snapshot?->primary_category
            ?: (($snapshot?->additional_categories[0] ?? '') ?: ''));
        $policy = $this->visualServices->verticalPolicy($primary);
        $group = $categoryGroup ?? (string) ($policy['group'] ?? 'general');

        return [
            'primaryCategory' => $primary,
            'group' => $group,
            'label' => (string) ($policy['label'] ?? 'General business'),
        ];
    }
}

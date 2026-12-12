<?php

namespace App\Services\ProfileOptimization;

use App\Models\BusinessAction;
use App\Models\Location;
use App\Models\ProfileSnapshot;
use Illuminate\Support\Collection;

/**
 * One card per profile area: what was found, why it matters, the current value,
 * the complete proposed change and the true state of that change.
 */
class ProfileOpportunityService
{
    /** @var array<string, array{label: string, action: string|null, why: string}> */
    public const AREAS = [
        'description' => ['label' => 'Business description', 'action' => 'update_profile_description', 'why' => 'It tells customers what you offer and why to choose you.'],
        'primary_category' => ['label' => 'Primary category', 'action' => 'update_primary_category', 'why' => 'It decides which searches Google considers you for.'],
        'additional_categories' => ['label' => 'Additional categories', 'action' => 'update_additional_categories', 'why' => 'They describe the other things you genuinely are.'],
        'services' => ['label' => 'Services and descriptions', 'action' => 'update_service_list', 'why' => 'Customers check that you do what they need before calling.'],
        'attributes' => ['label' => 'Attributes', 'action' => 'update_verified_attribute', 'why' => 'Details such as payments or seating help customers decide.'],
        'accessibility' => ['label' => 'Accessibility', 'action' => 'update_verified_attribute', 'why' => 'Some customers cannot visit without knowing this.'],
        'regular_hours' => ['label' => 'Opening hours', 'action' => 'update_regular_hours', 'why' => 'Wrong or missing hours send customers elsewhere.'],
        'special_hours' => ['label' => 'Holiday and special hours', 'action' => 'update_special_hours', 'why' => 'Nobody should arrive on a day you are closed.'],
        'phone' => ['label' => 'Phone number', 'action' => 'update_primary_phone', 'why' => 'It is how many customers contact you.'],
        'website' => ['label' => 'Website', 'action' => 'update_website', 'why' => 'It is where customers check details and book.'],
        'links' => ['label' => 'Booking and ordering links', 'action' => 'update_place_action_link', 'why' => 'A direct link removes a step between finding you and buying.'],
        'photos' => ['label' => 'Photos', 'action' => 'publish_business_photo', 'why' => 'Real, recent photos show customers what to expect.'],
        'service_area' => ['label' => 'Service area', 'action' => null, 'why' => 'It tells customers whether you come to them.'],
        'products' => ['label' => 'Products', 'action' => null, 'why' => 'Showing what you sell helps customers choose you.'],
    ];

    public function __construct(
        private readonly ProfileValueFormatter $formatter,
        private readonly ProfileChangeValidator $validator,
    ) {}

    public function snapshot(Location $location): ?ProfileSnapshot
    {
        return $location->profileSnapshots()
            ->where('provider', 'bundle_social')
            ->where('status', '!=', 'failed')
            ->latest('captured_at')
            ->latest('id')
            ->first();
    }

    /**
     * Attributes Google offers this location as yes/no questions.
     *
     * @return array<string, string> resource name => label
     */
    public function attributeOptions(?ProfileSnapshot $snapshot, bool $accessibility): array
    {
        return collect((array) data_get($snapshot?->normalized, 'available_attributes', []))
            ->filter(fn (mixed $attribute): bool => data_get($attribute, 'valueType') === 'BOOL'
                && ! data_get($attribute, 'deprecated')
                && $this->isAccessibility((array) $attribute) === $accessibility)
            ->mapWithKeys(fn (mixed $attribute): array => [(string) data_get($attribute, 'parent') => (string) (data_get($attribute, 'displayName') ?: data_get($attribute, 'parent'))])
            ->all();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function cards(Location $location): Collection
    {
        $snapshot = $this->snapshot($location);

        if ($snapshot === null) {
            return collect();
        }

        $actions = $location->businessActions()->with('location')->latest('id')->limit(100)->get();
        $names = [...$this->attributeOptions($snapshot, false), ...$this->attributeOptions($snapshot, true)];
        $order = ['ready_for_approval' => 0, 'failed' => 1, 'needs_you' => 2, 'approved' => 3, 'submitted' => 4, 'applying' => 4, 'declined' => 5, 'manual' => 6, 'observed' => 7, 'unavailable' => 8, 'verified' => 9, 'simulated' => 9];

        return collect(self::AREAS)
            ->map(fn (array $area, string $key): array => $this->card($key, $area, $snapshot, $actions, $names))
            ->sortBy(fn (array $card): int => $order[$card['state']] ?? 10)
            ->values();
    }

    /**
     * @param  array{label: string, action: string|null, why: string}  $area
     * @param  Collection<int, BusinessAction>  $actions
     * @param  array<string, string>  $names
     * @return array<string, mixed>
     */
    private function card(string $key, array $area, ProfileSnapshot $snapshot, Collection $actions, array $names): array
    {
        $current = $this->formatter->lines($key, $this->currentValue($key, $snapshot), $names);
        $action = $area['action'] === null ? null : $actions->first(fn (BusinessAction $action): bool => $action->registry_key === $area['action']
            && filled($action->proposed_value)
            && $this->belongsTo($action, $key, $snapshot));
        $proposed = $action === null ? [] : $this->formatter->lines($key, $action->proposed_value, $names);
        $editable = $this->editable($key, $snapshot);
        $state = $this->state($action, $area['action'], $editable, $current);
        $pending = in_array($state, ['ready_for_approval', 'approved'], true);
        $splitShifts = $key === 'regular_hours' && ! $editable;
        $writes = (bool) config('services.profile_optimization.public_write_enabled', false);

        return [
            'key' => $key,
            'label' => $area['label'],
            'why' => $action?->purpose ?: $area['why'],
            'discovered' => match (true) {
                $current !== [] => 'This is on your Google profile now.',
                $key === 'products' => 'Google does not let any connected tool read your product list.',
                ! $editable && $area['action'] !== null => 'Google does not allow this to be changed for your business.',
                default => 'I found nothing here on your Google profile.',
            },
            'current' => $current,
            'proposed' => $proposed,
            'periods' => $key === 'regular_hours'
                ? (array) data_get($pending ? $action?->proposed_value : $this->currentValue($key, $snapshot), 'periods', [])
                : [],
            'action_id' => $action?->getKey(),
            'fingerprint' => $action === null ? null : $this->validator->reviewFingerprint($action),
            'state' => $state,
            'state_label' => [
                'ready_for_approval' => 'Ready for your approval',
                'needs_you' => 'Needs your information',
                'approved' => 'Approved, not yet on Google',
                'applying' => 'Sending to Google',
                'submitted' => 'Awaiting Google review',
                'verified' => 'Applied and verified on Google',
                'simulated' => 'Simulated only, not a live change',
                'failed' => 'Not applied',
                'declined' => 'You declined this',
                'manual' => 'Your part',
                'observed' => 'On your profile',
                'unavailable' => 'Not available for your business',
            ][$state],
            'can_edit' => $editable && $area['action'] !== null && ! in_array($state, ['applying', 'submitted'], true),
            'confirmation' => $state === 'needs_you' ? 'I need the facts from you; I will not guess them.' : null,
            'execution' => match (true) {
                $area['action'] === null => $this->guidance($key),
                $splitShifts => 'Your hours include a break during the day. Please change them in Google for now, so that I do not remove it.',
                ! $editable => 'I cannot change this through Google for your business.',
                $writes => 'After you approve, I send exactly this to Google and read it back to check it.',
                default => 'Publishing to Google is switched off at the moment. Approving records your decision and changes nothing on Google.',
            },
            'verification' => match ($state) {
                'verified' => 'Read back from Google on '.$action?->verified_at?->isoFormat('LL').'.',
                'simulated' => 'Checked against a simulated read-back. Google was not changed.',
                'submitted' => 'Sent, but Google does not show it yet.',
                default => $action?->failure_code === 'reconciliation_required'
                    ? 'I could not confirm the result. Please check your Google profile before trying again.'
                    : $action?->failure_message,
            },
        ];
    }

    private function state(?BusinessAction $action, ?string $actionKey, bool $editable, array $current): string
    {
        if ($actionKey === null) {
            return 'manual';
        }

        if (! $editable) {
            return 'unavailable';
        }

        return match (true) {
            $action === null => $current === [] ? 'needs_you' : 'observed',
            $action->execution_status === 'applied_verified_simulated' => 'simulated',
            $action->status === 'applied_verified' => 'verified',
            $action->status === 'submitted_awaiting_google_review' => 'submitted',
            $action->status === 'applying' => 'applying',
            $action->status === 'approved' => 'approved',
            $action->status === 'awaiting_approval' => 'ready_for_approval',
            $action->status === 'declined' => 'declined',
            default => 'failed',
        };
    }

    private function currentValue(string $key, ProfileSnapshot $snapshot): mixed
    {
        $profile = (array) $snapshot->normalized;
        $attributes = fn (bool $accessibility): array => collect((array) ($profile['current_attributes'] ?? []))
            ->filter(fn (mixed $attribute): bool => $this->isAccessibility(['parent' => data_get($attribute, 'name')]) === $accessibility)
            ->values()
            ->all();

        return match ($key) {
            'description' => $profile['description'] ?? null,
            'primary_category' => $profile['primary_category'] ?? null,
            'additional_categories' => $profile['secondary_categories'] ?? null,
            'services' => $profile['service_items'] ?? null,
            'attributes' => $attributes(false),
            'accessibility' => $attributes(true),
            'regular_hours' => $profile['regular_hours'] ?? null,
            'special_hours' => $profile['special_hours'] ?? null,
            'phone' => $profile['primary_phone'] ?? null,
            'website' => $profile['website'] ?? null,
            'links' => $profile['place_actions'] ?? null,
            'photos' => match ($count = (int) ($profile['media_count'] ?? 0)) {
                0 => null,
                1 => '1 photo on your profile',
                default => $count.' photos on your profile',
            },
            'service_area' => collect((array) data_get($profile, 'service_area.places.placeInfos', []))->pluck('placeName')->implode(', '),
            default => null,
        };
    }

    private function editable(string $key, ProfileSnapshot $snapshot): bool
    {
        $capabilities = (array) $snapshot->capability_matrix;

        return match ($key) {
            'services' => ($capabilities['service_list_editable'] ?? null) === 'available',
            'attributes' => $this->attributeOptions($snapshot, false) !== [],
            'accessibility' => $this->attributeOptions($snapshot, true) !== [],
            'links' => ($capabilities['place_actions'] ?? null) === 'available',
            'photos' => ($capabilities['media'] ?? null) === 'available',
            'products', 'service_area' => false,
            // The hours form holds one opening period per day.
            'regular_hours' => collect((array) data_get($snapshot->normalized, 'regular_hours.periods', []))->duplicates('openDay')->isEmpty(),
            default => true,
        };
    }

    private function belongsTo(BusinessAction $action, string $key, ProfileSnapshot $snapshot): bool
    {
        if ($action->registry_key !== 'update_verified_attribute') {
            return true;
        }

        return $this->isAccessibility(['parent' => data_get($action->proposed_value, 'name')]) === ($key === 'accessibility');
    }

    /**
     * @param  array<string, mixed>  $attribute
     */
    private function isAccessibility(array $attribute): bool
    {
        return preg_match('/wheelchair|accessib|hearing_loop/i', (string) ($attribute['parent'] ?? '').' '.(string) ($attribute['groupDisplayName'] ?? '')) === 1;
    }

    private function guidance(string $key): string
    {
        return $key === 'products'
            ? 'Google offers no way for me to add products. In your Google Business Profile open “Edit products” and add the items you really sell.'
            : 'I cannot set service areas for you yet. In your Google Business Profile open “Service area” and add the towns you really serve.';
    }
}

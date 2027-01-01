<?php

namespace App\Services\ProfileOptimization;

use App\Models\BusinessAction;
use App\Models\BusinessFact;
use App\Models\Location;
use App\Models\ProfileSnapshot;
use App\Services\BusinessTwin\BusinessCategoryResolver;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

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
        'address' => ['label' => 'Address', 'action' => 'update_address', 'why' => 'Customers need to reach your door, not the one next to it.'],
        'phone' => ['label' => 'Phone number', 'action' => 'update_primary_phone', 'why' => 'It is how many customers contact you.'],
        'website' => ['label' => 'Website', 'action' => 'update_website', 'why' => 'It is where customers check details and book.'],
        'links' => ['label' => 'Booking and ordering links', 'action' => 'update_place_action_link', 'why' => 'A direct link removes a step between finding you and buying.'],
        'photos' => ['label' => 'Photos', 'action' => 'publish_business_photo', 'why' => 'Real, recent photos show customers what to expect.'],
        'service_area' => ['label' => 'Service area', 'action' => null, 'why' => 'It tells customers whether you come to them.'],
        'products' => ['label' => 'Products', 'action' => null, 'why' => 'Showing what you sell helps customers choose you.'],
    ];

    /**
     * What the owner listed for an area Google offers me no way to fill.
     *
     * @return array<int, string>
     */
    public function ownerList(Location $location, string $area): array
    {
        $fact = BusinessFact::query()->whereBelongsTo($location)->where('key', 'owner_list:'.$area)->current()->first();

        return array_values((array) data_get($fact?->value, 'value', []));
    }

    public function __construct(
        private readonly ProfileValueFormatter $formatter,
        private readonly ProfileChangeValidator $validator,
        private readonly BusinessCategoryResolver $categories,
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
        $order = ['ready_for_approval' => 0, 'reconfirm' => 1, 'failed' => 1, 'needs_you' => 2, 'approved' => 3, 'submitted' => 4, 'awaiting_google' => 4, 'applying' => 4, 'prepared' => 5, 'declined' => 6, 'manual' => 7, 'observed' => 8, 'unavailable' => 9, 'verified' => 10, 'simulated' => 10];

        return collect(self::AREAS)
            ->flatMap(function (array $area, string $key) use ($location, $snapshot, $actions, $names): array {
                // Each attribute answer is its own change with its own approval.
                $open = in_array($key, ['attributes', 'accessibility'], true)
                    ? $actions->filter(fn (BusinessAction $action): bool => $action->registry_key === $area['action']
                        && in_array($action->status, ['awaiting_approval', 'approved', 'applying', 'submitted_awaiting_google_review'], true)
                        && $this->belongsTo($action, $key, $snapshot))->values()
                    : collect();

                if ($open->count() < 2) {
                    return [$this->card($key, $area, $snapshot, $actions, $names, $location)];
                }

                return $open->map(fn (BusinessAction $action, int $index): array => [
                    ...$this->card($key, $area, $snapshot, collect([$action]), $names, $location),
                    'uid' => $key.'-'.$action->getKey(),
                    ...($index === 0 ? [] : ['can_edit' => false]),
                ])->all();
            })
            ->sortBy(fn (array $card): int => $order[$card['state']] ?? 10)
            ->values();
    }

    /**
     * @param  array{label: string, action: string|null, why: string}  $area
     * @param  Collection<int, BusinessAction>  $actions
     * @param  array<string, string>  $names
     * @return array<string, mixed>
     */
    private function card(string $key, array $area, ProfileSnapshot $snapshot, Collection $actions, array $names, Location $location): array
    {
        $current = $this->formatter->lines($key, $this->currentValue($key, $snapshot), $names);
        $action = $area['action'] === null ? null : $actions->first(fn (BusinessAction $action): bool => $action->registry_key === $area['action']
            && filled($action->proposed_value)
            && $this->belongsTo($action, $key, $snapshot));
        $proposed = $action === null ? [] : $this->formatter->lines($key, $action->proposed_value, $names);
        if ($key === 'primary_category') {
            $current = $this->primaryCategoryLines($location, $snapshot);
        } elseif ($key === 'additional_categories') {
            $current = $this->additionalCategoryLines($location);
        }
        $editable = $this->editable($key, $snapshot);
        $state = $this->state($action, $area['action'], $editable, $current);
        $listed = $area['action'] === null ? $this->ownerList($location, $key) : [];

        if ($listed !== []) {
            [$proposed, $state] = [$listed, 'prepared'];
        }

        if ($state === 'submitted' && data_get($snapshot->capability_matrix, 'has_pending_edits') === 'available') {
            $state = 'awaiting_google';
        }
        $pending = in_array($state, ['ready_for_approval', 'approved'], true);
        $splitShifts = $key === 'regular_hours' && ! $editable;
        $writes = (bool) config('services.profile_optimization.public_write_enabled', false);

        return [
            'key' => $key,
            'uid' => $key,
            // What an owner would lose by approving a list that replaces the whole value.
            'removes' => in_array($key, ['services', 'additional_categories'], true) && $proposed !== []
                // A reworded service is still shown, so services compare by name.
                ? array_values(array_udiff($current, $proposed, fn (string $a, string $b): int => strcasecmp(Str::before($a, ' — '), Str::before($b, ' — '))))
                : [],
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
                'needs_you' => 'Waiting for your answer',
                'reconfirm' => 'Please confirm again',
                'prepared' => 'Prepared for you to add',
                'approved' => 'Approved, not yet on Google',
                'applying' => 'Sending to Google',
                'submitted' => 'Submitted, not yet visible',
                'awaiting_google' => 'Awaiting Google review',
                'verified' => 'Applied and verified on Google',
                'simulated' => 'Simulated only, not a live change',
                'failed' => 'Not applied',
                'declined' => 'You declined this',
                'manual' => 'I can’t change this through Google',
                'observed' => 'On your profile',
                'unavailable' => 'Not supported for your business',
            ][$state],
            'can_edit' => $area['action'] === null || ($editable && ! in_array($state, ['applying', 'submitted', 'awaiting_google'], true)),
            'confirmation' => match ($state) {
                'needs_you' => 'I need the facts from you; I will not guess them.',
                'reconfirm' => 'Google changed after I prepared this, so your earlier decision no longer applies. Please check it again.',
                default => null,
            },
            'execution' => match (true) {
                $area['action'] === null => $this->guidance($key),
                $splitShifts => 'Your hours include a break during the day. Please change them in Google for now, so that I do not remove it.',
                ! $editable => 'I cannot change this through Google for your business.',
                $key === 'address' && $writes => 'After you approve, I send exactly this to Google and read it back. Google may ask you to verify your business again after an address change.',
                $key === 'address' => 'Publishing to Google is switched off at the moment. Note that Google may ask you to verify your business again after an address change.',
                $writes => 'After you approve, I send exactly this to Google and read it back to check it.',
                default => 'Publishing to Google is switched off at the moment. Approving records your decision and changes nothing on Google.',
            },
            // A withdrawn proposal is already explained above the buttons.
            'verification' => $state === 'reconfirm' ? null : match ($state) {
                'verified' => 'Read back from Google on '.$action?->verified_at?->isoFormat('LL').'.',
                'simulated' => 'Checked against a simulated read-back. Google was not changed.',
                'submitted' => 'Sent, but Google does not show it yet.',
                'awaiting_google' => 'Sent. Google is reviewing edits to your profile, so it is not live yet.',
                default => $action?->failure_code === 'reconciliation_required'
                    ? 'I could not confirm the result. Please check your Google profile before trying again.'
                    : $action?->failure_message,
            },
        ];
    }

    /**
     * The provider-verified localized label of the primary category, with the
     * raw connected label as a fallback. The canonical identity is preserved
     * in the proposed value, not in this display line.
     *
     * @return array<int, string>
     */
    private function primaryCategoryLines(Location $location, ProfileSnapshot $snapshot): array
    {
        $resolved = $this->categories->resolve($location);
        $label = (string) ($resolved['primary']['localized_label'] ?? $resolved['primary']['original_label'] ?? '');

        if ($label === '') {
            $label = (string) (data_get($snapshot->normalized, 'primary_category.displayName')
                ?: Str::afterLast(Str::afterLast((string) data_get($snapshot->normalized, 'primary_category.name'), '/'), ':'));
        }

        return $label === '' ? [] : [$label];
    }

    /**
     * @return array<int, string>
     */
    private function additionalCategoryLines(Location $location): array
    {
        $resolved = $this->categories->resolve($location);

        return array_values(array_filter(array_map(
            fn (array $identity): string => (string) ($identity['localized_label'] ?? $identity['original_label'] ?? ''),
            (array) $resolved['additional'],
        )));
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
            $action->failure_code === 'stale_proposal' => 'reconfirm',
            default => 'failed',
        };
    }

    public function currentValue(string $key, ProfileSnapshot $snapshot): mixed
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
            'address' => $profile['address'] ?? null,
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

    public function editable(string $key, ProfileSnapshot $snapshot): bool
    {
        $capabilities = (array) $snapshot->capability_matrix;

        return match ($key) {
            'services' => ($capabilities['service_list_editable'] ?? null) === 'available',
            'attributes' => $this->attributeOptions($snapshot, false) !== [],
            'accessibility' => $this->attributeOptions($snapshot, true) !== [],
            'links' => ($capabilities['place_actions'] ?? null) === 'available',
            'photos' => ($capabilities['media'] ?? null) === 'available',
            'products', 'service_area' => false,
            // Only a business that already shows a street address can change it here.
            'address' => filled(data_get($snapshot->normalized, 'address.addressLines')) && filled(data_get($snapshot->normalized, 'address.regionCode')),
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
            ? 'Google offers no way for me to add products. Tell me what you sell and I keep the list ready; then open “Edit products” in your Google Business Profile and add them.'
            : 'I cannot set service areas for you yet. Tell me the towns you serve and I keep the list ready; then open “Service area” in your Google Business Profile and add them.';
    }
}

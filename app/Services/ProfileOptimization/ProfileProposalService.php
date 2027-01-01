<?php

namespace App\Services\ProfileOptimization;

use App\Models\BusinessAction;
use App\Models\BusinessFact;
use App\Models\Location;
use App\Models\ProfileSnapshot;
use App\Models\User;
use App\Services\BusinessManager\BusinessActionRegistry;
use App\Services\BusinessManager\BusinessContextService;
use App\Services\BusinessTwin\BusinessMarketResolver;
use App\Services\GoogleBusiness\BundleSocialClient;
use App\Services\GoogleBusiness\BundleSocialException;
use App\Services\LocationAccessService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Turns what the owner types into an exact, versioned proposal, and records the
 * owner's decision about it. Every change of wording invalidates an earlier
 * approval.
 */
class ProfileProposalService
{
    /** Facts the owner's approval of an exact value confirms. */
    private const CONFIRMED_FACTS = [
        'update_profile_description' => 'business_description',
        'update_primary_category' => 'primary_category',
        'update_additional_categories' => 'additional_categories',
        'update_service_list' => 'services',
        'update_regular_hours' => 'opening_hours',
        'update_special_hours' => 'special_hours',
        'update_primary_phone' => 'primary_phone',
        'update_website' => 'website',
        'update_address' => 'address_change',
        'update_place_action_link' => 'action_link',
        'publish_business_photo' => 'business_photo',
    ];

    private const DAYS = ['MONDAY', 'TUESDAY', 'WEDNESDAY', 'THURSDAY', 'FRIDAY', 'SATURDAY', 'SUNDAY'];

    public function __construct(
        private readonly LocationAccessService $access,
        private readonly ProfileOpportunityService $opportunities,
        private readonly ProfileChangeValidator $validator,
        private readonly ProfileChangePayloadBuilder $payloads,
        private readonly ProfileAuthorizationService $authorizations,
        private readonly BusinessActionRegistry $registry,
        private readonly BusinessContextService $context,
        private readonly BundleSocialClient $client,
        private readonly BusinessMarketResolver $market,
        private readonly ProfileValueFormatter $formatter,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function propose(Location $location, User $user, string $area, array $input, ?UploadedFile $photo = null): BusinessAction
    {
        $this->authorizeManager($location, $user);
        $actionKey = ProfileOpportunityService::AREAS[$area]['action'] ?? null;
        $snapshot = $this->opportunities->snapshot($location);
        $plan = $location->businessGrowthPlans()->where('status', 'active')->latest('version')->first();

        if ($actionKey === null || $snapshot === null || $plan === null) {
            $this->fail('Let me review your profile first; I need its current values.');
        }

        $value = $this->value($location, $area, $snapshot, $input, $photo);
        $current = $this->payloads->currentFor($actionKey, $value, $snapshot);
        $definition = $this->registry->get($actionKey);
        $this->rejectUnchanged($snapshot, $area, $value, $current);
        $action = $location->businessActions()
            ->where('business_growth_plan_id', $plan->getKey())
            ->where('registry_key', $actionKey)
            ->whereIn('status', ['awaiting_approval', 'awaiting_customer', 'needs_confirmation', 'declined', 'approved', 'failed'])
            // Separate links, photos and attributes are separate changes.
            ->when(in_array($actionKey, ['update_verified_attribute', 'update_place_action_link', 'publish_business_photo'], true), fn ($query) => $query->where('status', '!=', 'approved'))
            ->latest('id')
            ->get()
            ->first(fn (BusinessAction $candidate): bool => $actionKey !== 'update_verified_attribute'
                || data_get($candidate->proposed_value, 'name') === data_get($value, 'name'));

        $action ??= new BusinessAction([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'business_growth_plan_id' => $plan->getKey(),
            'registry_key' => $actionKey,
            'field_key' => (string) data_get($definition, 'execution_contract.field'),
            'proposal_version' => 0,
            'priority' => 1,
            'evidence' => ['customer_input'],
            'dedupe_key' => hash('sha256', $location->getKey().'|'.$actionKey.'|'.$plan->getKey().'|'.Str::uuid()),
            'retention_expires_at' => now()->addDays(max(1, (int) config('services.profile_optimization.provider_content_retention_days', 30))),
        ]);
        $action->forceFill([
            'title' => $definition['title'],
            'purpose' => ProfileOpportunityService::AREAS[$area]['why'],
            'current_value' => is_array($current) ? $current : ['value' => $current],
            'proposed_value' => $value,
            'current_value_hash' => $this->validator->currentValueHash($current),
            'proposal_version' => (int) $action->proposal_version + 1,
            'status' => 'awaiting_approval',
            'execution_status' => 'awaiting_approval',
            'risk_level' => $definition['risk_level'],
            'approval_requirement' => $definition['approval_requirement'],
            'allowed_operation' => $definition['allowed_operation'],
            'execution_contract' => $definition['execution_contract'],
            'required_facts' => $definition['required_facts'],
            'expected_result' => $definition['expected_result'],
            'completion_criteria' => $definition['completion_criteria'],
            'failure_handling' => $definition['failure_handling'],
            'approved_by' => null,
            'authorized_at' => null,
            'authorization_fingerprint' => null,
            'failure_code' => null,
            'failure_message' => null,
        ]);

        try {
            $this->validator->validate($action);
        } catch (InvalidArgumentException $exception) {
            $this->fail($exception->getMessage());
        }

        $action->save();

        return $action;
    }

    /**
     * Withdraws proposals and approvals whose current value no longer matches
     * Google, so the owner is asked again before anything can be sent.
     */
    public function invalidateStale(Location $location): void
    {
        $snapshot = $this->opportunities->snapshot($location);

        if ($snapshot === null) {
            return;
        }

        $open = $location->businessActions()->whereIn('status', ['awaiting_approval', 'approved'])
            ->where('allowed_operation', 'profile_update')->where('registry_key', '!=', 'publish_business_photo')->get();

        foreach ($open as $action) {
            $current = $this->payloads->currentFor($action->registry_key, $action->proposed_value, $snapshot);

            if (blank($action->current_value_hash) || hash_equals((string) $action->current_value_hash, $this->validator->currentValueHash($current))) {
                continue;
            }

            $action->forceFill([
                'status' => 'needs_confirmation',
                'execution_status' => null,
                'approved_by' => null,
                'authorized_at' => null,
                'authorization_fingerprint' => null,
                'failure_code' => 'stale_proposal',
                'failure_message' => 'The current Google value changed after this proposal was prepared.',
            ])->save();
        }
    }

    /**
     * Keeps the owner's list for an area I cannot write to Google.
     */
    public function saveOwnerList(Location $location, User $user, string $area, string $text): void
    {
        $this->authorizeManager($location, $user);
        $lines = array_slice($this->lines($text), 0, 50);

        if ((ProfileOpportunityService::AREAS[$area] ?? null) === null || ProfileOpportunityService::AREAS[$area]['action'] !== null || $lines === []) {
            $this->fail('Write at least one line.');
        }

        $this->context->putFact($location, 'owner_list:'.$area, ['value' => $lines], 'profile', BusinessFact::CUSTOMER_CONFIRMED,
            'manager_question', 'Listed by the owner', now(), confirmedAt: now(), freshUntil: now()->addDays(180));
    }

    /**
     * Nothing is offered for approval when the profile already says it.
     */
    private function rejectUnchanged(ProfileSnapshot $snapshot, string $area, mixed $value, mixed $current): void
    {
        if ($area === 'photos') {
            return;
        }

        if (in_array($area, ['primary_category', 'additional_categories'], true)) {
            $namesOf = fn (mixed $rows): array => collect(is_array($rows) ? $rows : [$rows])
                ->map(fn (mixed $row): string => (string) (is_array($row) ? data_get($row, 'name') : $row))
                ->filter()
                ->sort()
                ->values()
                ->all();
            $proposed = $namesOf($area === 'primary_category' ? $value : data_get($value, 'additionalCategories', []));
            $existing = $namesOf($area === 'primary_category' ? $current : $current);

            if ($proposed === $existing) {
                $this->fail('That category is already what your profile shows, so there is nothing to change.');
            }

            return;
        }

        $names = [...$this->opportunities->attributeOptions($snapshot, false), ...$this->opportunities->attributeOptions($snapshot, true)];
        $proposed = $this->formatter->lines($area, $value, $names);
        $existing = $this->formatter->lines($area, $current, $names);
        // These areas change one entry; the others replace the whole value.
        $addsOne = in_array($area, ['attributes', 'accessibility', 'links'], true);

        if (array_diff($proposed, $existing) === [] && ($addsOne || count($proposed) === count($existing))) {
            $this->fail('That is already what your profile shows, so there is nothing to change.');
        }
    }

    /**
     * Approve exactly what was on screen.
     */
    public function approve(Location $location, User $user, int $actionId, string $fingerprint): BusinessAction
    {
        $this->authorizeManager($location, $user);
        $action = $location->businessActions()->findOrFail($actionId);

        if ($action->status !== 'awaiting_approval') {
            return $action;
        }

        if (! hash_equals($this->validator->reviewFingerprint($action), $fingerprint)) {
            $this->fail('This proposal changed after you opened it. Please read the new version before approving.');
        }

        $this->confirmFacts($location, $action);
        $this->authorizations->authorizeAction($action, $user, 'approve');

        return $action->refresh();
    }

    public function decline(Location $location, User $user, int $actionId): void
    {
        $this->authorizeManager($location, $user);
        $action = $location->businessActions()->findOrFail($actionId);

        if (! in_array($action->status, ['awaiting_approval', 'approved'], true)) {
            return;
        }

        $action->forceFill([
            'status' => 'declined',
            'execution_status' => null,
            'approved_by' => null,
            'authorized_at' => null,
            'authorization_fingerprint' => null,
        ])->save();
    }

    private function confirmFacts(Location $location, BusinessAction $action): void
    {
        $snapshot = $this->opportunities->snapshot($location);
        $put = fn (string $key, mixed $value, string $source, string $reference, string $title) => $this->context->putFact(
            $location, $key, ['value' => $value], 'profile', $source, $reference, $title, now(),
            confirmedAt: $source === BusinessFact::CUSTOMER_CONFIRMED ? now() : null,
            verifiedAt: $source === BusinessFact::VERIFIED_PROVIDER ? now() : null,
            freshUntil: now()->addDays(30),
        );
        $confirmed = self::CONFIRMED_FACTS[$action->registry_key] ?? null;

        // Identity facts the change depends on come from the connected profile.
        foreach (array_diff((array) $action->required_facts, [$confirmed]) as $key) {
            $value = match ($key) {
                'primary_category' => data_get($snapshot?->normalized, 'primary_category'),
                'business_name' => data_get($snapshot?->normalized, 'business_name'),
                default => null,
            };
            $fact = BusinessFact::query()->whereBelongsTo($location)->where('key', $key)->current()->first();

            if (filled($value) && ($fact === null || $fact->fresh_until === null || $fact->fresh_until->isPast())) {
                $put($key, $value, BusinessFact::VERIFIED_PROVIDER, 'google_profile', 'Connected Google profile');
            }
        }

        if ($confirmed !== null) {
            $put($confirmed, $action->proposed_value, BusinessFact::CUSTOMER_CONFIRMED, 'manager_approval:'.$action->uuid, 'Approved by the owner');
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function value(Location $location, string $area, ProfileSnapshot $snapshot, array $input, ?UploadedFile $photo): array
    {
        $text = trim((string) ($input['text'] ?? ''));
        $primary = (string) data_get($snapshot->normalized, 'primary_category.name');

        return match ($area) {
            'description' => ['text' => $text],
            'primary_category' => $this->category($location, $snapshot, $input, $text),
            'additional_categories' => [
                'primaryCategory' => $primary,
                'additionalCategories' => $this->categories($location, $snapshot, $this->lines($text), $input),
            ],
            'services' => ['serviceItems' => $this->services($snapshot, $text, $primary)],
            'attributes', 'accessibility' => $this->attribute($snapshot, $area === 'accessibility', $input),
            'regular_hours' => ['periods' => $this->hours((array) ($input['hours'] ?? []))],
            'special_hours' => $this->specialHours($snapshot, $input),
            'phone' => ['primaryPhone' => (string) preg_replace('/[^\d+]/', '', $text)],
            'website' => ['uri' => $text],
            'address' => $this->address($snapshot, $input),
            'links' => ['uri' => $text, 'placeActionType' => (string) ($input['type'] ?? '')],
            'photos' => $this->photo($location, $input, $photo),
            default => $this->fail('I cannot change this.'),
        };
    }

    /**
     * One category chosen from the verified selector, or the typed value
     * validated against the provider catalogue as the fallback.
     *
     * @param  array<string, mixed>  $input
     * @return array{name: string, displayName: string}
     */
    private function category(Location $location, ProfileSnapshot $snapshot, array $input, string $text): array
    {
        return $this->categories($location, $snapshot, [$text], $input)[0];
    }

    /**
     * Only categories Google actually offers this business are accepted.
     *
     * @param  array<int, string>  $names
     * @param  array<string, mixed>  $input
     * @return array<int, array{name: string, displayName: string}>
     */
    private function categories(Location $location, ProfileSnapshot $snapshot, array $names, array $input = []): array
    {
        $names = array_values(array_filter(array_map('trim', $names)));

        $selected = array_values((array) ($input['categories'] ?? []));

        if ($names === [] && $selected === []) {
            $this->fail('Type the category you want.');
        }

        $market = $this->market->resolve($location);
        $language = (string) ($market['language'] ?? '');
        $region = (string) ($market['country_code'] ?? '');
        if ($region === '' || $language === '') {
            $this->fail('I could not determine the business country and search language, so I cannot validate a Google category.');
        }

        if ($selected !== []) {
            return $this->validateSelectedCategories($location, $selected, $region, $language);
        }

        return array_map(function (string $wanted) use ($location, $region, $language): array {
            try {
                $found = (array) data_get($this->client->getGoogleBusinessAvailableCategories(
                    (string) $location->bundle_team_id,
                    $region,
                    $language,
                    $wanted,
                ), 'categories', []);
            } catch (BundleSocialException $exception) {
                $this->fail('I could not check categories with Google right now. Please try again.');
            }

            $match = collect($found)->first(fn (mixed $category): bool => mb_strtolower((string) data_get($category, 'displayName')) === mb_strtolower($wanted));

            if ($match === null) {
                $suggestions = collect($found)->pluck('displayName')->filter()->take(5)->implode(', ');
                $this->fail("Google has no category called “{$wanted}”.".($suggestions === '' ? '' : " Did you mean: {$suggestions}?"));
            }

            return ['name' => (string) data_get($match, 'name'), 'displayName' => (string) data_get($match, 'displayName')];
        }, $names);
    }

    /**
     * Revalidates browser-supplied category identifiers against the provider
     * catalogue. Labels supplied by the browser are never trusted.
     *
     * @param  array<int, array{name: string, displayName: string}>  $selected
     * @return array<int, array{name: string, displayName: string}>
     */
    private function validateSelectedCategories(Location $location, array $selected, string $region, string $language): array
    {
        $names = array_values(array_unique(array_filter(array_map(
            fn (array $category): string => trim((string) ($category['name'] ?? '')),
            $selected,
        ))));
        if ($names === []) {
            $this->fail('Choose a Google category from the list.');
        }

        try {
            $answer = $this->client->getGoogleBusinessAvailableCategories(
                (string) $location->bundle_team_id,
                $region,
                $language,
                names: $names,
            );
        } catch (BundleSocialException $exception) {
            $this->fail('I could not validate categories with Google right now. Please try again.');
        }

        $available = [];
        foreach ($this->catalogueRows($answer) as $row) {
            $available[(string) data_get($row, 'name')] = (string) (data_get($row, 'displayName') ?: data_get($row, 'localizedDisplayName') ?: data_get($row, 'name'));
        }

        foreach ($names as $name) {
            if (! array_key_exists($name, $available)) {
                $this->fail('Google does not offer this category for your business market.');
            }
        }

        return array_map(fn (array $category): array => [
            'name' => (string) $category['name'],
            'displayName' => (string) ($category['displayName'] ?: $available[(string) $category['name']] ?? $category['name']),
        ], $selected);
    }

    /** @return array<int, array<string, mixed>> */
    private function catalogueRows(array $answer): array
    {
        foreach (['categories', 'items', 'data', 'results'] as $key) {
            if (is_array($answer[$key] ?? null) && $answer[$key] !== []) {
                $value = $answer[$key];
                if (is_array(reset($value))) {
                    return array_values($value);
                }
            }
        }

        return [];
    }

    /**
     * The owner edits the whole list. An untouched line keeps Google's own
     * entry; a removed line removes the service.
     *
     * @return array<int, array<string, mixed>>
     */
    private function services(ProfileSnapshot $snapshot, string $text, string $primary): array
    {
        $existing = collect((array) data_get($snapshot->normalized, 'service_items', []));
        $result = [];

        foreach ($this->lines($text) as $line) {
            $item = $existing->first(fn (mixed $item): bool => $this->formatter->service($item) === $line);

            if ($item === null) {
                [$name, $description] = array_pad(array_map('trim', preg_split('/\s+[-–—:]\s+/u', $line, 2) ?: [$line]), 2, '');

                if (mb_strlen($name) > 140 || mb_strlen($description) > 300) {
                    $this->fail('A service name can have 140 characters and its description 300.');
                }

                $item = $existing->first(fn (mixed $item): bool => mb_strtolower($this->formatter->serviceName($item)) === mb_strtolower($name));

                if ($item === null) {
                    $item = ['freeFormServiceItem' => ['category' => $primary, 'label' => array_filter(['displayName' => $name, 'description' => $description])]];
                } elseif (isset($item['freeFormServiceItem'])) {
                    $item['freeFormServiceItem']['label'] = array_filter([...$item['freeFormServiceItem']['label'], 'description' => $description]);
                } else {
                    $item['structuredServiceItem'] = array_filter([...$item['structuredServiceItem'], 'description' => $description]);
                }
            }

            $result[mb_strtolower($this->formatter->serviceName($item))] = $item;
        }

        return $result === [] ? $this->fail('Keep at least one service, one per line.') : array_values($result);
    }

    /**
     * The country and interface language stay as Google has them.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function address(ProfileSnapshot $snapshot, array $input): array
    {
        $current = (array) data_get($snapshot->normalized, 'address', []);

        if (! $this->opportunities->editable('address', $snapshot)) {
            $this->fail('I cannot change this through Google for your business.');
        }

        return array_filter([
            'regionCode' => $current['regionCode'] ?? null,
            'languageCode' => $current['languageCode'] ?? null,
            'postalCode' => trim((string) ($input['postal_code'] ?? '')),
            'administrativeArea' => trim((string) ($input['administrative_area'] ?? '')),
            'locality' => trim((string) ($input['locality'] ?? '')),
            'addressLines' => $this->lines((string) ($input['text'] ?? '')),
        ], filled(...));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function attribute(ProfileSnapshot $snapshot, bool $accessibility, array $input): array
    {
        $name = (string) ($input['attribute'] ?? '');

        if (! isset($this->opportunities->attributeOptions($snapshot, $accessibility)[$name]) || ! in_array($input['answer'] ?? null, ['yes', 'no'], true)) {
            $this->fail('Choose a question and answer yes or no.');
        }

        return ['name' => $name, 'valueType' => 'BOOL', 'values' => [$input['answer'] === 'yes']];
    }

    /**
     * @param  array<string, mixed>  $hours  keyed by day with open and close
     * @return array<int, array<string, string>>
     */
    private function hours(array $hours): array
    {
        $periods = [];

        foreach (self::DAYS as $day) {
            $open = trim((string) data_get($hours, "{$day}.open"));
            $close = trim((string) data_get($hours, "{$day}.close"));

            if ($open === '' && $close === '') {
                continue;
            }

            if ($open === '' || $close === '') {
                $this->fail('Give both an opening and a closing time, or leave the day empty if you are closed.');
            }

            // A closing time before the opening time runs past midnight.
            $closeDay = $close <= $open ? self::DAYS[(array_search($day, self::DAYS, true) + 1) % 7] : $day;
            $periods[] = ['openDay' => $day, 'openTime' => $open, 'closeDay' => $closeDay, 'closeTime' => $close];
        }

        return $periods === [] ? $this->fail('Enter the times for at least one day.') : $periods;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{specialHourPeriods: array<int, array<string, mixed>>}
     */
    private function specialHours(ProfileSnapshot $snapshot, array $input): array
    {
        $date = date_create_immutable_from_format('!Y-m-d', (string) ($input['date'] ?? ''));

        if ($date === false || $date < now()->startOfDay()) {
            $this->fail('Choose a date from today onwards.');
        }

        $day = ['year' => (int) $date->format('Y'), 'month' => (int) $date->format('n'), 'day' => (int) $date->format('j')];
        $period = ($input['closed'] ?? false)
            ? ['startDate' => $day, 'closed' => true]
            : ['startDate' => $day, 'endDate' => $day, 'openTime' => (string) ($input['open'] ?? ''), 'closeTime' => (string) ($input['close'] ?? '')];
        $upcoming = collect((array) data_get($snapshot->normalized, 'special_hours.specialHourPeriods', []))
            ->filter(fn (mixed $existing): bool => sprintf('%04d-%02d-%02d', data_get($existing, 'startDate.year'), data_get($existing, 'startDate.month'), data_get($existing, 'startDate.day')) >= now()->format('Y-m-d')
                && data_get($existing, 'startDate') != $day)
            ->values()
            ->all();

        return ['specialHourPeriods' => [...$upcoming, $period]];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function photo(Location $location, array $input, ?UploadedFile $photo): array
    {
        $category = (string) ($input['category'] ?? '');

        if ($photo === null || ! in_array($category, ['EXTERIOR', 'INTERIOR', 'PRODUCT', 'AT_WORK', 'FOOD_AND_DRINK', 'MENU', 'TEAMS', 'ADDITIONAL'], true)) {
            $this->fail('Choose a photo and what it shows.');
        }

        $size = @getimagesize($photo->getRealPath());

        if ($size === false || ! in_array($size['mime'], ['image/jpeg', 'image/png'], true)
            || min($size[0], $size[1]) < 250 || $photo->getSize() < 10_240 || $photo->getSize() > 5_242_880) {
            $this->fail('Use a JPG or PNG photo of at least 250 × 250 pixels, between 10 KB and 5 MB.');
        }

        if (! ($input['authentic'] ?? false)) {
            $this->fail('Please confirm this is a real photo of your business that you may use.');
        }

        return [
            'path' => $photo->store("profile-photos/{$location->tenant_id}/{$location->getKey()}", 'local'),
            'sha256' => hash_file('sha256', $photo->getRealPath()),
            'category' => $category,
            'description' => trim((string) ($input['text'] ?? '')) ?: null,
            'original_name' => $photo->getClientOriginalName(),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function lines(string $text): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/u', $text) ?: [])));
    }

    private function authorizeManager(Location $location, User $user): void
    {
        if (! $this->access->canManage($user, $location)) {
            throw new AuthorizationException;
        }
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['proposal' => __($message)]);
    }
}

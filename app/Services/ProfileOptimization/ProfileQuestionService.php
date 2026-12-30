<?php

namespace App\Services\ProfileOptimization;

use App\Models\BusinessFact;
use App\Models\Location;
use App\Models\User;
use App\Services\BusinessManager\BusinessContextService;
use App\Services\BusinessTwin\BusinessIntelligenceContext;
use App\Services\BusinessTwin\BusinessTwinService;
use App\Services\LocationAccessService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The shortest list of things only the owner can answer. Every answer is kept
 * as a business fact, so it is never asked twice while it still holds, and a
 * confirmed value is asked again only when Google shows something else.
 * Deterministic: no AI and no provider call.
 */
class ProfileQuestionService
{
    public const LIMIT = 5;

    private const CONFIRM = [
        'regular_hours' => ['Are these still your opening hours?', 'opening_hours'],
        'phone' => ['Is this still the number customers should call?', 'primary_phone'],
        'address' => ['Is this your exact address?', 'confirmed_address'],
        'website' => ['Is this still your website?', 'website'],
        'primary_category' => ['Is this still the best word for what you are?', 'primary_category'],
    ];

    private const PROVIDE = [
        'regular_hours' => 'When are you open?',
        'phone' => 'Which number should customers call?',
        'website' => 'Do you have a website?',
        'description' => 'What should customers know about you?',
    ];

    public function __construct(
        private readonly ProfileOpportunityService $opportunities,
        private readonly ProfileValueFormatter $formatter,
        private readonly ProfileChangeValidator $validator,
        private readonly ProfileProposalService $proposals,
        private readonly BusinessContextService $context,
        private readonly LocationAccessService $access,
        private readonly BusinessIntelligenceContext $intelligence,
        private readonly BusinessTwinService $twin,
    ) {}

    /**
     * Every open question: gaps first, then values only worth re-checking.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function questions(Location $location): Collection
    {
        $snapshot = $this->opportunities->snapshot($location);

        if ($snapshot === null) {
            return collect();
        }

        $facts = BusinessFact::query()->whereBelongsTo($location)->current()->where('key', 'like', 'answer:%')->get()->keyBy('key');
        $open = $location->businessActions()->whereIn('status', ['awaiting_approval', 'approved', 'applying', 'submitted_awaiting_google_review'])->get();
        $busy = fn (string $area): bool => $open->contains('registry_key', ProfileOpportunityService::AREAS[$area]['action']);
        $answered = function (string $key, ?string $hash = null) use ($facts): bool {
            $fact = $facts->get('answer:'.$key);

            return $fact !== null && $fact->fresh_until?->isFuture() && ($hash === null || data_get($fact->value, 'hash') === $hash);
        };
        $current = fn (string $area): array => $this->formatter->lines($area, $this->opportunities->currentValue($area, $snapshot));
        $questions = collect();
        $add = function (string $key, string $area, string $question, array $answers, array $extra = []) use ($questions): void {
            $questions->push(['key' => $key, 'area' => $area, 'label' => ProfileOpportunityService::AREAS[$area]['label'], 'question' => $question, 'answers' => $answers, 'current' => [], 'attribute' => null, 'hash' => null, ...$extra]);
        };

        // Every screen header counts these questions, so only what they need is read.
        $normalized = (array) $snapshot->normalized;

        if ($current('services') === [] && $this->opportunities->editable('services', $snapshot) && ! $busy('services') && ! $answered('provide:services') && $this->intelligence->offeredServices($location) === []) {
            $add('provide:services', 'services', 'Which treatments or services do you actually offer?', ['change' => 'List them', 'later' => 'Ask me later']);
        }

        if (blank($normalized['place_actions'] ?? null) && $this->opportunities->editable('links', $snapshot) && ! $busy('links') && ! $answered('provide:links')) {
            $add('provide:links', 'links', 'How can customers book with you?', ['change' => 'Add a booking link', 'none' => 'We don’t take online bookings']);
        }

        foreach (self::PROVIDE as $area => $question) {
            if ($current($area) === [] && $this->opportunities->editable($area, $snapshot) && ! $busy($area) && ! $answered('provide:'.$area)) {
                $none = in_array($area, ['phone', 'website'], true) ? ['none' => 'We don’t have one'] : ['later' => 'Ask me later'];
                $add('provide:'.$area, $area, $question, ['change' => 'Add it', ...$none]);
            }
        }

        // A value the public listing also shows is already known; only a difference is worth asking about.
        $public = (array) $this->twin->latest($location)?->public_profile;
        $conflicts = array_column($this->intelligence->discrepancies($normalized, $public), 'field');
        $weekend = collect((array) data_get($normalized, 'regular_hours.periods', []))->pluck('openDay')->intersect(['SATURDAY', 'SUNDAY'])->isNotEmpty();
        $agreed = fn (string $area): bool => match ($area) {
            'phone' => filled(data_get($public, 'contact.phone')) && ! in_array('phone', $conflicts, true),
            'website' => filled(data_get($public, 'contact.website')) && ! in_array('website', $conflicts, true),
            'address' => filled(data_get($public, 'location.address')),
            'primary_category' => filled(data_get($public, 'categories.primary')) && ! in_array('primary_category', $conflicts, true),
            // Weekend opening is unusual enough to check even when both sources show it.
            'regular_hours' => ! $weekend && filled(data_get($public, 'operations.work_time')) && ! in_array('opening_hours', $conflicts, true),
            default => false,
        };

        $set = collect((array) data_get($snapshot->normalized, 'current_attributes', []))->pluck('name')->all();
        $proposed = $open->where('registry_key', 'update_verified_attribute')->map(fn ($action): string => (string) data_get($action->proposed_value, 'name'))->all();
        $attributes = 0;

        foreach (['accessibility' => true, 'attributes' => false] as $area => $accessibility) {
            foreach (collect($this->opportunities->attributeOptions($snapshot, $accessibility))->sortBy(fn (string $label, string $name): int => $this->attributeRank($name)) as $name => $label) {
                if ($attributes < 3 && ! in_array($name, $set, true) && ! in_array($name, $proposed, true) && ! $answered('attribute:'.$name)) {
                    $add('attribute:'.$name, $area, 'Is this true for your business: '.$label.'?', ['yes' => 'Yes', 'no' => 'No', 'not_sure' => 'Not sure', 'not_applicable' => 'Doesn’t apply'], ['attribute' => $name]);
                    $attributes++;
                }
            }
        }

        foreach (self::CONFIRM as $area => [$question]) {
            $lines = $current($area);
            $hash = $this->validator->currentValueHash($lines);

            if ($lines !== [] && ! $agreed($area) && $this->opportunities->editable($area, $snapshot) && ! $busy($area) && ! $answered('confirm:'.$area, $hash)) {
                // Weekend opening is the part most often wrong, so it is asked about by name.
                if ($area === 'regular_hours' && $weekend) {
                    $question = 'Are your weekend opening hours correct?';
                }
                $add('confirm:'.$area, $area, $question, ['yes' => 'Yes, that’s right', 'change' => 'No, change it'], ['current' => $lines, 'hash' => $hash]);
            }
        }

        if ((int) data_get($snapshot->normalized, 'media_count', 0) < 3 && $this->opportunities->editable('photos', $snapshot) && ! $busy('photos') && ! $answered('photo')) {
            $add('photo', 'photos', 'Can you add a real photo of your entrance or the inside?', ['change' => 'Add a photo', 'later' => 'Ask me later']);
        }

        if ($this->opportunities->editable('special_hours', $snapshot) && ! $busy('special_hours') && ! $answered('holidays')) {
            $add('holidays', 'special_hours', 'Any holiday or closure coming up?', ['change' => 'Yes, add the date', 'none' => 'Nothing planned']);
        }

        if ($this->opportunities->ownerList($location, 'products') === [] && ! $answered('products')) {
            $add('products', 'products', 'Which products do you want customers to see?', ['change' => 'List them', 'none' => 'We don’t sell products']);
        }

        // What wins customers comes first. Re-checking a value Google already holds comes after the
        // most useful attributes, unless the public listing shows something different.
        $order = [
            'provide:services' => 0, 'confirm:regular_hours' => 1, 'provide:regular_hours' => 1, 'provide:links' => 2, 'provide:description' => 3,
            'photo' => 4, 'provide:phone' => 5, 'provide:website' => 6,
        ];

        return $questions->sortBy(function (array $question) use ($order, $conflicts): int {
            if (isset($order[$question['key']])) {
                return $order[$question['key']];
            }
            if ($question['attribute'] !== null) {
                return 10 + $this->attributeRank($question['attribute']);
            }

            return in_array($question['area'], $conflicts, true) ? 5 : 30;
        })->values();
    }

    /** Entrance access, payments and appointments decide visits far more often than specialised details. */
    private function attributeRank(string $name): int
    {
        return match (true) {
            str_contains($name, 'wheelchair_accessible_entrance') => 0,
            str_contains($name, 'appointment') => 1,
            str_contains($name, 'pay_') || str_contains($name, 'credit') => 2,
            str_contains($name, 'parking') => 3,
            str_contains($name, 'wheelchair') => 4,
            str_contains($name, 'hearing') => 9,
            default => 6,
        };
    }

    /**
     * Records one answer. "change" opens the form and is not an answer.
     */
    public function answer(Location $location, User $user, string $key, string $answer): void
    {
        if (! $this->access->canManage($user, $location)) {
            throw new AuthorizationException;
        }

        $question = $this->questions($location)->firstWhere('key', $key);

        if ($question === null || $answer === 'change' || ! isset($question['answers'][$answer])) {
            throw ValidationException::withMessages(['proposal' => __('That question is no longer open. Please check the list again.')]);
        }

        // A yes or no about an attribute is also an exact change to approve.
        if ($question['attribute'] !== null && in_array($answer, ['yes', 'no'], true)) {
            $this->proposals->propose($location, $user, $question['area'], ['attribute' => $question['attribute'], 'answer' => $answer]);
        }

        $days = ['later' => 14, 'not_sure' => 90, 'not_applicable' => 365, 'none' => $key === 'holidays' ? 30 : 180][$answer] ?? 180;
        $this->remember($location, 'answer:'.$key, ['value' => $answer, 'hash' => $question['hash']], $days);

        if ($answer === 'yes' && str_starts_with($key, 'confirm:')) {
            $snapshot = $this->opportunities->snapshot($location);
            $this->remember($location, self::CONFIRM[$question['area']][1], ['value' => $this->opportunities->currentValue($question['area'], $snapshot)], 180);
        }
    }

    /**
     * @param  array<string, mixed>  $value
     */
    private function remember(Location $location, string $key, array $value, int $days): void
    {
        $this->context->putFact(
            $location, $key, $value, 'profile', BusinessFact::CUSTOMER_CONFIRMED, 'manager_question', 'Answered by the owner',
            now(), confirmedAt: now(), freshUntil: now()->addDays($days),
        );
    }
}

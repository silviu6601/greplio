<?php

namespace App\Services\Prospects;

use Illuminate\Support\Str;

/**
 * Builds conservative, evidence-backed prepared work for connected audits.
 *
 * Every draft is either grounded in the authorized profile (category, service
 * types, attributes) or explicitly marked as needing owner confirmation.
 * Nothing here is published automatically.
 */
class PreparedWorkService
{
    /**
     * @param  array<string, mixed>  $authorizedProfile
     * @param  array<string, mixed>|null  $publicObservation
     * @param  array<string, mixed>  $comprehensive
     * @return array<string, mixed>
     */
    public function build(array $authorizedProfile, ?array $publicObservation, array $comprehensive): array
    {
        $name = (string) data_get($authorizedProfile, 'business_name', '');
        $category = (string) data_get($authorizedProfile, 'primary_category.displayName', data_get($authorizedProfile, 'primary_category.name', ''));
        $locality = $this->locality($authorizedProfile);
        $services = $this->services($authorizedProfile);

        return [
            'description' => $this->description($name, $category, $locality, $services),
            'services' => $this->serviceDrafts($services),
            'categories' => $this->categories($category),
            'attributes' => $this->attributes($authorizedProfile),
            'google_posts' => $this->googlePosts($name, $category, $services),
            'photo_shot_list' => $this->photoShotList($category),
            'review_growth_plan' => $this->reviewGrowthPlan(),
        ];
    }

    /**
     * @return array{text: string, status: string}
     */
    private function description(string $name, string $category, string $locality, array $services): array
    {
        $serviceList = implode(', ', array_map(fn ($service): string => (string) $service, $services));
        $suffix = $serviceList !== '' ? ' offering '.$serviceList : '';
        $location = $locality !== '' ? ' in '.$locality : '';
        $text = trim(($name !== '' ? $name.' is ' : '').($category !== '' ? mb_strtolower($category) : 'local business').$location.$suffix.'.');

        return [
            'text' => $text,
            'status' => $serviceList !== '' ? 'ready_for_approval' : 'needs_confirmation',
            'evidence' => $serviceList !== ''
                ? 'Authorized primary category and Google service types.'
                : 'Category only; services still need confirmation.',
        ];
    }

    /**
     * @return array<int, array{name: string, description: string, status: string}>
     */
    private function serviceDrafts(array $services): array
    {
        return collect($services)
            ->map(fn ($service): array => [
                'name' => (string) $service,
                'description' => $this->serviceDescription((string) $service),
                'status' => 'ready_for_approval',
            ])
            ->take(6)
            ->values()
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private function services(array $authorizedProfile): array
    {
        $fromServiceTypes = collect((array) data_get($authorizedProfile, 'primary_category.serviceTypes', []))
            ->pluck('displayName')
            ->filter()
            ->map(fn ($name): string => (string) $name)
            ->values();
        $fromServiceItems = collect((array) data_get($authorizedProfile, 'service_items', []))
            ->map(fn ($item): string => is_array($item)
                ? (string) ($item['name'] ?? $item['title'] ?? $item['description'] ?? '')
                : (string) $item)
            ->filter()
            ->map(fn ($name): string => (string) $name)
            ->values();

        return $fromServiceTypes->merge($fromServiceItems)->unique()->values()->all();
    }

    /**
     * @return array{primary: ?string, secondary: array<int, string>}
     */
    private function categories(string $category): array
    {
        return [
            'primary' => $category !== '' ? $category : null,
            'secondary' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $authorizedProfile
     * @return array<int, array{name: string, value: bool, status: string}>
     */
    private function attributes(array $authorizedProfile): array
    {
        $available = collect((array) data_get($authorizedProfile, 'available_attributes', []));
        $preferred = ['Wheelchair accessible entrance', 'Onsite services', 'Credit cards', 'Appointment required'];

        return $available
            ->filter(fn (array $attribute): bool => in_array($attribute['displayName'] ?? null, $preferred, true))
            ->map(fn (array $attribute): array => [
                'name' => (string) ($attribute['displayName'] ?? ''),
                'value' => true,
                'status' => 'needs_confirmation',
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<int, string>  $services
     * @return array<int, array{title: string, body: string, status: string}>
     */
    private function googlePosts(string $name, string $category, array $services): array
    {
        $serviceNames = collect($services)->map(fn ($service): string => (string) $service)->values()->all();
        $primaryService = $serviceNames[0] ?? mb_strtolower($category);
        $secondaryService = $serviceNames[1] ?? 'your next visit';

        return [
            [
                'title' => 'Welcome to '.$name,
                'body' => 'Welcome to '.$name.', your local '.mb_strtolower($category).'. '.$this->postServiceSentence($primaryService),
                'status' => 'ready_for_approval',
            ],
            [
                'title' => 'What to expect at your visit',
                'body' => 'At '.$name.' we focus on clear information and gentle care. '.$this->postServiceSentence($secondaryService),
                'status' => 'ready_for_approval',
            ],
            [
                'title' => 'Book your appointment',
                'body' => 'Planning a visit? Contact '.$name.' to ask about '.mb_strtolower($primaryService).' and find a time that suits you.',
                'status' => 'ready_for_approval',
            ],
        ];
    }

    /**
     * @return array<int, string>
     */
    private function photoShotList(string $category): array
    {
        return [
            'Storefront or entrance photo that helps customers find the business.',
            'Reception or waiting area that shows the real environment.',
            ($category !== '' ? mb_strtolower($category).' ' : '').'treatment or service area with no patients in frame.',
            'Team photo with a short caption introducing the people customers will meet.',
            'Before-and-after image only with written patient consent and no identifying details.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function reviewGrowthPlan(): array
    {
        return [
            'steps' => [
                'Ask genuine recent customers for honest reviews through the business\'s own review-request process.',
                'Never offer incentives, gate reviews, or post AI replies without owner approval.',
                'Respond to reviews using Greplio-drafted replies that the owner reviews and publishes.',
                'Review feedback monthly and turn common themes into service or content improvements.',
            ],
            'status' => 'ready_for_approval',
        ];
    }

    private function serviceDescription(string $name): string
    {
        return 'Greplio prepared this as a draft service description for '.$name.'. The owner should confirm the exact wording before it is published.';
    }

    private function postServiceSentence(string $service): string
    {
        return 'We offer '.mb_strtolower($service).' with a personal approach.';
    }

    private function locality(array $authorizedProfile): string
    {
        $address = data_get($authorizedProfile, 'address');
        $value = is_array($address)
            ? (string) ($address['locality'] ?? '')
            : (string) $address;

        return trim(Str::ascii($value));
    }
}

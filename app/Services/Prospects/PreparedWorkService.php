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
        $category = (string) data_get($authorizedProfile, 'primary_category.displayName', data_get($authorizedProfile, 'primary_category.name', ''));
        $preferred = $this->preferredAttributes($category);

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
        $archetype = $this->archetype($category);

        return [
            [
                'title' => 'Welcome to '.$name,
                'body' => 'Welcome to '.$name.', your local '.mb_strtolower($category).'. '.$this->postServiceSentence($primaryService, $archetype),
                'status' => 'ready_for_approval',
            ],
            [
                'title' => $this->postTwoTitle($archetype),
                'body' => $this->postTwoBody($name, $category, $secondaryService, $archetype),
                'status' => 'ready_for_approval',
            ],
            [
                'title' => $this->postThreeTitle($archetype),
                'body' => $this->postThreeBody($name, $primaryService, $archetype),
                'status' => 'ready_for_approval',
            ],
        ];
    }

    /**
     * @return array<int, string>
     */
    private function photoShotList(string $category): array
    {
        return match ($this->archetype($category)) {
            'healthcare' => [
                'Storefront or entrance photo that helps patients find the practice.',
                'Reception or waiting area that shows the real environment.',
                'Treatment or consultation area with no patients in frame.',
                'Team photo with a short caption introducing the people patients will meet.',
                'Before-and-after image only with written patient consent and no identifying details.',
            ],
            'food' => [
                'Storefront or entrance photo that helps customers find the business.',
                'Dining room or seating area that shows the real atmosphere.',
                'Two or three signature dishes or drinks, clearly lit, with no customers in frame.',
                'Team photo with a short caption introducing the people customers will meet.',
                'A short kitchen or preparation photo that shows care and cleanliness.',
            ],
            'beauty' => [
                'Storefront or entrance photo that helps clients find the business.',
                'Reception or salon area that shows the real environment.',
                'Treatment or service area with no clients in frame.',
                'Team photo with a short caption introducing the people clients will meet.',
                'Before-and-after image only with written client consent and no identifying details.',
            ],
            'automotive' => [
                'Storefront or workshop photo that helps customers find the business.',
                'Service bay or workshop that shows the real equipment and workspace.',
                'Waiting area that shows where customers can wait comfortably.',
                'Team photo with a short caption introducing the people customers will meet.',
                'Before-and-after repair image only with the owner’s written consent and no identifying details.',
            ],
            'lodging' => [
                'Building or entrance photo that helps guests find the property.',
                'Reception or lobby that shows the first impression guests receive.',
                'A representative guest room that accurately shows the real room.',
                'A signature amenity such as the dining area, terrace or fitness space.',
                'Team photo with a short caption introducing the people guests will meet.',
            ],
            'home_services' => [
                'Storefront or vehicle photo that helps customers recognise the business.',
                'A completed work example that shows the quality customers can expect.',
                'Team photo with a short caption introducing the people customers will meet.',
                'Equipment or service vehicle photo where it supports customer confidence.',
                'A clearly lit interior or workspace photo with no customers in frame.',
            ],
            'retail' => [
                'Storefront or entrance photo that helps customers find the business.',
                'Interior photo that shows the real layout and atmosphere.',
                'Two or three product or display photos that represent the actual range.',
                'Team photo with a short caption introducing the people customers will meet.',
                'A seasonal or new-arrival photo that keeps the profile current.',
            ],
            'professional' => [
                'Office or storefront photo that helps customers find the business.',
                'Reception or meeting area that shows the real environment.',
                'Team photo with a short caption introducing the people customers will meet.',
                'A photo of a representative workspace or project output with no client information in frame.',
                'A clearly lit entrance photo that makes the business easy to recognise.',
            ],
            default => [
                'Storefront or entrance photo that helps customers find the business.',
                'Interior or workspace photo that shows the real environment.',
                'A representative product or service photo that matches what the business actually offers.',
                'Team photo with a short caption introducing the people customers will meet.',
                'A clearly lit detail photo that helps customers recognise the business.',
            ],
        };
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
        return 'We offer '.mb_strtolower(trim($name)).'.';
    }

    private function postServiceSentence(string $service, string $archetype): string
    {
        return 'We offer '.mb_strtolower($service).($archetype === 'default' ? '' : ' with a personal approach').'.';
    }

    /**
     * @return array<int, string>
     */
    private function preferredAttributes(string $category): array
    {
        return match ($this->archetype($category)) {
            'healthcare' => ['Wheelchair accessible entrance', 'Appointment required', 'Accepts new patients', 'Credit cards'],
            'beauty' => ['Appointment required', 'Wheelchair accessible entrance', 'Credit cards', 'LGBTQ+ friendly'],
            'food' => ['Wheelchair accessible entrance', 'Takeout', 'Dine-in', 'Credit cards'],
            'automotive' => ['Wheelchair accessible entrance', 'Credit cards', 'Onsite services'],
            'lodging' => ['Free Wi-Fi', 'Wheelchair accessible entrance', 'Credit cards', 'Breakfast'],
            'home_services' => ['Onsite services', 'Credit cards', 'Free estimates', 'Wheelchair accessible entrance'],
            'retail' => ['In-store shopping', 'Credit cards', 'Wheelchair accessible entrance'],
            'professional' => ['Appointment required', 'Wheelchair accessible entrance', 'Online appointments'],
            default => ['Wheelchair accessible entrance', 'Credit cards'],
        };
    }

    private function postTwoTitle(string $archetype): string
    {
        return match ($archetype) {
            'healthcare', 'beauty' => 'What to expect at your appointment',
            'food' => 'What to expect when you visit',
            'lodging' => 'What to expect during your stay',
            'home_services', 'professional' => 'What to expect when you book',
            default => 'What we can help you with',
        };
    }

    private function postThreeTitle(string $archetype): string
    {
        return match ($archetype) {
            'healthcare', 'beauty' => 'Book your appointment',
            'food', 'lodging' => 'Plan your visit',
            default => 'Get in touch',
        };
    }

    private function postTwoBody(string $name, string $category, string $service, string $archetype): string
    {
        $lead = match ($archetype) {
            'healthcare', 'beauty' => 'At '.$name.' we focus on clear information and comfortable care.',
            'food' => 'At '.$name.' we keep the menu and service clear so you know what to expect.',
            'lodging' => 'At '.$name.' we keep arrival and amenities clear so your stay is easy.',
            'automotive' => 'At '.$name.' we explain the work clearly before anything is done.',
            'home_services' => 'At '.$name.' we explain the work and timing clearly before we start.',
            'professional' => 'At '.$name.' we keep next steps clear so you know what to expect.',
            default => 'At '.$name.' we keep our offer clear so you know what to expect.',
        };

        return $lead.' '.$this->postServiceSentence($service, $archetype);
    }

    private function postThreeBody(string $name, string $service, string $archetype): string
    {
        return match ($archetype) {
            'healthcare', 'beauty' => 'Planning a visit? Contact '.$name.' to ask about '.mb_strtolower($service).' and find a time that suits you.',
            'food', 'lodging' => 'Planning a visit? Contact '.$name.' to ask about '.mb_strtolower($service).' and check current availability.',
            default => 'Contact '.$name.' to ask about '.mb_strtolower($service).' and how the business can help you.',
        };
    }

    private function archetype(string $category): string
    {
        $value = mb_strtolower(trim($category));

        if ($value === '') {
            return 'default';
        }

        $patterns = [
            'healthcare' => ['dental', 'dentist', 'doctor', 'clinic', 'medical', 'health', 'physio', 'chiropractor', 'veterinary', 'pharmacy', 'optometrist', 'orthodont', 'pediatric'],
            'beauty' => ['salon', 'spa', 'barber', 'hair', 'beauty', 'nail', 'esthetic', 'cosmetic'],
            'food' => ['restaurant', 'cafe', 'coffee', 'bar', 'bakery', 'pizzeria', 'diner', 'bistro', 'pub', 'grill', 'food'],
            'automotive' => ['automotive', 'auto repair', 'car repair', 'mechanic', 'collision', 'tire', 'transmission', 'muffler', 'brake', 'oil change', 'detailing', 'dealership', 'garage'],
            'lodging' => ['hotel', 'motel', 'hostel', 'inn', 'resort', 'bed and breakfast', 'guest house', 'guesthouse'],
            'home_services' => ['hvac', 'plumber', 'plumbing', 'electrician', 'contractor', 'roofing', 'landscaping', 'cleaning', 'handyman', 'pest control', 'heating', 'air conditioning'],
            'retail' => ['shop', 'store', 'boutique', 'market', 'florist', 'grocery', 'jewelry', 'clothing'],
            'professional' => ['marketing', 'agency', 'legal', 'lawyer', 'accountant', 'accounting', 'real estate', 'insurance', 'consulting', 'advertising', 'media', 'design', 'photography', 'qr code'],
        ];

        foreach ($patterns as $archetype => $keywords) {
            if ($this->matchesAny($keywords, $value)) {
                return $archetype;
            }
        }

        return 'default';
    }

    /**
     * @param  array<int, string>  $keywords
     */
    private function matchesAny(array $keywords, string $value): bool
    {
        foreach ($keywords as $keyword) {
            if (preg_match('/\b'.preg_quote($keyword, '/').'/u', $value) === 1) {
                return true;
            }
        }

        return false;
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

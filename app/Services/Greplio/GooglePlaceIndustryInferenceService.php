<?php

namespace App\Services\Greplio;

use App\Constants\IndustryBusinessType;
use Illuminate\Support\Str;

class GooglePlaceIndustryInferenceService
{
    /**
     * @param  array<string, mixed>  $placePayload
     */
    public function infer(array $placePayload): string
    {
        $haystack = Str::of(implode(' ', array_filter([
            data_get($placePayload, 'primaryType'),
            data_get($placePayload, 'primary_type'),
            data_get($placePayload, 'primary_category'),
            data_get($placePayload, 'business_category'),
            data_get($placePayload, 'name'),
            data_get($placePayload, 'displayName.text'),
            implode(' ', $this->strings(data_get($placePayload, 'types', []))),
            implode(' ', $this->strings(data_get($placePayload, 'categories', []))),
        ])))->lower()->replace(['_', '-'], ' ')->toString();

        foreach ($this->keywordMap() as $industry => $keywords) {
            foreach ($keywords as $keyword) {
                if (str_contains($haystack, $keyword)) {
                    return $industry;
                }
            }
        }

        return IndustryBusinessType::OTHER;
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function keywordMap(): array
    {
        return [
            IndustryBusinessType::DENTAL => ['dentist', 'dental'],
            IndustryBusinessType::HEALTHCARE => ['doctor', 'clinic', 'medical', 'hospital', 'health'],
            IndustryBusinessType::MED_SPA => ['med spa', 'medical spa'],
            IndustryBusinessType::BEAUTY_SALON => ['beauty salon', 'hair salon'],
            IndustryBusinessType::SPA_SALON => ['spa', 'salon'],
            IndustryBusinessType::BARBERSHOP => ['barber'],
            IndustryBusinessType::NAIL_SALON => ['nail'],
            IndustryBusinessType::GYM => ['gym'],
            IndustryBusinessType::YOGA_STUDIO => ['yoga'],
            IndustryBusinessType::MARTIAL_ARTS => ['martial arts'],
            IndustryBusinessType::HOTEL => ['hotel', 'lodging'],
            IndustryBusinessType::RESTAURANT => ['restaurant', 'meal takeaway'],
            IndustryBusinessType::CAFE => ['cafe', 'coffee'],
            IndustryBusinessType::BAR_PUB => ['bar', 'pub'],
            IndustryBusinessType::AUTO_REPAIR => ['car repair', 'auto repair'],
            IndustryBusinessType::CAR_DEALERSHIP => ['car dealer'],
            IndustryBusinessType::PLUMBER => ['plumber'],
            IndustryBusinessType::ELECTRICIAN => ['electrician'],
            IndustryBusinessType::HVAC => ['hvac', 'air conditioning'],
            IndustryBusinessType::ROOFING => ['roofing', 'roofer'],
            IndustryBusinessType::CLEANING_SERVICES => ['cleaning'],
            IndustryBusinessType::MOVING_COMPANY => ['moving company', 'mover'],
            IndustryBusinessType::PEST_CONTROL => ['pest control'],
            IndustryBusinessType::LAW_FIRM => ['lawyer', 'law firm', 'attorney'],
            IndustryBusinessType::ACCOUNTING_FIRM => ['accountant', 'accounting'],
            IndustryBusinessType::REAL_ESTATE => ['real estate'],
            IndustryBusinessType::INSURANCE_AGENCY => ['insurance'],
            IndustryBusinessType::FINANCIAL_ADVISOR => ['financial advisor'],
            IndustryBusinessType::VETERINARY => ['veterinary', 'veterinarian'],
            IndustryBusinessType::PET_SERVICES => ['pet'],
            IndustryBusinessType::DAYCARE => ['daycare', 'child care'],
            IndustryBusinessType::EDUCATION_TRAINING => ['school', 'training', 'education'],
            IndustryBusinessType::RETAIL => ['store', 'shop', 'retail'],
        ];
    }

    /**
     * @return array<int, string>
     */
    private function strings(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        return array_values(array_filter(array_map(
            fn (mixed $value): ?string => is_string($value) || is_numeric($value) ? (string) $value : null,
            $values,
        )));
    }
}

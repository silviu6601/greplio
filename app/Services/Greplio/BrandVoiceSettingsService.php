<?php

namespace App\Services\Greplio;

use App\Constants\BrandVoiceResponseLength;
use App\Constants\BrandVoiceTone;
use App\Models\BrandVoiceSetting;
use App\Models\Tenant;

class BrandVoiceSettingsService
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function updateForTenant(Tenant $tenant, array $data): BrandVoiceSetting
    {
        $existingSetting = BrandVoiceSetting::query()
            ->where('tenant_id', $tenant->id)
            ->first();

        return BrandVoiceSetting::query()->updateOrCreate([
            'tenant_id' => $tenant->id,
        ], [
            'tone' => BrandVoiceTone::normalize($data['tone'] ?? $existingSetting?->tone ?? BrandVoiceTone::CALM_WARM_CASUAL_PROFESSIONAL),
            'response_length_preference' => $data['response_length_preference'] ?? $existingSetting?->response_length_preference ?? BrandVoiceResponseLength::MEDIUM,
            'approved_phrases' => $this->cleanPhrases($data['approved_phrases'] ?? $existingSetting?->approved_phrases ?? []),
            'forbidden_phrases' => $this->cleanPhrases($data['forbidden_phrases'] ?? $existingSetting?->forbidden_phrases ?? []),
            'compliance_notes' => $data['compliance_notes'] ?? $existingSetting?->compliance_notes,
            'default_apology_style' => $data['default_apology_style'] ?? $existingSetting?->default_apology_style,
        ]);
    }

    public function summaryForTenant(Tenant $tenant): ?string
    {
        $setting = $this->settingForTenant($tenant);

        return $setting?->summary();
    }

    public function settingForTenant(Tenant $tenant): ?BrandVoiceSetting
    {
        return BrandVoiceSetting::query()
            ->where('tenant_id', $tenant->id)
            ->first();
    }

    /**
     * @param  array<int, mixed>  $phrases
     * @return array<int, string>
     */
    private function cleanPhrases(array $phrases): array
    {
        return array_values(array_filter(array_map(
            fn (mixed $phrase): string => trim((string) $phrase),
            $phrases,
        )));
    }
}

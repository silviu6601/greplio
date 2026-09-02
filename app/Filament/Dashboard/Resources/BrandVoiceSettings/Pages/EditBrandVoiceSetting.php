<?php

namespace App\Filament\Dashboard\Resources\BrandVoiceSettings\Pages;

use App\Constants\BrandVoiceTone;
use App\Constants\GreplioVisual;
use App\Filament\Dashboard\Resources\BrandVoiceSettings\BrandVoiceSettingResource;
use App\Models\AiReplySetting;
use App\Services\Greplio\GoogleMediaLibraryService;
use App\Services\Greplio\IndustryOnboardingPackService;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\EditRecord;

class EditBrandVoiceSetting extends EditRecord
{
    protected static string $resource = BrandVoiceSettingResource::class;

    private ?string $industry = null;

    /**
     * @var array<string, mixed>
     */
    private array $aiReplySettings = [];

    public function getTitle(): string
    {
        return __('Brand Voice');
    }

    public function getSubheading(): ?string
    {
        return __('Tell Greplio what kind of business this is, how replies should sound, and when AI draft replies are allowed.');
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            BrandVoiceSettingResource::getUrl() => __('Brand Voice'),
            __('Brand Voice'),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()->visible(false),
        ];
    }

    protected function getSaveFormAction(): Action
    {
        return parent::getSaveFormAction()
            ->label(__('Save Brand Voice'));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $aiReplySetting = BrandVoiceSettingResource::aiReplySettingForCurrentTenant();

        $data['industry'] = BrandVoiceSettingResource::industryForCurrentTenant();
        $data['tone'] = BrandVoiceTone::normalize($data['tone'] ?? null);
        $data['approved_phrases'] = $this->mergePhrases($data['approved_phrases'] ?? [], $aiReplySetting->approved_phrases ?? []);
        $data['forbidden_phrases'] = $this->mergePhrases($data['forbidden_phrases'] ?? [], $aiReplySetting->forbidden_phrases ?? []);
        $data['ai_enabled'] = $aiReplySetting->enabled;
        $data['ai_approval_mode'] = $aiReplySetting->approval_mode;
        $data['ai_require_approval_for_rating_lte'] = $aiReplySetting->require_approval_for_rating_lte;
        $data['ai_allow_ai_for_high_risk'] = $aiReplySetting->allow_ai_for_high_risk;
        $data['ai_allow_ai_for_critical_risk'] = $aiReplySetting->allow_ai_for_critical_risk;

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['people_policy'] = $data['people_policy'] ?: GreplioVisual::PEOPLE_NATURAL_LIFESTYLE;
        $data['environment_policy'] = $data['environment_policy'] ?: 'neutral';
        $data['ai_image_policy'] = $data['ai_image_policy'] ?: GreplioVisual::AI_POLICY_AI_ALLOWED;
        $data['tone'] = BrandVoiceTone::normalize($data['tone'] ?? null);
        $this->industry = $data['industry'] ?? null;
        $this->aiReplySettings = $this->extractAiReplySettings($data);

        return $data;
    }

    protected function afterSave(): void
    {
        $this->annotateMedia();

        if ($this->industry === null) {
            $this->saveAiReplySettings();

            return;
        }

        app(IndustryOnboardingPackService::class)->applyDefaultsToTenant(
            Filament::getTenant(),
            $this->industry,
            [
                'apply_brand_voice' => false,
                'metadata' => [
                    'source' => 'manually_selected',
                ],
            ],
        );

        $this->saveAiReplySettings();
    }

    private function annotateMedia(): void
    {
        $service = app(GoogleMediaLibraryService::class);
        foreach ($this->record->getMedia(GreplioVisual::COLLECTION_BUSINESS_IMAGES) as $media) {
            $service->annotateExisting($media, GreplioVisual::MEDIA_GENERAL);
        }
        foreach ($this->record->getMedia(GreplioVisual::COLLECTION_BUSINESS_LOGO) as $media) {
            $service->annotateExisting($media, GreplioVisual::MEDIA_LOGO);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function extractAiReplySettings(array &$data): array
    {
        $settings = [
            'enabled' => (bool) ($data['ai_enabled'] ?? false),
            'approval_mode' => $data['ai_approval_mode'] ?? AiReplySetting::APPROVAL_ALWAYS_REVIEW,
            'require_approval_for_rating_lte' => (int) ($data['ai_require_approval_for_rating_lte'] ?? 3),
            'allow_ai_for_high_risk' => (bool) ($data['ai_allow_ai_for_high_risk'] ?? true),
            'allow_ai_for_critical_risk' => (bool) ($data['ai_allow_ai_for_critical_risk'] ?? false),
            'approved_phrases' => [],
            'forbidden_phrases' => [],
        ];

        unset(
            $data['industry'],
            $data['ai_enabled'],
            $data['ai_approval_mode'],
            $data['ai_require_approval_for_rating_lte'],
            $data['ai_allow_ai_for_high_risk'],
            $data['ai_allow_ai_for_critical_risk'],
        );

        return $settings;
    }

    private function saveAiReplySettings(): void
    {
        AiReplySetting::query()->updateOrCreate([
            'tenant_id' => Filament::getTenant()->id,
            'location_id' => null,
        ], $this->aiReplySettings);
    }

    /**
     * @param  array<int, string>  $brandVoicePhrases
     * @param  array<int, string>  $aiReplyPhrases
     * @return array<int, string>
     */
    private function mergePhrases(array $brandVoicePhrases, array $aiReplyPhrases): array
    {
        return collect([...$brandVoicePhrases, ...$aiReplyPhrases])
            ->filter(fn (?string $phrase): bool => filled($phrase))
            ->unique()
            ->values()
            ->all();
    }
}

<?php

namespace App\Filament\Admin\Resources\MarketingPosts\Pages;

use App\Constants\MarketingPostStatus;
use App\Filament\Admin\Resources\MarketingPosts\MarketingPostResource;
use App\Models\MarketingContentPillar;
use App\Models\MarketingMedia;
use App\Models\MarketingPost;
use App\Services\Greplio\Marketing\MarketingPlatformVariantBuilder;
use App\Services\Greplio\Marketing\MarketingSocialContentGenerator;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class CreateMarketingPost extends CreateRecord
{
    protected static string $resource = MarketingPostResource::class;

    public function getSubheading(): ?string
    {
        return __('Type an idea, or let AI draft the post from a Greplio content pillar. Nothing publishes without your action in review mode.');
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['created_by'] = auth()->id();
        $data['source'] = $data['source'] ?? 'manual';
        $data['status'] = $data['status'] ?? MarketingPostStatus::DRAFT->value;
        $data['hashtags'] = $this->parseHashtags($data['hashtags_text'] ?? null);

        unset($data['hashtags_text'], $data['generate_image_with_ai']);

        return $data;
    }

    protected function handleRecordCreation(array $data): Model
    {
        /** @var MarketingPost $record */
        $record = static::getModel()::create($data);

        app(MarketingPlatformVariantBuilder::class)->sync($record, []);
        $this->storeManualImage($record, $data);

        return $record;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('generateWithAi')
                ->label(__('Generate with AI'))
                ->icon('heroicon-o-sparkles')
                ->action(function (): void {
                    $data = $this->form->getState();
                    $created = static::getModel()::create(array_merge(
                        $this->mutateFormDataBeforeCreate($data),
                        ['status' => MarketingPostStatus::DRAFT->value, 'source' => 'ai'],
                    ));
                    $record = MarketingPost::query()->findOrFail($created->getKey());

                    app(MarketingPlatformVariantBuilder::class)->sync($record, []);

                    $result = app(MarketingSocialContentGenerator::class)
                        ->generate($record, ['pillar_key' => MarketingContentPillar::query()
                            ->whereKey($record->content_pillar_id)
                            ->value('key')]);

                    Notification::make()
                        ->title($result['ok'] ? __('Content generated') : __('Generation failed'))
                        ->body($result['ok']
                            ? __('Review the draft and platform variants, then schedule or publish.')
                            : (string) $result['error'])
                        ->{$result['ok'] ? 'success' : 'danger'}()
                        ->send();

                    $this->redirect(EditMarketingPost::getUrl(['record' => $record]));
                }),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function parseHashtags(?string $value): array
    {
        if (blank($value)) {
            return [];
        }

        return collect(explode(',', $value))
            ->map(static fn (string $tag): string => trim($tag))
            ->filter()
            ->map(static fn (string $tag): string => Str::startsWith($tag, '#') ? $tag : '#'.$tag)
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function storeManualImage(MarketingPost $record, array $data): void
    {
        $path = $data['manual_image'] ?? null;

        if (! is_string($path) || $path === '') {
            return;
        }

        MarketingMedia::query()->create([
            'marketing_post_id' => $record->getKey(),
            'type' => 'image',
            'disk' => 'public',
            'storage_path' => $path,
            'mime' => null,
            'alt_text' => $record->internal_title,
            'status' => 'ready',
        ]);
    }
}

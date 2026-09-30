<?php

namespace App\Filament\Admin\Resources\MarketingPosts\Pages;

use App\Constants\MarketingPostStatus;
use App\Filament\Admin\Resources\MarketingPosts\MarketingPostResource;
use App\Models\MarketingPost;
use App\Services\Greplio\Marketing\MarketingBundleSocialService;
use App\Services\Greplio\Marketing\MarketingImageGenerator;
use App\Services\Greplio\Marketing\MarketingPlatformVariantBuilder;
use App\Services\Greplio\Marketing\MarketingSocialContentGenerator;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Str;

class EditMarketingPost extends EditRecord
{
    protected static string $resource = MarketingPostResource::class;

    public function getSubheading(): ?string
    {
        return __('Review AI output, edit every platform variant, then schedule or publish. Publishing goes through bundle.social.');
    }

    /**
     * Typed accessor for the record being edited (Filament's $record property
     * is typed as Model|int|string|null).
     */
    private function post(): MarketingPost
    {
        $record = $this->getRecord();

        return $record instanceof MarketingPost
            ? $record
            : MarketingPost::query()->findOrFail($record->getKey());
    }

    public function getTitle(): string
    {
        return (string) $this->post()->internal_title;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['hashtags'] = $this->parseHashtags($data['hashtags_text'] ?? null);

        unset($data['hashtags_text'], $data['generate_image_with_ai'], $data['manual_image']);

        return $data;
    }

    protected function afterSave(): void
    {
        app(MarketingPlatformVariantBuilder::class)->sync($this->post()->refresh(), []);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('generateCopy')
                ->label(__('Generate copy'))
                ->icon('heroicon-o-sparkles')
                ->requiresConfirmation()
                ->action(function (): void {
                    $result = app(MarketingSocialContentGenerator::class)
                        ->generate($this->post()->refresh(), [
                            'pillar_key' => $this->post()->pillar?->key,
                            'max_regenerations' => 0,
                        ]);

                    $this->notifyGeneration($result['ok'], $result['error']);
                    $this->post()->refresh();
                }),
            Action::make('improveCopy')
                ->label(__('Improve copy'))
                ->icon('heroicon-o-pencil-square')
                ->schema([
                    Textarea::make('instruction')
                        ->label(__('What should change?'))
                        ->required()
                        ->default('Make it clearer and more useful. Keep the same facts.'),
                ])
                ->action(function (array $data): void {
                    $result = app(MarketingSocialContentGenerator::class)
                        ->rewrite($this->post()->refresh(), (string) $data['instruction']);

                    if (! $result['ok'] || $result['text'] === null) {
                        $this->notifyGeneration(false, $result['error']);

                        return;
                    }

                    $this->record->forceFill(['core_copy' => $result['text']])->save();
                    app(MarketingPlatformVariantBuilder::class)->sync($this->post()->refresh(), []);
                    $this->notifyGeneration(true, null);
                }),
            Action::make('generateImage')
                ->label(__('Generate image'))
                ->icon('heroicon-o-photo')
                ->requiresConfirmation()
                ->action(function (): void {
                    $post = $this->post()->refresh();
                    $result = app(MarketingImageGenerator::class)->generate(
                        $post,
                        $post->prompt_snapshot['image_concept'] ?? null,
                        $post->prompt_snapshot['image_alt_text'] ?? null,
                    );

                    Notification::make()
                        ->title($result['ok'] ? __('Image generated') : __('Image generation failed'))
                        ->body($result['error'])
                        ->{$result['ok'] ? 'success' : 'danger'}()
                        ->send();
                }),
            Action::make('schedule')
                ->label(__('Schedule / publish'))
                ->icon('heroicon-o-calendar-days')
                ->requiresConfirmation()
                ->modalDescription(__('Greplio submits this post to bundle.social for the connected channels. The global external-write gate must be enabled.'))
                ->action(function (): void {
                    $post = $this->post()->refresh();
                    $post->forceFill(['status' => MarketingPostStatus::SCHEDULED->value])->save();

                    $result = app(MarketingBundleSocialService::class)->submit($post);

                    Notification::make()
                        ->title($result['ok'] ? __('Submitted to bundle.social') : __('Publishing needs attention'))
                        ->body($result['error'] ?? $result['status'])
                        ->{$result['ok'] ? 'success' : 'warning'}()
                        ->send();

                    $this->post()->refresh();
                }),
            Action::make('syncRemote')
                ->label(__('Sync remote state'))
                ->icon('heroicon-o-arrow-path-rounded-square')
                ->visible(fn (): bool => filled($this->post()->bundle_post_id))
                ->action(function (): void {
                    $result = app(MarketingBundleSocialService::class)->reconcile($this->post()->refresh());

                    Notification::make()
                        ->title($result['ok'] ? __('Remote state synced') : __('Sync failed'))
                        ->body($result['status'])
                        ->{$result['ok'] ? 'success' : 'danger'}()
                        ->send();

                    $this->post()->refresh();
                }),
            Action::make('retryPublish')
                ->label(__('Retry failed publish'))
                ->icon('heroicon-o-arrow-path')
                ->visible(fn (): bool => in_array($this->post()->status, [
                    MarketingPostStatus::FAILED->value,
                    MarketingPostStatus::NEEDS_ATTENTION->value,
                ], true))
                ->action(function (): void {
                    $result = app(MarketingBundleSocialService::class)->retry($this->post()->refresh());

                    Notification::make()
                        ->title($result['ok'] ? __('Retry submitted') : __('Retry failed'))
                        ->body($result['error'] ?? $result['status'])
                        ->{$result['ok'] ? 'success' : 'danger'}()
                        ->send();

                    $this->post()->refresh();
                }),
            Action::make('cancelScheduled')
                ->label(__('Cancel scheduled post'))
                ->icon('heroicon-o-x-circle')
                ->color('danger')
                ->requiresConfirmation()
                ->modalDescription(__('The remote scheduled post is cancelled in bundle.social first. Published posts are never deleted from the platform.'))
                ->visible(fn (): bool => in_array($this->post()->status, [
                    MarketingPostStatus::SCHEDULED->value,
                    MarketingPostStatus::READY->value,
                ], true))
                ->action(function (): void {
                    $result = app(MarketingBundleSocialService::class)->cancel($this->post()->refresh());

                    Notification::make()
                        ->title($result['ok'] ? __('Scheduled post cancelled') : __('Cancel failed'))
                        ->body($result['error'])
                        ->{$result['ok'] ? 'success' : 'danger'}()
                        ->send();

                    $this->post()->refresh();
                }),
            Action::make('duplicate')
                ->label(__('Duplicate'))
                ->icon('heroicon-o-document-duplicate')
                ->action(function () {
                    $copy = $this->post()->replicate(['uuid', 'bundle_post_id', 'bundle_reference_key', 'bundle_status', 'published_at', 'failed_at']);
                    $copy->uuid = (string) Str::uuid();
                    $copy->internal_title = $this->post()->internal_title.' (copy)';
                    $copy->status = MarketingPostStatus::DRAFT->value;
                    $copy->save();

                    foreach ($this->post()->variants as $variant) {
                        $copy->variants()->create($variant->only([
                            'platform', 'title', 'text', 'description', 'first_comment', 'payload_json', 'status',
                        ]));
                    }

                    return redirect(EditMarketingPost::getUrl(['record' => $copy]));
                }),
            DeleteAction::make()
                ->visible(fn (): bool => blank($this->post()->bundle_post_id)),
        ];
    }

    private function notifyGeneration(bool $ok, ?string $error): void
    {
        Notification::make()
            ->title($ok ? __('Content generated') : __('Generation failed'))
            ->body($error ?? __('Review the generated content before publishing.'))
            ->{$ok ? 'success' : 'danger'}()
            ->send();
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
}

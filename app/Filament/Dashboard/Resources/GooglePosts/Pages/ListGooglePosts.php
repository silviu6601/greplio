<?php

namespace App\Filament\Dashboard\Resources\GooglePosts\Pages;

use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Filament\Dashboard\Support\HasGoogleContentSubNavigation;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

class ListGooglePosts extends ListRecords
{
    use HasPageHelp;
    use HasGoogleContentSubNavigation;

    protected string $pageHelpKey = 'google_posts';

    protected static string $resource = GooglePostResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Draft, review, and publish Google Business Profile posts with AI text, images, and scheduling. Greplio never posts automatically.'));
    }

    protected function getHeaderActions(): array
    {
        return [
            ...$this->googleContentSubNavigation('posts'),
            CreateAction::make()
                ->label(__('Create Google post')),
        ];
    }
}

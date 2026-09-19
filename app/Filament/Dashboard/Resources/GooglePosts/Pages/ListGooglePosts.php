<?php

namespace App\Filament\Dashboard\Resources\GooglePosts\Pages;

use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Filament\Dashboard\Resources\LocationContentIdeas\LocationContentIdeaResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Filament\Dashboard\Widgets\GoogleContentManagerWidget;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ListRecords;
use Filament\Widgets\Widget;
use Filament\Widgets\WidgetConfiguration;
use Illuminate\Contracts\Support\Htmlable;

class ListGooglePosts extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'google_posts';

    protected static string $resource = GooglePostResource::class;

    /**
     * @return array<class-string<Widget> | WidgetConfiguration>
     */
    public function getHeaderWidgets(): array
    {
        return [
            GoogleContentManagerWidget::class,
        ];
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Draft, review, and publish Google Business Profile posts with AI text, images, and scheduling. Greplio never posts automatically.'));
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label(__('Create Google post')),
            Action::make('sources')
                /*
                 * Step 29A — business facts and customer-approved sources are
                 * a secondary surface behind Google Posts, not a primary
                 * customer job. Content Ideas owns "what to publish".
                 */
                ->label(__('Content sources'))
                ->icon('heroicon-o-light-bulb')
                ->color('gray')
                ->tooltip(__('Business facts and ideas Greplio can use to prepare posts.'))
                ->url(fn (): string => LocationContentIdeaResource::getUrl('index', [], true, 'dashboard', tenant: Filament::getTenant())),
        ];
    }
}

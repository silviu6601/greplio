<?php

namespace App\Filament\Dashboard\Resources\GooglePosts\Pages;

use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Filament\Dashboard\Resources\LocationContentIdeas\LocationContentIdeaResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Filament\Dashboard\Widgets\GooglePostConnectionNotice;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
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
     * Step 29D — Google Posts is an execution workspace: title, one create
     * action, then the posts themselves. The only header extra is a compact
     * notice when a location genuinely cannot publish because Google is not
     * connected; it renders nothing when every location can publish.
     *
     * @return array<class-string<Widget> | WidgetConfiguration>
     */
    public function getHeaderWidgets(): array
    {
        return app(GooglePostConnectionNotice::class)->notice() === null
            ? []
            : [GooglePostConnectionNotice::class];
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Draft, review, schedule, and publish your Google Business Profile posts.'));
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label(__('Create Google post')),
            /*
             * Step 29B — Content Ideas owns "what to publish". Business facts
             * and customer-approved sources stay reachable as a secondary
             * control surface, but they no longer compete with the customer's
             * publishing task.
             */
            ActionGroup::make([
                Action::make('sources')
                    ->label(__('Content sources'))
                    ->icon('heroicon-o-light-bulb')
                    ->tooltip(__('Business facts and ideas Greplio can use to prepare posts.'))
                    ->url(fn (): string => LocationContentIdeaResource::getUrl('index', [], true, 'dashboard', tenant: Filament::getTenant())),
            ])
                ->label(__('More'))
                ->icon('heroicon-o-ellipsis-horizontal')
                ->color('gray'),
        ];
    }
}

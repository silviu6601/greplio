<?php

namespace App\Filament\Dashboard\Pages;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Filament\Dashboard\Resources\LocationContentIdeas\LocationContentIdeaResource;
use App\Filament\Dashboard\Resources\LocationGrowthPlans\LocationGrowthPlanResource;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\LocationSeoSuggestionResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Services\Greplio\ContentIdeas\ContentOpportunityPoolService;
use App\Services\Greplio\GoogleContentSummaryService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use UnitEnum;

class GoogleContent extends Page
{
    use HasPageHelp;

    protected static BackedEnum|string|null $navigationIcon = Heroicon::OutlinedNewspaper;

    protected static ?int $navigationSort = 19;

    protected static bool $shouldRegisterNavigation = false;

    protected static string|UnitEnum|null $navigationGroup = 'Growth Assets';

    protected static ?string $title = 'Google Content';

    protected string $view = 'filament.dashboard.google-content.cards';

    protected string $pageHelpKey = 'google_content';

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Give Greplio accurate business information, review useful suggestions, and prepare Google Business Profile posts.'));
    }

    /**
     * @return array<string, mixed>
     */
    public function getViewData(): array
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null) {
            return $this->emptySummary();
        }

        $summary = app(GoogleContentSummaryService::class)->summary($tenant, $user);

        return array_merge($summary, [
            'sourcesUrl' => LocationContentIdeaResource::getUrl('index'),
            'addSourceUrl' => LocationContentIdeaResource::getUrl('create'),
            'suggestionsUrl' => app(ContentOpportunityPoolService::class)->enabled()
                ? ContentIdeas::getUrl()
                : LocationSeoSuggestionResource::getUrl('index'),
            'postsUrl' => GooglePostResource::getUrl('index'),
            'createPostUrl' => GooglePostResource::getUrl('create'),
            'businessFactsUrl' => LocationGrowthPlanResource::getUrl('index'),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('addSource')
                ->label(__('Add source'))
                ->icon('heroicon-o-plus-circle')
                ->url(LocationContentIdeaResource::getUrl('create')),
            Action::make('createPost')
                ->label(__('Create post'))
                ->icon('heroicon-o-paper-airplane')
                ->color('success')
                ->url(GooglePostResource::getUrl('create')),
        ];
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user() !== null
            && app(TenantPermissionService::class)->tenantUserHasPermissionTo(Filament::getTenant(), auth()->user(), TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS);
    }

    public static function getNavigationLabel(): string
    {
        return __('Google Content');
    }

    /**
     * @return array<string, mixed>
     */
    private function emptySummary(): array
    {
        return [
            'sources' => ['available' => 0, 'use_soon' => 0],
            'suggestions' => ['best' => 0, 'needs_verification' => 0],
            'posts' => ['drafts' => 0, 'ready' => 0, 'scheduled' => 0, 'published' => 0],
            'sourcesUrl' => '#',
            'addSourceUrl' => '#',
            'suggestionsUrl' => '#',
            'postsUrl' => '#',
            'createPostUrl' => '#',
            'businessFactsUrl' => '#',
        ];
    }
}

<?php

namespace App\Filament\Dashboard\Pages;

use App\Services\LocationAccessService;
use App\Services\LocationContext;
use App\Services\LocationOnboardingService;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Livewire\Attributes\Locked;

/** What a business screen shows while the workspace has no business yet, so the sidebar stays complete. */
class BusinessNeeded extends Page
{
    /** Sidebar label and what the screen will hold, keyed by the label's slug. */
    public const FEATURES = [
        'home' => ['Home', 'What needs your attention and what I have done for your business.'],
        'growth-opportunities' => ['Growth Opportunities', 'The changes most likely to help customers find and choose you.'],
        'keyword-research' => ['Keyword Research', 'What customers search for when they look for a business like yours.'],
        'competitor-intelligence' => ['Competitor Intelligence', 'The businesses customers see next to yours and how you compare.'],
        'google-maps-rankings' => ['Google Maps Rankings', 'Where your business appears on Google Maps around you.'],
        'business-profile' => ['Business Profile', 'The details customers see about your business on Google.'],
        'categories' => ['Categories', 'The categories that tell Google what your business does.'],
        'services' => ['Services', 'The services listed on your Google Business Profile.'],
        'products' => ['Products', 'The products you want customers to know about.'],
        'reviews' => ['Reviews', 'What customers say about you, with reply drafts for you to check.'],
        'get-more-reviews' => ['Get More Reviews', 'A simple way to ask your customers for honest reviews.'],
        'posts-calendar' => ['Posts & Calendar', 'Google posts for your business, prepared for your approval.'],
        'photos-media' => ['Photos & Media', 'The photos customers see on your Google Business Profile.'],
        'profile-protection' => ['Profile Protection', 'Changes made to your Google Business Profile that you should know about.'],
        'performance' => ['Performance', 'Calls, website clicks and direction requests reported by Google.'],
        'reports' => ['Reports', 'Your business growth reports.'],
        'business-twin' => ['Business Twin', 'What I know about your business and when I last updated it.'],
    ];

    protected static ?string $slug = 'start/{feature}';

    protected string $view = 'filament.dashboard.pages.business-needed';

    #[Locked]
    public string $feature;

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public function mount(string $feature): void
    {
        abort_unless(isset(self::FEATURES[$feature]), 404);
        $this->feature = $feature;

        if (app(LocationContext::class)->current(auth()->user(), Filament::getTenant()) !== null) {
            $this->redirect(Dashboard::getUrl());
        }
    }

    public function getTitle(): string
    {
        return __(self::FEATURES[$this->feature][0]);
    }

    public function explanation(): string
    {
        return __(self::FEATURES[$this->feature][1]);
    }

    public function canCreateLocation(): bool
    {
        return app(LocationAccessService::class)->canCreate(auth()->user(), Filament::getTenant());
    }

    public function setupStarted(): bool
    {
        return app(LocationOnboardingService::class)->pendingFor(auth()->user(), Filament::getTenant())->isNotEmpty();
    }
}

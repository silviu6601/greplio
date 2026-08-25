<?php

namespace App\Filament\Dashboard\Support;

use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Filament\Dashboard\Resources\LocationContentIdeas\LocationContentIdeaResource;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\LocationSeoSuggestionResource;
use Filament\Actions\Action;

/**
 * Consistent Sources | Suggestions | Posts sub-navigation for the three
 * Google Content areas. Customer labels only; routes/classes unchanged.
 */
trait HasGoogleContentSubNavigation
{
    /**
     * @return array<int, Action>
     */
    protected function googleContentSubNavigation(string $active): array
    {
        return [
            Action::make('gcSources')
                ->label(__('Sources'))
                ->link()
                ->icon($active === 'sources' ? 'heroicon-o-document-text' : 'heroicon-o-chevron-right')
                ->color($active === 'sources' ? 'primary' : 'gray')
                ->url(LocationContentIdeaResource::getUrl('index')),
            Action::make('gcSuggestions')
                ->label(__('Suggestions'))
                ->link()
                ->icon($active === 'suggestions' ? 'heroicon-o-sparkles' : 'heroicon-o-chevron-right')
                ->color($active === 'suggestions' ? 'primary' : 'gray')
                ->url(LocationSeoSuggestionResource::getUrl('index')),
            Action::make('gcPosts')
                ->label(__('Posts'))
                ->link()
                ->icon($active === 'posts' ? 'heroicon-o-newspaper' : 'heroicon-o-chevron-right')
                ->color($active === 'posts' ? 'primary' : 'gray')
                ->url(GooglePostResource::getUrl('index')),
        ];
    }
}

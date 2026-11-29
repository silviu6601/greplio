<?php

namespace App\Filament\Dashboard\Support;

use Filament\Actions\Action;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;

trait HasPageHelp
{
    protected function howItWorksAction(): Action
    {
        return Action::make('howItWorks')
            ->label(__('How it works?'))
            ->link()
            ->icon('heroicon-o-question-mark-circle')
            ->modalHeading(__('How it works?'))
            ->modalDescription($this->howItWorksDescription())
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->modalContent(fn (): HtmlString => new HtmlString(view('filament.dashboard.support.page-help-modal', [
                'content' => $this->howItWorksContent(),
            ])->render()));
    }

    protected function getHowItWorksHeaderAction(): Action
    {
        return $this->howItWorksAction();
    }

    protected function getHowItWorksHiddenAction(): Action
    {
        return $this->howItWorksAction()->hidden();
    }

    public function getInlineHelpLink(): Htmlable
    {
        return new HtmlString(view('filament.dashboard.support.inline-help-trigger', [
            'content' => $this->howItWorksContent(),
        ])->render());
    }

    public function subheadingWithHelp(?string $text): string|Htmlable|null
    {
        if ($text === null) {
            return null;
        }

        return new HtmlString(e($text).$this->getInlineHelpLink());
    }

    protected function howItWorksContent(): string
    {
        $key = property_exists($this, 'pageHelpKey') ? $this->pageHelpKey : 'default';

        return self::pageHelpContent($key);
    }

    protected function howItWorksDescription(): ?string
    {
        $key = property_exists($this, 'pageHelpKey') ? $this->pageHelpKey : 'default';

        return self::pageHelpDescription($key);
    }

    public static function pageHelpContent(string $key): string
    {
        $all = self::allHelpContent();

        return $all[$key]['content'] ?? $all['default']['content'];
    }

    public static function pageHelpDescription(string $key): ?string
    {
        $all = self::allHelpContent();

        return $all[$key]['description'] ?? $all['default']['description'];
    }

    /**
     * @return array<string, array{description: string, content: string}>
     */
    private static function allHelpContent(): array
    {
        return [
            'default' => [
                'description' => '',
                'content' => '<p>'.__('This page helps you manage an important part of your Greplio workspace.').'</p>',
            ],
            'dashboard' => [
                'description' => __('Your starting point in Greplio.'),
                'content' => '<p>'.__('Add your first business location to begin. Greplio will then help you manage your Google Business Profile and collect genuine reviews.').'</p>',
            ],
            'users' => [
                'description' => __('Manage who can access your workspace.'),
                'content' => '<p>'.__('Control who can access your Greplio workspace and what they can do.').'</p>',
            ],
            'invitations' => [
                'description' => __('Invite teammates to your workspace.'),
                'content' => '<p>'.__('Send invitations to bring new team members into your Greplio workspace.').'</p>',
            ],
            'invitations_create' => [
                'description' => __('Invite a new teammate.'),
                'content' => '<p>'.__('Enter an email address and choose a role to invite a teammate to your workspace.').'</p>',
            ],
            'billing' => [
                'description' => __('Manage your subscription, invoices, and payments.'),
                'content' => '<p>'.__('Review your plan, update payment details, and download invoices.').'</p>',
            ],
        ];
    }
}

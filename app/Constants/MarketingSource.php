<?php

namespace App\Constants;

enum MarketingSource: string
{
    case MANUAL = 'manual';
    case AI = 'ai';
    case AUTOMATION = 'automation';
    case BLOG_POST = 'blog_post';

    public function label(): string
    {
        return match ($this) {
            self::MANUAL => 'Manual',
            self::AI => 'AI generated',
            self::AUTOMATION => 'Automation',
            self::BLOG_POST => 'Blog article promotion',
        };
    }
}

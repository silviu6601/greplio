<?php

namespace App\Constants;

/**
 * Social platforms Greplio corporate marketing can target through
 * bundle.social.
 *
 * Capability values come from the current bundle.social documentation
 * (platform parameters + per-platform pages). The enum value is Greplio's
 * stable local identifier; bundlePlatform() maps it to the bundle.social
 * socialAccountType / data key.
 */
enum MarketingPlatform: string
{
    case LINKEDIN = 'LINKEDIN';
    case FACEBOOK = 'FACEBOOK';
    case INSTAGRAM = 'INSTAGRAM';
    case X = 'X';
    case THREADS = 'THREADS';
    case BLUESKY = 'BLUESKY';
    case GOOGLE_BUSINESS = 'GOOGLE_BUSINESS';
    case PINTEREST = 'PINTEREST';
    case MASTODON = 'MASTODON';
    case REDDIT = 'REDDIT';

    public function bundlePlatform(): string
    {
        return match ($this) {
            self::X => 'TWITTER',
            default => $this->value,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::LINKEDIN => 'LinkedIn',
            self::FACEBOOK => 'Facebook',
            self::INSTAGRAM => 'Instagram',
            self::X => 'X',
            self::THREADS => 'Threads',
            self::BLUESKY => 'Bluesky',
            self::GOOGLE_BUSINESS => 'Google Business Profile',
            self::PINTEREST => 'Pinterest',
            self::MASTODON => 'Mastodon',
            self::REDDIT => 'Reddit',
        };
    }

    /**
     * bundle.social rejects posts without media on these platforms.
     */
    public function requiresMedia(): bool
    {
        return in_array($this, [self::INSTAGRAM, self::PINTEREST], true);
    }

    public function textLimit(): int
    {
        return match ($this) {
            self::X => 280,
            self::BLUESKY => 300,
            self::THREADS => 500,
            self::MASTODON => 500,
            self::PINTEREST => 500,
            self::GOOGLE_BUSINESS => 1500,
            self::INSTAGRAM => 2200,
            self::LINKEDIN => 3000,
            self::REDDIT => 300,
            self::FACEBOOK => 63206,
        };
    }

    /**
     * Networks where a first comment is a supported (and useful) pattern.
     */
    public function supportsFirstComment(): bool
    {
        return in_array($this, [self::INSTAGRAM, self::FACEBOOK], true);
    }

    public function hashtagGuidance(): string
    {
        return match ($this) {
            self::LINKEDIN => '0-3 focused hashtags at the end.',
            self::FACEBOOK => '0-2 hashtags; keep them natural.',
            self::INSTAGRAM => '3-6 relevant hashtags.',
            self::X => '0-1 hashtag; avoid hashtag stuffing.',
            self::THREADS => '0-2 hashtags.',
            self::BLUESKY => '0-1 hashtag.',
            self::GOOGLE_BUSINESS => 'No hashtags.',
            self::PINTEREST => '0-3 topical hashtags in the description.',
            self::MASTODON => '0-3 hashtags.',
            self::REDDIT => 'No hashtags.',
        };
    }

    /**
     * Platforms offered as V1 defaults in the marketing UI. Others remain
     * available but are not pre-selected.
     *
     * @return array<int, self>
     */
    public static function v1Defaults(): array
    {
        return [self::LINKEDIN, self::FACEBOOK, self::INSTAGRAM, self::X];
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $platform): string => $platform->value, self::cases());
    }

    public static function fromBundle(?string $bundlePlatform): ?self
    {
        if (blank($bundlePlatform)) {
            return null;
        }

        $normalized = strtoupper(trim($bundlePlatform));

        return match ($normalized) {
            'TWITTER', 'X' => self::X,
            default => self::tryFrom($normalized),
        };
    }
}

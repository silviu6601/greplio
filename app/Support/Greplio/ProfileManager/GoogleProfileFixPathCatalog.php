<?php

namespace App\Support\Greplio\ProfileManager;

use App\Constants\GoogleProfileManager;

/**
 * Step 28B.1 — the practical "how to fix it" steps for a Profile Health issue.
 *
 * The steps follow the current trusted Google Profile Optimization Playbook:
 * they describe the verified Google Business Profile workflow in plain language
 * without hardcoding brittle menu wording, and they never contradict the
 * audited action capability. The AI plan already owns the summary and the
 * reason; this catalog only answers "how do I actually do it".
 */
class GoogleProfileFixPathCatalog
{
    /**
     * Alias families: a refreshed plan that renames the same underlying problem
     * must update the existing issue instead of creating a duplicate.
     *
     * @var array<string, string>
     */
    private const KEY_ALIASES = [
        'incomplete_description' => 'missing_description',
        'poor_description' => 'missing_description',
        'weak_description' => 'missing_description',
        'weak_primary_category' => 'missing_primary_category',
        'primary_category_mismatch' => 'missing_primary_category',
        'missing_phone_website' => 'missing_phone',
        'missing_contact_details' => 'missing_phone',
        'no_google_posts' => 'publish_google_post',
        'stale_google_posts' => 'publish_google_post',
        'special_hours_missing' => 'missing_special_hours',
    ];

    /**
     * @var array<string, array<int, string>>
     */
    private const STEPS = [
        'missing_phone' => [
            'Open your Google Business Profile and choose Edit profile.',
            'Go to Contact and enter the correct business phone number.',
            'Save the change and check that the number rings.',
        ],
        'missing_website' => [
            'Open your Google Business Profile and choose Edit profile.',
            'Go to Contact and add the correct website link.',
            'Save the change and open the link to confirm it works.',
        ],
        'missing_hours' => [
            'Open your Google Business Profile and choose Edit profile.',
            'Go to Hours and add your regular opening hours for each day.',
            'Save the change so customers know when to visit.',
        ],
        'missing_special_hours' => [
            'Open your Google Business Profile and choose Edit profile.',
            'Go to Hours, then Special hours, and add the upcoming dates and times.',
            'Save the change before the holiday or event.',
        ],
        'missing_description' => [
            'Open your Google Business Profile and choose Edit profile.',
            'Open the business information or About section.',
            'Replace the text with a short description of what the business offers.',
            'Save the change.',
        ],
        'missing_logo' => [
            'Open your Google Business Profile and choose Edit profile.',
            'Open the business information section and find the logo.',
            'Upload your logo and save.',
        ],
        'missing_cover_photo' => [
            'Open your Google Business Profile and choose Edit profile.',
            'Find the cover photo and upload a recent photo of the business.',
            'Save the change.',
        ],
        'weak_photos' => [
            'Open your Google Business Profile and choose Photos.',
            'Add recent, real photos of the business, such as the space, team or work.',
            'Keep adding photos over time as things change.',
        ],
        'missing_primary_category' => [
            'Open your Google Business Profile and choose Edit profile.',
            'Open the business category and pick the closest primary category.',
            'Add a second category only if it describes a real service.',
            'Save the change.',
        ],
        'missing_services' => [
            'List the services the business really offers, using customer language.',
            'Open your Google Business Profile and choose Edit profile.',
            'Add those services in the services section and save.',
        ],
        'missing_attributes' => [
            'Check which details are true for the business, such as parking, accessibility or Wi-Fi.',
            'Open your Google Business Profile and choose Edit profile.',
            'Turn on those attributes and save.',
        ],
        'missing_booking_link' => [
            'Copy the booking or appointment link the business uses.',
            'Open your Google Business Profile and choose Edit profile.',
            'Add the booking link and save.',
        ],
        'unclaimed_profile' => [
            'Open the business on Google Maps and check whether you already manage this profile.',
            'If you do not manage it yet, choose Claim this business and sign in with the business account.',
            'Complete Google verification; once verified, the missing details can be fixed.',
        ],
        'publish_google_post' => [
            'Create a short update about something current, such as new hours, an event or a new service.',
            'Publish it through the connected Google Posts workflow, or in Google Business Profile.',
            'Publish a new update every few weeks so customers see current information.',
        ],
        'unanswered_reviews' => [
            'Open the Reviews workflow in Greplio.',
            'Reply to the reviews that still need an answer.',
        ],
    ];

    /**
     * @var array<int, string>
     */
    private const GENERIC_STEPS = [
        'Open your Google Business Profile and choose Edit profile.',
        'Update the information described above.',
        'Save the change and confirm it appears on the public profile.',
    ];

    /**
     * @var array<int, string>
     */
    private const GREPLIO_POST_STEPS = [
        'Open Google Posts in Greplio and create a short, current update.',
        'Review the text and image, then publish it to Google.',
        'Repeat every few weeks so customers keep seeing current information.',
    ];

    public static function canonicalKey(string $issueCode): string
    {
        $code = trim($issueCode);

        return self::KEY_ALIASES[$code] ?? $code;
    }

    public static function isKnown(string $canonicalKey): bool
    {
        return array_key_exists($canonicalKey, self::STEPS);
    }

    /**
     * @return array<int, string>
     */
    public static function steps(string $canonicalKey, string $capability): array
    {
        if ($canonicalKey === 'publish_google_post' && $capability === GoogleProfileManager::CAPABILITY_GREPLIO_CAN_DO) {
            return self::GREPLIO_POST_STEPS;
        }

        if ($canonicalKey === 'unclaimed_profile') {
            return self::STEPS['unclaimed_profile'];
        }

        return self::STEPS[$canonicalKey] ?? self::GENERIC_STEPS;
    }

    /**
     * Provenance for the persisted steps: they come from the frozen playbook
     * revision the plan was analysed against.
     */
    public static function source(?string $playbookVersion): string
    {
        $version = $playbookVersion !== null && $playbookVersion !== '' ? $playbookVersion : 'bundled';

        return 'playbook-fix-path:'.$version;
    }
}

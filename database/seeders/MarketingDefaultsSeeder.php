<?php

namespace Database\Seeders;

use App\Models\MarketingContentPillar;
use App\Models\MarketingForbiddenClaim;
use App\Models\MarketingProductFact;
use App\Models\MarketingSetting;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Greplio corporate marketing defaults.
 *
 * Product facts are seeded ONLY for capabilities the repository actually
 * implements. The `source` column records where each fact is proven so the
 * claim-grounding step can be audited later.
 */
class MarketingDefaultsSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $this->seedSettings();
            $this->seedPillars();
            $this->seedFacts();
            $this->seedForbiddenClaims();
        });
    }

    private function seedSettings(): void
    {
        MarketingSetting::query()->firstOrCreate(['id' => 1], [
            'brand_name' => 'Greplio',
            'website_url' => 'https://greplio.com',
            'positioning' => 'AI Google reputation and growth management for multi-location businesses.',
            'promise' => 'Grow and protect your business on Google.',
            'primary_cta' => 'See how Greplio works',
            'primary_cta_url' => 'https://greplio.com',
            'audience' => [
                'multi-location business owners',
                'operations leaders',
                'marketing leaders',
                'reputation managers',
                'franchise groups',
                'dental groups',
                'hospitality groups',
                'real estate organizations',
                'local-service businesses',
                'HQ teams',
            ],
            'tone' => [
                'clear',
                'credible',
                'practical',
                'useful',
                'professional',
                'direct',
                'human',
            ],
            'social_automation_enabled' => false,
            'social_frequency_days' => 3,
            'social_preferred_time' => '10:00',
            'social_enabled_platforms' => ['LINKEDIN', 'FACEBOOK', 'INSTAGRAM', 'X'],
            'social_approval_mode' => 'draft_for_review',
            'social_image_generation' => true,
            'social_pillar_rotation' => true,
            'blog_social_promotion' => true,
            'blog_automation_enabled' => false,
            'blog_frequency_days' => 7,
            'blog_preferred_time' => '11:00',
            'blog_approval_mode' => 'draft_for_review',
            'blog_cover_image' => true,
            'automation_paused' => false,
            'timezone' => config('services.greplio.marketing.timezone', config('app.timezone', 'Europe/Bucharest')),
            'duplicate_window_days' => 30,
            'utm_campaign' => 'greplio-marketing',
        ]);
    }

    private function seedPillars(): void
    {
        $pillars = [
            ['reputation_management', 'Reputation management', 'Understanding customer reviews across locations.', 10, 10],
            ['review_intelligence', 'Review intelligence', 'Turning raw reviews into actionable themes and problems.', 10, 20],
            ['customer_issues', 'Customer issues', 'Spotting recurring customer complaints before they become larger problems.', 10, 30],
            ['review_replies', 'Review replies', 'Preparing thoughtful, context-aware review replies for human approval.', 10, 40],
            ['review_growth', 'Review growth', 'Helping businesses build a consistent process for asking real customers for honest Google reviews.', 10, 50],
            ['review_training', 'Review training', 'Helping staff know when and how to ask for reviews correctly.', 7, 60],
            ['profile_health', 'Google Business Profile health', 'Finding missing or weak profile information and keeping locations healthy.', 10, 70],
            ['local_seo', 'Local SEO', 'Practical local-search health across locations.', 8, 80],
            ['local_visibility', 'Local visibility', 'Understanding how locations appear in measured local searches.', 8, 90],
            ['google_posts', 'Google Posts', 'Keeping business profiles active with useful prepared content.', 8, 100],
            ['multi_location_management', 'Multi-location management', 'Helping HQ understand and manage reputation across many locations.', 10, 110],
            ['autonomous_management', 'Autonomous management', 'Greplio keeps monitoring, preparing work and surfacing issues even when the owner is not logged in.', 8, 120],
            ['executive_reporting', 'Executive reporting', 'Showing leadership what changed, what Greplio handled and what needs attention.', 8, 130],
            ['product_education', 'Product education', 'Explain actual Greplio functionality.', 8, 140],
            ['blog_promotion', 'Blog promotion', 'Turn new Greplio articles into useful social content.', 6, 150],
        ];

        foreach ($pillars as [$key, $name, $description, $weight, $sort]) {
            MarketingContentPillar::query()->updateOrCreate(['key' => $key], [
                'name' => $name,
                'description' => $description,
                'weight' => $weight,
                'enabled' => true,
                'sort' => $sort,
            ]);
        }
    }

    private function seedFacts(): void
    {
        $facts = [
            ['monitors_google_reviews', 'Greplio monitors Google reviews across business locations.', 'GoogleReview / review sync services'],
            ['reviews_imported_and_analyzed', 'Reviews are imported and analyzed.', 'BundleGoogleReviewImportService'],
            ['ai_reply_drafts', 'AI can prepare review reply drafts.', 'ReviewReplyDraftService / GreplioAiRouter review_reply'],
            ['human_approval_for_replies', 'External review replies remain behind approval and publishing gates.', 'ReviewReplyApprovalService'],
            ['customer_issues', 'Customer Issues groups recurring customer problems.', 'CustomerIssueIntelligenceEngine'],
            ['reportable_reviews', 'Reportable Reviews surfaces plausible policy issues for owner review.', 'ReportabilityIntelligence'],
            ['policy_decision_owner', 'Google makes the final review-policy decision.', 'Google review policy'],
            ['review_requests', 'Review Requests exist.', 'ReviewRequestCampaign'],
            ['review_reminders', 'Review Reminders exist.', 'ReviewReminder'],
            ['review_training', 'Review Training exists.', 'ReviewTraining'],
            ['profile_health', 'Profile Health exists.', 'GoogleProfileHealthService'],
            ['local_seo_health', 'Local SEO Health exists.', 'LocalSeo services'],
            ['local_visibility', 'Local Visibility exists.', 'LocalVisibility services'],
            ['content_ideas', 'Content Ideas exists.', 'Content opportunity intelligence'],
            ['google_posts_preparation', 'Google Posts preparation exists.', 'GoogleContentManager / GooglePostCopyContextBuilder'],
            ['google_publishing_connected', 'Google publishing is available for authorized connected locations.', 'BundleGooglePostPublisher + LocationSocialDestinationResolver'],
            ['multi_location', 'Greplio supports multiple locations.', 'Location model / tenant locations'],
            ['team_members_support', 'Greplio supports teams and members.', 'Team / TeamTenantUser'],
            ['autonomous_manager_cadence', 'Greplio has an autonomous manager cadence.', 'ManagerRun / greplio:autonomy:run'],
            ['records_what_it_handled', 'Greplio records what it handled.', 'ManagerActivityEntry'],
            ['reports_and_executive_reviews', 'Reports and Executive Business Reviews exist.', 'ReportExecutiveSummary'],
            ['subscriptions', 'Greplio subscriptions are handled through SaaSykit billing.', 'SaaSykit subscriptions'],
        ];

        foreach ($facts as [$key, $fact, $source]) {
            MarketingProductFact::query()->updateOrCreate(['key' => $key], [
                'fact' => $fact,
                'source' => $source,
                'enabled' => true,
            ]);
        }
    }

    private function seedForbiddenClaims(): void
    {
        $claims = [
            ['guaranteed_rankings', 'Greplio guarantees higher rankings', 'Greplio does not control Google ranking outcomes.'],
            ['guaranteed_five_star', 'Greplio guarantees more 5-star reviews', 'Review outcomes depend on real customers.'],
            ['revenue_increase', 'Greplio increased a customer\'s revenue', 'No causal outcome evidence exists.'],
            ['saved_money', 'Greplio saved a customer money', 'No causal outcome evidence exists.'],
            ['guaranteed_review_removal', 'Greplio guarantees review removal', 'Google makes the final review-policy decision.'],
            ['guaranteed_visibility', 'Greplio guarantees Google visibility', 'Visibility is measured, not guaranteed.'],
            ['prevented_loss', 'Greplio prevented business loss', 'No causal outcome evidence exists.'],
            ['fixes_every_problem', 'Greplio automatically fixes every reputation problem', 'Greplio prepares work and surfaces issues; humans decide.'],
            ['get_more_five_star_reviews', 'Get more 5-star reviews', 'Prefer a consistent process for earning genuine reviews.'],
            ['fake_statistics', 'Fabricated statistics or studies', 'Marketing must not invent research.'],
            ['facebook_instagram_integration', 'Greplio connects Facebook and Instagram accounts', 'Greplio customer social scope is Google Business Profile only; Facebook is not implemented.'],
            ['auto_posted_replies', 'Greplio writes and posts review replies automatically', 'AI replies are drafts only; a human must review and publish.'],
            ['review_gating', 'Greplio filters or gates which customers can leave a review', 'Review gating is prohibited.'],
            ['incentivised_reviews', 'Greplio rewards customers for leaving reviews', 'Incentives for reviews are prohibited.'],
        ];

        foreach ($claims as [$key, $claim, $reason]) {
            MarketingForbiddenClaim::query()->updateOrCreate(['key' => $key], [
                'claim' => $claim,
                'reason' => $reason,
                'enabled' => true,
            ]);
        }
    }
}

<?php

namespace Database\Seeders;

use App\Models\AiBrainFeature;
use Illuminate\Database\Seeder;

class AiBrainSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $features = [
            ['review_replies', 'Review replies', 'Personalisation, language, tone, privacy and sensitive-review handling.', 'planned', 10],
            ['profile_optimisation', 'Profile optimisation', 'Accurate Google Business Profile fields, categories and services.', 'planned', 20],
            ['local_search', 'Local search', 'Keyword research and rank tracking with honest measurement limits.', 'planned', 30],
            ['competitors', 'Competitors', 'Comparable competitor monitoring with lawful data usage.', 'planned', 40],
            ['content', 'Content and seasonal', 'Useful posts, offers and events with verified claims.', 'planned', 50],
            ['visuals', 'Visuals', 'Authentic business photos and truthful, safe illustrations.', 'planned', 60],
            ['review_growth', 'Review growth', 'Neutral review invitations without gating or incentives.', 'planned', 70],
            ['reputation', 'Reputation', 'Risk handling and escalation boundaries for customer issues.', 'planned', 80],
            ['policy_guard', 'Policy guard', 'Google policy and API changes, permitted edits and approvals.', 'planned', 90],
            ['reporting', 'Reporting', 'Metric definitions, uncertainty and unsupported attribution checks.', 'planned', 100],
            ['onboarding', 'Onboarding', 'Hosted Google authorization and channel selection with exact externalId verification, automatic completion, safe fallback selection, resumable recovery and idempotent provider reconciliation.', 'active', 110],
            ['communication_engagement', 'Communication & engagement', 'First-person manager voice, clarity, personalisation, engagement, notification fatigue, brand consistency, localisation and usability.', 'planned', 115],
            ['ui_ux_accessibility', 'UI/UX & accessibility', 'Shared visual system, focused full-page flows, persistent primary actions, responsive layouts, WCAG 2.2 AA, keyboard/focus, contrast, component consistency and evidence-backed usability.', 'active', 118],
            ['messaging', 'Messaging and integrations', 'Consent, opt-outs and provider compliance for deferred SMS/email/CRM.', 'deferred', 120],
        ];

        foreach ($features as [$key, $name, $description, $status, $sort]) {
            AiBrainFeature::query()->updateOrCreate(['key' => $key], [
                'name' => $name,
                'description' => $description,
                'status' => $status,
                'owner' => null,
                'sort' => $sort,
            ]);
        }
    }
}

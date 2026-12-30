<?php

namespace App\Services\AiBrain;

use App\Models\AiBrainPrompt;
use App\Services\ProfileOptimization\Score\Assessment\ServiceEntryCheck;

/**
 * Every application-owned AI operation, addressed by its prompt key. The admin
 * screens and the runtime read the same definitions; a prompt key that is not
 * listed here (or in a module prefix) is not executed by any code.
 */
class AiTaskRegistry
{
    /**
     * Tasks whose input can hold identifiable reviews or a connected business's private data.
     * They run only on a processor approved for that in config (`private_data`).
     */
    public const PRIVATE_DATA = [
        'business_assessment', 'review_reply_generation', 'review_reply_drafts', 'review_theme_extraction',
        'weekly_action_advice', 'gbp_post_draft', 'website_article_draft', 'business_description_draft',
        'service_description_draft', 'profile_optimization_audit', 'business_understanding',
        'business_growth_intelligence', 'report_translation', 'prepared_work_generation',
    ];

    public static function isPrivate(string $key): bool
    {
        // The review section of the profile assessment reads review text and owner replies.
        return in_array($key, self::PRIVATE_DATA, true) || str_starts_with($key, 'profile_assessment_reviews_');
    }

    public const LIVE = 'live';

    public const EVALUATION = 'evaluation';

    public const NOT_CALLED = 'not_called';

    public const PLANNED = 'planned';

    /** Classification, extraction, routine drafts and structured rewrites run without thinking. */
    private const ROUTINE = [
        'review_reply_generation', 'review_reply_drafts', 'review_theme_extraction', 'gbp_post_draft', 'website_article_draft',
        'business_description_draft', 'service_description_draft', 'report_translation', 'outreach_draft', 'service_alias_expansion',
        'keyword_classification', 'growth_keyword_discovery_v1', 'keyword_discovery', 'profile_photo_assessment',
    ];

    public static function thinkingFor(string $key): string
    {
        return in_array($key, self::ROUTINE, true) || str_starts_with($key, 'profile_assessment_') ? 'disabled' : 'enabled';
    }

    /**
     * @return array<string, array{name: string, purpose: string, trigger: string, route: string, status: string, context: string, entry: string, needs: array<int, string>, tokens: ?int, effort: ?string}>
     */
    public function all(): array
    {
        $task = static fn (string $name, string $purpose, string $trigger, string $entry, string $context, string $route = 'generation', string $status = self::LIVE, array $needs = ['json'], ?int $tokens = null, ?string $effort = 'low'): array => compact('name', 'purpose', 'trigger', 'route', 'status', 'context', 'entry', 'needs', 'tokens', 'effort');
        $unused = static fn (string $name, string $route = 'generation'): array => $task($name, 'A prompt is registered, but no code runs it.', 'None', '—', '—', $route, self::NOT_CALLED);

        return [
            'business_assessment' => $task('Business assessment', 'Understands one business and recommends improvements.', 'Daily sync, onboarding, Refresh now', 'BusinessAssessmentService', 'BusinessIntelligenceContext', tokens: (int) config('services.business_manager.assessment_max_output_tokens', 3000), effort: (string) config('services.business_manager.assessment_reasoning_effort', 'low')),
            'business_assessment_evaluation' => $task('Business assessment judge', 'Judges an assessment for grounding and safety.', 'Admin evaluation', 'EvaluationService', 'Synthetic facts', 'evaluation', self::EVALUATION),
            'review_reply_generation' => $task('Review reply', 'Drafts a reply to one review. Never publishes.', 'Review sync, owner request', 'ReviewReplyService', 'Business facts and one review', tokens: 2000),
            'review_reply_drafts' => $task('Review replies for the free audit', 'Drafts several sample replies at once.', 'Growth audit', 'ReviewReplyDraftService', 'Public review sample', tokens: 3000),
            'review_reply_evaluation' => $task('Review reply judge', 'Judges reply drafts.', 'Admin evaluation', 'EvaluationService', 'Synthetic reviews', 'evaluation', self::EVALUATION),
            'review_theme_extraction' => $task('Review themes', 'Groups what reviewers praise and criticise.', 'Growth audit', 'ReviewThemeService', 'Public review sample', tokens: 8000),
            'gbp_post_draft' => $task('Google post draft', 'Drafts a post from confirmed facts.', 'Content manager', 'ContentDrafter', 'Business facts', tokens: 2500),
            'website_article_draft' => $task('Website article draft', 'Drafts an article from confirmed facts.', 'Content manager', 'ContentDrafter', 'Business facts', tokens: 5000),
            'business_description_draft' => $task('Business description draft', 'Drafts a profile description.', 'Profile growth plan', 'ProfileDescriptionDrafter', 'Business facts', tokens: 4000),
            'service_description_draft' => $task('Service description draft', 'Drafts one service description.', 'Profile growth plan', 'ServiceDescriptionDrafter', 'Business facts', tokens: 3000),
            'profile_optimization_audit' => $task('Profile audit', 'Finds evidence-backed profile improvements.', 'Profile analysis, connected audit', 'ProfileAnalysisEngine, ConnectedFreeAuditService', 'Profile, public observation and facts'),
            'profile_optimization_evaluation' => $task('Profile audit judge', 'Judges a profile audit.', 'Admin evaluation', 'EvaluationService', 'Synthetic profile', 'evaluation', self::EVALUATION),
            'profile_score_assessment' => $task('Profile score rubric', 'Judges rubric checks that need language understanding.', 'Profile score evaluation command', 'ProfileScoreAiAssessor', 'Profile evidence', tokens: 4000),
            'profile_photo_assessment' => $task('Photo assessment', 'Describes and judges listing photos.', 'Growth report', 'ProfilePhotoAssessor', 'Listing photos', needs: ['json', 'vision'], tokens: 3000),
            'growth_keyword_discovery_v1' => $task('Keyword discovery (growth report)', 'Proposes local search phrases.', 'Growth report', 'KeywordDiscovery', 'Public listing and website evidence', tokens: 4000),
            'keyword_discovery' => $task('Keyword discovery (audit)', 'Proposes search phrases for an audit.', 'Growth audit', 'SearchIntelligenceService', 'Public listing evidence', tokens: (int) config('services.ai_brain.generation_max_output_tokens', 2000)),
            'keyword_classification' => $task('Keyword classification', 'Classifies searches by relevance and intent.', 'Growth audit', 'KeywordIntelligenceService', 'Business summary and searches', tokens: (int) config('services.prospect_intelligence.keyword_classification_max_output_tokens', 6000)),
            'ranking_interpretation' => $task('Ranking interpretation', 'Explains measured map positions.', 'Growth audit', 'RankingInterpretationService', 'Measured positions', tokens: (int) config('services.ai_brain.generation_max_output_tokens', 2000)),
            'competitor_interpretation' => $task('Competitor interpretation', 'Explains measured competitor differences.', 'Growth audit', 'CompetitorIntelligenceService', 'Measured competitor evidence', tokens: (int) config('services.prospect_intelligence.competitor_ai_max_output_tokens', 3600)),
            'business_understanding' => $task('Business understanding (audit)', 'Infers what a public business does and for whom.', 'Growth audit', 'BusinessUnderstandingService', 'Public listing'),
            'opportunity_prioritization' => $task('Opportunity prioritization', 'Orders measured opportunities.', 'Growth audit', 'ProspectReportService', 'Report evidence', tokens: 9000),
            'opportunity_evaluation' => $task('Opportunity judge', 'Judges prioritization output.', 'Admin evaluation', 'EvaluationService', 'Synthetic report', 'evaluation', self::EVALUATION),
            'prepared_work_generation' => $task('Prepared work', 'Prepares draft improvements from evidence.', 'Growth audit', 'PreparedWorkService', 'Report evidence', tokens: max(3000, (int) config('services.ai_brain.generation_max_output_tokens', 3000))),
            'audit_growth_plan' => $task('Audit growth plan', 'Sequences the recommended work.', 'Growth audit', 'ManagementPlanService', 'Report opportunities', tokens: 2500),
            'audit_action_plan' => $task('Audit action schedule', 'Spreads eligible actions over weeks.', 'Growth audit (development only)', 'GrowthActionPlanner', 'Eligible actions', tokens: 2500),
            'business_growth_intelligence' => $task('Business Growth Report intelligence', 'Interprets the measured growth report.', 'Growth report', 'GrowthIntelligence', 'Measured report signals'),
            'business_growth_evaluation' => $task('Growth report judge', 'Judges growth report intelligence.', 'Admin evaluation', 'EvaluationService', 'Synthetic report', 'evaluation', self::EVALUATION),
            'report_translation' => $task('Report translation', 'Translates a finished report.', 'Report viewing in another language', 'ReportLocalizer', 'Report sentences', tokens: 6000),
            'outreach_draft' => $task('Outreach draft', 'Drafts a sales message for review.', 'Prospect desk', 'ProspectOutreachService', 'Prospect report', tokens: 500),
            'service_alias_expansion' => $task('Other names for a service', 'Lists synonyms and translations of a service the owner declined.', 'Owner says no to a service', 'ServiceAliases', 'Service name and business category', tokens: 2000),
            'weekly_action_advice' => $task('Weekly action advice', 'Advises on this week’s actions.', 'Weekly manager', 'ContextualAdvisor', 'Business, opportunities and principles', tokens: 10000),
            'profile_guard_assessment' => $task('Profile guard assessment', 'Explains detected profile changes.', 'Admin evaluation only', 'EvaluationService', 'Synthetic changes', 'generation', self::EVALUATION),
            'profile_guard_evaluation' => $task('Profile guard judge', 'Judges guard assessments.', 'Admin evaluation', 'EvaluationService', 'Synthetic changes', 'evaluation', self::EVALUATION),
            'research' => $task('Research', 'Researches authoritative sources for one module.', 'Research schedule, Run research', 'ResearchService', 'Module objectives and sources', 'research', needs: ['json'], tokens: 7000),
            'knowledge_synthesis' => $task('Knowledge synthesis', 'Condenses approved findings. Only the scoring evaluation calls it.', 'Admin evaluation', 'EvaluationService', 'Approved findings', 'research', self::EVALUATION),
            'task_judge' => $task('AI task judge', 'Judges a candidate configuration during a task test.', 'Task test', 'AiTaskConfigurationService', 'Synthetic input and the candidate answer', 'evaluation', self::EVALUATION, tokens: 1500),
            'growth_planning' => $unused('Growth planning'),
            'customer_request_wording' => $unused('Customer request wording'),
            'profile_change_customer_wording' => $unused('Profile change wording'),
            'capability_research' => $unused('Capability research'),
            'feature_discovery' => $unused('Feature discovery'),
            'service_discovery' => $unused('Service discovery'),
            'attribute_analysis' => $unused('Attribute analysis'),
            'description_analysis' => $unused('Description analysis'),
            'media_opportunity_analysis' => $unused('Media opportunity analysis'),
            'reputation_summary' => $unused('Reputation summary'),
            'report_synthesis' => $unused('Report synthesis'),
            'profile_guard_customer_summary' => $unused('Profile guard customer summary'),
            'outreach_evaluation' => $unused('Outreach judge', 'evaluation'),
        ];
    }

    /**
     * @return array{name: string, purpose: string, trigger: string, route: string, status: string, context: string, entry: string, needs: array<int, string>, tokens: ?int, effort: ?string}|null
     */
    public function find(string $key): ?array
    {
        if ($task = $this->all()[$key] ?? null) {
            return [...$task, 'thinking' => self::thinkingFor($key)];
        }

        // The rubric checks of the profile assessment are one family: one prompt per check and version.
        if (str_starts_with($key, 'profile_assessment_')) {
            // The service entry check has its own version, and headlines are written by rules.
            $current = str_contains($key, 'service_entry') ? $key === ServiceEntryCheck::KEY
                : str_ends_with($key, '_v'.config('profile_assessment_ai.version')) && ! str_contains($key, '_headline_');

            return ['name' => 'Profile assessment: '.str_replace('_', ' ', preg_replace('/^profile_assessment_|_v\d+$/', '', $key)),
                'purpose' => 'Judges one section of the profile assessment.', 'trigger' => 'Growth report, connected audit',
                'route' => 'generation', 'status' => $current ? self::LIVE : self::NOT_CALLED, 'context' => 'Profile evidence with ids',
                'entry' => str_contains($key, 'service_entry') ? 'ServiceEntryCheck' : 'ProfileAssessmentAi',
                'needs' => ['json'], 'tokens' => str_contains($key, 'service_entry') ? 2000 : 6000, 'effort' => 'low', 'thinking' => self::thinkingFor($key)];
        }

        return null;
    }

    /** The label and state shown for a stored prompt, registered or not. */
    public function describe(AiBrainPrompt $prompt): array
    {
        return $this->find($prompt->key) ?? ['name' => $prompt->title ?: $prompt->key, 'purpose' => (string) $prompt->purpose,
            'trigger' => 'None', 'route' => 'generation', 'status' => self::NOT_CALLED, 'context' => '—', 'entry' => '—',
            'needs' => ['json'], 'tokens' => null, 'effort' => null, 'thinking' => 'enabled'];
    }
}

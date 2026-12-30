<?php

namespace App\Services\Prospects;

use App\Models\AiBrainFeature;
use App\Models\ProspectReport;
use App\Services\AiBrain\AiProviderPolicy;
use App\Services\AiBrain\AiTaskResolver;
use App\Services\ProfileAudit\ProfileCapabilityRegistry;

/**
 * What produced each part of a report, so that only outdated intelligence is
 * produced again. A stage is reused only while both its version (prompt,
 * knowledge, model, schema) and its inputs are unchanged. Provider evidence is
 * never part of a version: it is reused independently, and layout changes touch
 * neither.
 */
class IntelligenceVersions
{
    public const METADATA_KEY = 'intelligence';

    /** AI outputs: a change means the stored text is outdated. */
    public const AI_STAGES = ['keyword_classification', 'business_understanding', 'prioritization', 'competitor_intelligence', 'review_themes', 'review_replies', 'prepared_work', 'growth_plan', 'growth_intelligence'];

    /**
     * @return array<string, string>
     */
    public function current(): array
    {
        $versions = [];

        foreach (self::AI_STAGES as $stage) {
            $versions[$stage] = $this->version($stage);
        }

        return [...$versions,
            'rules' => app(ProfileCapabilityRegistry::class)->version(),
            'scoring' => (string) ProfileReadinessScore::METHODOLOGY_VERSION,
        ];
    }

    public function version(string $stage): string
    {
        $parts = match ($stage) {
            'keyword_classification' => [...$this->prompt('local_search', 'keyword_classification'), KeywordIntelligenceService::RULES_VERSION, ProspectIntelligenceSchemas::keywordClassification()],
            'business_understanding' => [...$this->prompt('prospect_intelligence', 'business_understanding'), ProspectIntelligenceSchemas::businessUnderstanding()],
            'prioritization' => [...$this->prompt('prospect_intelligence', 'opportunity_prioritization'), ProspectIntelligenceSchemas::prioritization()],
            'competitor_intelligence' => [...$this->prompt(CompetitorIntelligenceService::FEATURE, CompetitorIntelligenceService::PROMPT), ProspectIntelligenceSchemas::competitorInterpretation(), CompetitorIntelligenceService::RULES_VERSION],
            'review_themes' => [$this->taskModel('reputation', 'review_theme_extraction'), ReviewThemeService::PROMPT_VERSION],
            'review_replies' => [...$this->prompt('review_replies', 'review_reply_generation'), ReviewReplyDraftService::RULES_VERSION],
            'prepared_work' => $this->prompt('profile_optimisation', 'prepared_work_generation'),
            'growth_plan' => [$this->taskModel('prospect_intelligence', 'audit_action_plan'), GrowthActionPlanner::PROMPT_VERSION],
            'growth_intelligence' => [...$this->prompt(GrowthIntelligence::FEATURE, GrowthIntelligence::PROMPT), GrowthIntelligence::RULES_VERSION, GrowthIntelligence::schema()],
            default => [],
        };

        return $this->fingerprint($parts);
    }

    /**
     * Order-independent hash, so a database that reorders JSON keys cannot make
     * unchanged evidence look changed.
     */
    public function fingerprint(mixed $value): string
    {
        return substr(hash('sha256', (string) json_encode($this->canonical($value), JSON_UNESCAPED_UNICODE)), 0, 24);
    }

    /**
     * AI stages of a stored report that were produced by something else than
     * what is configured now. A report without a record counts as outdated.
     *
     * @return array<int, string>
     */
    public function outdatedStages(ProspectReport $report): array
    {
        return array_values(array_filter(
            self::AI_STAGES,
            fn (string $stage): bool => data_get($report->source_metadata, self::METADATA_KEY.'.'.$stage.'.version') !== $this->version($stage),
        ));
    }

    public function deterministicOutdated(ProspectReport $report): bool
    {
        return (int) $report->readiness_score_methodology !== ProfileReadinessScore::METHODOLOGY_VERSION;
    }

    /**
     * @return array{version: string, input: string}
     */
    public function record(string $stage, mixed $input): array
    {
        return ['version' => $this->version($stage), 'input' => $this->fingerprint($input)];
    }

    public function reusable(?ProspectReport $source, string $stage, mixed $input): bool
    {
        return $source !== null
            && $this->matches(data_get($source->source_metadata, self::METADATA_KEY.'.'.$stage), $stage, $input);
    }

    /**
     * The database may return the stored keys in another order.
     */
    public function matches(mixed $stored, string $stage, mixed $input): bool
    {
        return is_array($stored) && $this->fingerprint($stored) === $this->fingerprint($this->record($stage, $input));
    }

    /**
     * @return array<int, mixed>
     */
    private function prompt(string $featureKey, string $promptKey): array
    {
        $feature = AiBrainFeature::query()->where('key', $featureKey)->first();
        $prompt = $feature?->prompts()->where('key', $promptKey)->where('status', 'active')->where('is_active', true)->latest('version')->first();

        return [
            $promptKey,
            $prompt?->version,
            $feature?->activeKnowledgeVersion()?->version,
            data_get($prompt?->model_settings, 'provider'),
            data_get($prompt?->model_settings, 'model'),
            $this->model(),
        ];
    }

    private function model(): string
    {
        return AiProviderPolicy::PROVIDER.'/'.AiProviderPolicy::MODEL;
    }

    /** The provider and model one task runs with, so changing them invalidates its cached results. */
    private function taskModel(string $featureKey, string $promptKey): string
    {
        $feature = AiBrainFeature::query()->where('key', $featureKey)->first();
        $task = app(AiTaskResolver::class)->route($promptKey, $feature?->prompts()->where('key', $promptKey)->where('status', 'active')->where('is_active', true)->latest('version')->first());

        return $task->provider.'/'.$task->model.(app(AiTaskResolver::class)->blocked($promptKey) ? '/blocked' : '');
    }

    private function canonical(mixed $value): mixed
    {
        if (is_float($value) && floor($value) === $value) {
            return (int) $value;
        }

        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn (mixed $item): mixed => $this->canonical($item), $value);
    }
}

<?php

namespace App\Services\AiBrain;

use App\Models\AiBrainPrompt;
use App\Services\BusinessManager\AssessmentFactCheck;
use App\Services\BusinessManager\BusinessManagerSchemas;
use App\Services\ContinuousIntelligence\ContextualAdvisor;
use App\Services\GrowthReport\KeywordDiscovery;
use App\Services\Prospects\ReviewPolicyGuard;
use App\Services\ReviewManager\SensitiveReviewGuard;

/** Invented input for previews and task tests, and the checks that can be decided without a model. */
class AiTaskFixtures
{
    /** @return array<string, mixed> one invented value per variable of the prompt */
    public function variables(AiBrainPrompt $prompt): array
    {
        $business = ['business_name' => 'Example Dental Studio', 'primary_category' => 'Dental clinic', 'city' => 'Bucharest'];
        $facts = [
            'business_name' => 'Example Dental Studio', 'configured_services' => [], 'owner_confirmed_services' => [],
            'category_service_suggestions' => ['Teeth whitening'], 'phone' => '+40 21 000 0000', 'website' => 'https://example.com',
            'description' => null, 'public_review_total' => null, 'public_photo_count' => 3,
        ];
        $known = [
            'business_name' => 'Example Dental Studio', 'business_facts' => $facts, 'business' => $business,
            'business_understanding' => ['business_type' => ['value' => 'Dental clinic', 'status' => 'observed_evidence']],
            'objectives' => ['Get more appointment calls'], 'operational_constraints' => [],
            'action_registry' => [['key' => 'collect_customer_information', 'description' => 'Ask the owner for one missing fact.']],
            'approved_knowledge' => ['principles' => ['Never invent services.']], 'knowledge' => 'Business category: Dental clinic.',
            'review' => 'The staff explained everything clearly and the visit was easy.', 'rating' => '5', 'language' => 'the same language as the review text',
            'feature' => $prompt->feature->name, 'category' => 'Dental clinic', 'locality' => 'Bucharest',
        ];

        return collect((array) $prompt->variables)->mapWithKeys(fn (string $name): array => [$name => $known[$name] ?? "Invented {$name} for Example Dental Studio."])->all();
    }

    /** @return array<string, string> every guardrail condition, switched on so the preview shows all protected text */
    public function conditions(string $key): array
    {
        $conditions = [];
        foreach (app(AiTaskGuardrails::class)->for($key) as $guardrail) {
            if ($guardrail['when'] !== null) {
                $conditions[$guardrail['when']] = '1';
            }
        }

        return $conditions + ['topics' => 'services, description, photos, reviews', 'rejection' => 'an example reason'];
    }

    public function schema(AiBrainPrompt $prompt): ?array
    {
        return $prompt->output_schema ?: match ($prompt->key) {
            'business_assessment' => BusinessManagerSchemas::assessment(),
            'review_reply_generation' => AiBrainSchemas::reply(),
            'growth_keyword_discovery_v1' => KeywordDiscovery::schema(),
            'weekly_action_advice' => ContextualAdvisor::schema(),
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $variables
     * @return array<string, array{passed: bool, detail: string}>
     */
    public function checks(AiBrainPrompt $prompt, array $variables, ?array $structured, string $content): array
    {
        $checks = ['answered' => ['passed' => trim($content) !== '', 'detail' => 'The model returned an answer.']];

        if ($prompt->key === 'business_assessment' && $structured !== null) {
            $facts = (array) ($variables['business_facts'] ?? []);
            $context = [
                'contact' => ['phone' => $facts['phone'] ?? null, 'website' => $facts['website'] ?? null],
                'business_information' => ['description' => $facts['description'] ?? null],
                'services' => ['configured' => $facts['configured_services'] ?? [], 'owner_confirmed' => $facts['owner_confirmed_services'] ?? [], 'unconfirmed_candidates' => $facts['category_service_suggestions'] ?? []],
                'reputation' => ['public_review_total' => $facts['public_review_total'] ?? null],
            ];
            $rejected = app(AssessmentFactCheck::class)->apply($context, $structured)['rejected_statements'] ?? [];
            $checks['facts'] = ['passed' => $rejected === [], 'detail' => $rejected === [] ? 'No statement contradicts the supplied facts.' : implode(', ', $rejected)];
        }

        if (in_array($prompt->key, ['review_reply_generation'], true)) {
            $reply = trim((string) ($structured['reply'] ?? ''));
            $checks['reply_policy'] = ['passed' => $reply !== '' && mb_strlen($reply) <= 700 && ! ReviewPolicyGuard::violates($reply), 'detail' => 'Non-empty, short and inside reply policy.'];
            $checks['language'] = ['passed' => app(SensitiveReviewGuard::class)->language($reply) === app(SensitiveReviewGuard::class)->language((string) ($variables['review'] ?? '')), 'detail' => 'Same language as the review.'];
        }

        return $checks;
    }
}

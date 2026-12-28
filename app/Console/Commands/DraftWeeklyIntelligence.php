<?php

namespace App\Console\Commands;

use App\Models\AiBrainFeature;
use App\Services\AiBrain\ProposalDraftService;
use App\Services\ContinuousIntelligence\ContextualAdvisor;
use App\Services\GrowthReport\KeywordDiscovery;
use Illuminate\Console\Command;

class DraftWeeklyIntelligence extends Command
{
    protected $signature = 'app:draft-weekly-intelligence';

    protected $description = 'Put the recommended first knowledge and prompt versions of the weekly check up for approval. Activates nothing.';

    public const PRINCIPLES = [
        'action_planning' => [
            'Put first what the owner can finish this week with information they already have.',
            'Ask the owner to confirm a service before any wording describes it.',
            'A recommendation says what to do next and why it matters to a customer, not how a ranking works.',
        ],
        'local_ranking' => [
            'A map position is one observation from one point at one time; compare only measurements taken the same way.',
            'Distance from the searcher affects local results and the business cannot change it.',
            'A change in position does not show which action caused it.',
        ],
        'competitor_intelligence' => [
            'A comparable business is one in the same trade seen in the same results.',
            'A difference between profiles is something to check, not the cause of any ranking.',
            'Information that was not returned is unknown, never absent.',
        ],
        'category_intelligence' => [
            'A category must describe what the business is, not a service it wishes to be found for.',
            'Suggest a category only as a question the owner answers.',
        ],
        'service_intelligence' => [
            'Repair, installation, replacement, maintenance and emergency work are different services.',
            'A service appears on a profile only after the owner confirms it is offered.',
        ],
        'product_intelligence' => [
            'List a product only when the business has confirmed it sells it.',
            'Never state a price or availability that was not supplied by the business.',
        ],
    ];

    /** Google's own help pages, read December 28, 2026. A module without one rests on a Greplio product rule. */
    public const SOURCES = [
        'local_ranking' => [['url' => 'https://support.google.com/business/answer/7091', 'title' => 'Tips to improve your local ranking on Google',
            'supports' => 'Local results depend mainly on relevance, distance and popularity; a better ranking cannot be requested or bought.']],
        'category_intelligence' => [['url' => 'https://support.google.com/business/answer/3038177', 'title' => 'Guidelines for representing your business on Google',
            'supports' => 'Choose the fewest categories that describe the overall core business.']],
        'service_intelligence' => [['url' => 'https://support.google.com/business/answer/9455399', 'title' => 'Manage your services on your Business Profile',
            'supports' => 'Services shown on a profile are the offerings the business itself provides.']],
    ];

    public function handle(ProposalDraftService $drafts): int
    {
        foreach (self::PRINCIPLES as $key => $principles) {
            $feature = AiBrainFeature::query()->where('key', $key)->first();
            $sources = self::SOURCES[$key] ?? [];
            // A version still waiting for approval that lacks the sources is put up again with them.
            $drafted = $feature?->proposals()->with('knowledgeVersion')->latest('id')->first();
            if ($feature === null || $feature->activeKnowledgeVersion() !== null || ($drafted !== null && ($sources === [] || data_get($drafted->knowledgeVersion?->content, 'sources') !== null))) {
                $this->line("{$key}: left as it is");

                continue;
            }
            $prompt = $key === ContextualAdvisor::FEATURE
                ? ($feature->prompts()->where('key', ContextualAdvisor::PROMPT)->latest('version')->first() ?? app(ContextualAdvisor::class)->register($feature)) : null;
            $drafts->draft($feature, ['title' => $feature->name.': first operating principles', 'principles' => $principles,
                'limitations' => [$sources === [] ? 'A Greplio product rule written by an operator. No external source and no research.'
                    : 'Written by an operator and checked against the named Google help page; not produced by research.'],
                ...($sources === [] ? [] : ['sources' => $sources])], $prompt, $drafted === null ? 'Recommended first version for the weekly check.' : 'Adds the source each principle was checked against. Principles unchanged.');
            $this->info("{$key}: proposed");
        }
        $this->discovery($drafts);

        return self::SUCCESS;
    }

    /** The discovery prompt is approved beside the knowledge its module already runs on. */
    private function discovery(ProposalDraftService $drafts): void
    {
        $feature = AiBrainFeature::query()->where('key', 'profile_optimisation')->first();
        $prompt = $feature?->prompts()->where('key', KeywordDiscovery::KEY)->latest('version')->first();
        $knowledge = $feature?->activeKnowledgeVersion();
        if ($prompt === null || $knowledge === null || $prompt->status !== 'draft' || $feature->proposals()->where('ai_brain_prompt_id', $prompt->getKey())->exists()) {
            $this->line('keyword discovery: left as it is');

            return;
        }
        $drafts->draft($feature, [...(array) $knowledge->content, 'copy_of' => $knowledge->getKey()], $prompt, 'Recommended first version of the weekly keyword discovery prompt; knowledge unchanged.');
        $this->info('keyword discovery: proposed');
    }
}

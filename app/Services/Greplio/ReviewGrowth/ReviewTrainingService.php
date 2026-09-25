<?php

namespace App\Services\Greplio\ReviewGrowth;

use App\Constants\GreplioAiTask;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewTraining;
use App\Models\ReviewTrainingCompletion;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\CustomerIssues\CustomerIssueProblemBoard;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Route;

/**
 * Step 40A — Review Training: DeepSeek micro-training that teaches a team how to
 * ask for honest reviews. Generated OFF RENDER through GreplioAiRouter, gated by
 * the deterministic ReviewAskPolicyContract, persisted, and refreshed only when
 * the source facts (or the policy version) actually change.
 */
class ReviewTrainingService
{
    public const PROMPT_VERSION = 'review-training-prompt:v1';

    public const FRESHNESS_DAYS = 30;

    private int $repairAttempts = 0;

    public function __construct(
        private readonly GreplioAiRouter $router,
        private readonly CustomerIssueProblemBoard $problems,
    ) {}

    /**
     * Trustworthy, aggregated facts only — never reviewer PII.
     *
     * @return array<string, mixed>
     */
    public function factsFor(Location $location): array
    {
        $snapshot = BusinessProfileSnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->orderByDesc('synced_at')
            ->first();

        $reviews30d = Review::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereNotNull('reviewed_at')
            ->where('reviewed_at', '>=', CarbonImmutable::now()->subDays(30))
            ->count();

        $problemCounts = collect($this->problems->groups($location->tenant))
            ->where('location_id', $location->id);

        return [
            'business_name' => (string) $location->name,
            'category' => (string) ($snapshot?->primary_category ?? ''),
            'city' => (string) ($location->city ?? ''),
            'language' => $this->languageFor($location),
            'has_qr_asset' => ReviewRequestAsset::query()
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->exists(),
            'has_review_link' => filled($location->google_review_link ?? null),
        ];
    }

    public function languageFor(Location $location): string
    {
        return (string) ($location->language ?? $location->country === 'RO' ? 'ro' : 'en');
    }

    /**
     * @return array{system: string, input: array<string, mixed>}
     */
    public function prompt(Location $location, array $facts): array
    {
        return [
            /*
             * Step 40A.2D — POSITIVE-ONLY generation prompt.
             *
             * The previous prompt listed unwanted topics ("do not write about
             * performance reviews / responding to reviews / complaint handling")
             * and DeepSeek appeared to be primed by those phrases. This prompt
             * names only the desired domain, anchors every schema field to
             * Google review invitation coaching, and carries one unambiguous
             * neutral exemplar.
             */
            'system' => implode(' ', [
                'You create short Google customer review invitation coaching for staff at one business location.',
                'Your job is to teach staff:',
                '1. when a genuine customer interaction has naturally finished,',
                '2. how to invite that customer to leave an honest Google review,',
                '3. a natural phrase the staff member can use,',
                '4. safe behaviours to avoid when inviting a customer,',
                '5. a short practice scenario about inviting a customer to leave a Google review.',
                'Use neutral, low-pressure language and invite customers to leave an honest review.',
                'Every field must stay on Google customer review invitations:',
                'title = a title about asking customers for Google reviews;',
                'summary = how staff at this location can consistently invite customers to leave honest Google reviews;',
                'best_moments = realistic moments after genuine customer interactions when staff may naturally offer the Google review option;',
                'scripts = natural phrases that explicitly invite the customer to leave an honest Google review;',
                'avoid = mistakes staff should avoid when asking customers for Google reviews;',
                'qr_tip = how to use the review QR code or link of this location when inviting customers to leave a Google review;',
                'practice.scenario = a realistic situation where a staff member decides when and how to invite a customer to leave a Google review;',
                'practice.recommended_response = what the staff member says and does in that Google review invitation situation.',
                'Write in this language: '.$facts['language'].'.',
                'One concise valid exemplar of the exact JSON structure (neutral service business; adapt the words, language and business type):',
                '{"title":"How to invite customers to leave an honest Google review","summary":"Invite every customer to leave an honest Google review at the same natural point in your normal service, so nobody is chosen.","best_moments":[{"moment":"Right after the customer visit has naturally finished","why":"The customer has a real experience to describe and the service moment is complete."},{"moment":"In the normal thank-you message the business already sends after the visit","why":"Every customer receives the same follow-up, so the invitation stays consistent."}],"scripts":[{"context":"Saying goodbye after the visit","script":"Thanks for visiting us. If you would like to share your experience, you can leave an honest Google review here."},{"context":"Sending the normal thank-you message","script":"Thanks again for coming in. If you would like to share your experience, here is our Google review link."}],"avoid":[{"behaviour":"Asking for a five-star rating","reason":"The customer chooses what to write, so the invitation stays honest."},{"behaviour":"Offering something in exchange for a review","reason":"The invitation must stay a genuine, unpaid invitation."},{"behaviour":"Inviting only the customers who look pleased","reason":"The same invitation goes to every customer."}],"qr_tip":"Keep the review QR code where customers naturally pass on their way out, and mention it while you say goodbye.","practice":{"scenario":"A customer has just finished their visit and is about to leave.","recommended_response":"Give the same honest-review invitation you give every customer: thank them for visiting and offer the Google review link or QR code."}}',
                'Return ONLY that JSON object matching this schema: '.json_encode(ReviewAskPolicyContract::jsonSchema()),
                'Keep the whole module under 400 words.',
            ]),
            'input' => [
                'location' => $facts,
                'policy_references' => ReviewAskPolicyContract::REFERENCES,
                'required_process' => ReviewAskPolicyContract::REQUIRED_PROCESS_RULES,
            ],
        ];
    }

    public function generate(Location $location, bool $force = false): ReviewTraining
    {
        $facts = $this->factsFor($location);
        $fingerprint = ReviewAskPolicyContract::fingerprint($facts);

        $existing = ReviewTraining::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->first();

        if (! $force && $existing !== null
            && $existing->source_fingerprint === $fingerprint
            && $existing->generated_at !== null
            && CarbonImmutable::instance($existing->generated_at)->gt(CarbonImmutable::now()->subDays(self::FRESHNESS_DAYS))) {
            return $existing;
        }

        $prompt = $this->prompt($location, $facts);

        /*
         * Step 40A.1 — the provider only returns a structured payload when the
         * caller asks for schema-constrained output (the proven Greplio pattern
         * used by reportability/customer-issue tasks). Without these options the
         * router returns prose and the compliance gate fails closed.
         */
        try {
            $result = $this->router->run(
                GreplioAiTask::REVIEW_ASK_TRAINING,
                [
                    'system' => $prompt['system'],
                    'messages' => [
                        ['role' => 'user', 'content' => json_encode($prompt['input'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)],
                    ],
                ],
                [
                    'structured' => true,
                    'schema_name' => 'review_training',
                    'schema' => ReviewAskPolicyContract::jsonSchema(),
                ],
            );
            $module = is_array($result->structured) ? $result->structured : [];
        } catch (\Throwable $exception) {
            /*
             * Step 40A.1 AI failure contract — fail closed with a customer-safe
             * retry state. No provider/schema/JSON wording ever reaches the UI,
             * and no partial module is stored.
             */
            $training = $existing ?? new ReviewTraining([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'training_version' => ReviewAskPolicyContract::VERSION,
            ]);

            $training->forceFill([
                'training_version' => ReviewAskPolicyContract::VERSION,
                'source_fingerprint' => $fingerprint,
                'language' => $facts['language'],
                'content' => [],
                'compliance_status' => 'failed',
                'compliance_violations' => [__('The training could not be created yet.')],
                'ai_provider' => 'greplio_router',
                'ai_model' => null,
                'prompt_version' => self::PROMPT_VERSION,
                'generated_at' => null,
                'validated_at' => null,
            ])->save();

            return $training->refresh();
        }

        $gate = ReviewAskPolicyContract::evaluate($module);

        /*
         * Step 40A.2 §2 — at most ONE bounded repair request. The violations are
         * fed back so the model can fix its own wording; if the repair still
         * fails the module is never shown.
         */
        if (! $gate['compliant'] && $module !== []) {
            $this->repairAttempts = 0;

            $repair = $this->router->run(
                GreplioAiTask::REVIEW_ASK_TRAINING,
                [
                    'system' => $prompt['system'],
                    'messages' => [
                        ['role' => 'user', 'content' => json_encode($prompt['input'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)],
                        ['role' => 'assistant', 'content' => json_encode($module, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)],
                        ['role' => 'user', 'content' => 'This draft was rejected. Fix exactly these problems and return the corrected JSON only: '.implode(' ', $gate['violations'])],
                    ],
                ],
                [
                    'structured' => true,
                    'schema_name' => 'review_training',
                    'schema' => ReviewAskPolicyContract::jsonSchema(),
                ],
            );

            $repairAttempts = 1;
            $module = is_array($repair->structured) ? $repair->structured : $module;
            $gate = ReviewAskPolicyContract::evaluate($module);
        }

        $training = $existing ?? new ReviewTraining([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'training_version' => ReviewAskPolicyContract::VERSION,
        ]);

        $training->forceFill([
            'training_version' => ReviewAskPolicyContract::VERSION,
            'source_fingerprint' => $fingerprint,
            'language' => $facts['language'],
            'draft_content' => $module,
            'content' => $gate['compliant'] ? $module : (array) ($existing?->content ?? []),
            'compliance_status' => $gate['compliant'] ? 'compliant' : 'blocked',
            'compliance_violations' => $gate['violations'],
            'ai_provider' => $result->provider,
            'ai_model' => $result->model,
            'prompt_version' => self::PROMPT_VERSION,
            'generated_at' => now(),
            'validated_at' => now(),
        ])->save();

        return $training->refresh();
    }

    public function markCompleted(ReviewTraining $training, User $user): ReviewTrainingCompletion
    {
        return ReviewTrainingCompletion::query()->updateOrCreate(
            ['review_training_id' => $training->id, 'user_id' => $user->id],
            [
                'tenant_id' => $training->tenant_id,
                'location_id' => $training->location_id,
                'viewed_at' => now(),
                'completed_at' => now(),
            ],
        );
    }

    public static function trainingUrl(Location $location): string
    {
        $name = 'filament.dashboard.pages.review-training';

        $tenantUuid = (string) (Tenant::query()->whereKey($location->tenant_id)->value('uuid') ?? '');

        return Route::has($name)
            ? route($name, ['tenant' => $tenantUuid]).'?location='.$location->id
            : url('/dashboard/'.$tenantUuid.'/review-training?location='.$location->id);
    }

    public static function qrUrl(Location $location): string
    {
        $tenantUuid = (string) (Tenant::query()->whereKey($location->tenant_id)->value('uuid') ?? '');

        return url('/dashboard/'.$tenantUuid.'/review-request-assets?location='.$location->id);
    }
}

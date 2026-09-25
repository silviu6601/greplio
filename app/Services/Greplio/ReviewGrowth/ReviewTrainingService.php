<?php

namespace App\Services\Greplio\ReviewGrowth;

use App\Constants\CustomerIssueStatus;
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
            'country' => (string) ($location->country ?? ''),
            'language' => $this->languageFor($location),
            'timezone' => (string) ($location->timezone ?? config('app.timezone')),
            'reviews_last_30_days' => $reviews30d,
            'official_rating' => $snapshot?->rating !== null ? (float) $snapshot->rating : null,
            'problems_needing_attention' => collect($problemCounts)->where('state', CustomerIssueStatus::NEEDS_ATTENTION)->count(),
            'problems_watching' => collect($problemCounts)->where('state', CustomerIssueStatus::WATCHING)->count(),
            'has_review_link' => filled($location->google_review_link ?? null),
            'has_qr_asset' => ReviewRequestAsset::query()
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->exists(),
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
            'system' => implode(' ', [
                'TASK: create short, practical STAFF COACHING for ONE business location that teaches employees WHEN and HOW to invite genuine customers to leave an honest GOOGLE REVIEW.',
                'The phrase "Google review" is central: every section must support inviting customers to leave an honest Google review.',
                'This is NOT: customer-service training, complaint handling, employee performance coaching, HR training, operations training, shipment/order handling, generic hospitality training, sales coaching, marketing strategy, or how to RESPOND/REPLY to reviews.',
                'Do NOT write anything about replying to, responding to, handling, triaging or monitoring reviews. The staff member ASKS a customer to leave a Google review; the customer writes it.',
                'EXAMPLE OF A VALID MODULE (shape only; adapt words, language and business type):',
                '{"title":"How to ask guests for an honest Google review","summary":"Ask consistently after every genuine visit, and invite guests to leave an honest Google review in the normal farewell.","best_moments":[{"moment":"In the normal farewell after the visit ends","why":"The guest has a real experience to describe and the interaction is finishing naturally."},{"moment":"With the thank-you note or follow-up message where the business already contacts the customer","why":"It is the same routine touchpoint for every customer, so nobody is chosen."}],"scripts":[{"context":"Farewell at the end of a visit","script":"Thanks for visiting us. If you would like to share your experience, you can leave an honest Google review here."},{"context":"Thank-you follow-up","script":"Thanks again for coming in. If you would like to share your experience, here is our Google review link."}],"avoid":[{"behavior":"Asking for a 5-star review","reason":"It breaks Google policy and pressures the customer."},{"behavior":"Offering a discount in exchange for a review","reason":"Incentives are not allowed."},{"behavior":"Asking only customers who seem happy","reason":"Asking must be the same for every customer."}],"qr_tip":"Keep the review QR card visible where customers pay or leave.","practice":{"scenario":"A customer finishes their visit and is about to leave.","recommended_response":"Give the same honest-review invitation you give every customer: thanks for visiting, and invite them to share their experience with the Google review link or QR."}}',
                'Every best_moment must describe WHEN staff should invite a customer to leave a review.',
                'Every script must be actual wording staff can say to invite an honest Google review.',
                'The practice scenario must be a staff/customer situation where the staff member decides when and how to ask for a Google review, and the recommended_response must demonstrate that.',
                'Return ONLY JSON matching this schema: '.json_encode(ReviewAskPolicyContract::jsonSchema()),
                'ALWAYS:',
                'the summary must state, in the module language, that EVERY customer receives the same honest-review invitation consistently after a genuine completed interaction;',
                'keep the tone natural and low-pressure; share only the honest-review link or QR;',
                'ALWAYS rules: '.implode(' ', ReviewAskPolicyContract::REQUIRED_PROCESS_RULES),
                'NEVER write, in any language, the words or concepts:',
                '5-star, five stars, positive review, good review, happy customer(s), satisfied customer(s),',
                'only happy, only satisfied, best customers, discount, gift, incentive, reward, free service,',
                'coupon, voucher, quota, each employee must, required number of reviews, mention my name,',
                'say/write something positive, improve our rating, filter or remove negative reviews.',
                'Also never ask a customer to write specific wording and never offer anything in exchange for a review.',
                'Write the module in this language: '.$facts['language'].'.',
                'Keep it under 400 words total and use the schema keys exactly.',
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
                    ['role' => 'system', 'content' => $prompt['system']],
                    ['role' => 'user', 'content' => json_encode($prompt['input'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)],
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
                    ['role' => 'system', 'content' => $prompt['system']],
                    ['role' => 'user', 'content' => json_encode($prompt['input'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)],
                    ['role' => 'assistant', 'content' => json_encode($module, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)],
                    ['role' => 'user', 'content' => 'This draft was rejected. Fix exactly these problems and return the corrected JSON only: '.implode(' ', $gate['violations'])],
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
